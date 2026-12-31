import { useEffect, useMemo, useState } from 'react';
import { ArrowUpDown, Copy, CreditCard, Pencil, Plus, Trash2 } from 'lucide-react';
import { api } from '../../lib/api';
import { useAsync } from '../../lib/hooks';
import { copyText, validPrice } from '../../lib/format';
import type { PaymentMethod } from '../../lib/types';
import { Badge, Button, Card, Empty, Field, Input, LoadFailure, Menu, PageHeader, Select, Spinner, Switch } from '../../components/ui';
import { Drawer, useFeedback } from '../../components/feedback';
import { SortList } from '../../components/SortList';
import { DynamicFields, initialDynamicValues, type DynamicSchema } from '../../components/DynamicFields';

function feeText(p: PaymentMethod): string {
  const parts: string[] = [];
  const pct = Number(p.handling_fee_percent || 0);
  const fixed = Number(p.handling_fee_fixed || 0);
  if (pct) parts.push(`${pct}%`);
  if (fixed) parts.push(`¥${(fixed / 100).toFixed(2)}`);
  return parts.length ? parts.join(' + ') : '无';
}

function PaymentForm({ payment, onClose, onSaved }: { payment: PaymentMethod | null; onClose: () => void; onSaved: () => void }) {
  const fb = useFeedback();
  const [name, setName] = useState(payment?.name ?? '');
  const [icon, setIcon] = useState(payment?.icon ?? '');
  const [notifyDomain, setNotifyDomain] = useState(payment?.notify_domain ?? '');
  const [feePercent, setFeePercent] = useState(payment?.handling_fee_percent != null ? String(payment.handling_fee_percent) : '');
  // 固定手续费库里存分，界面上用元
  const [feeFixed, setFeeFixed] = useState(payment?.handling_fee_fixed ? String(payment.handling_fee_fixed / 100) : '');
  const [gateway, setGateway] = useState(payment?.payment ?? '');
  const [schema, setSchema] = useState<DynamicSchema>({});
  const [loaded, setLoaded] = useState<Record<string, any>>({});
  const [config, setConfig] = useState<Record<string, any>>({});
  const [formLoading, setFormLoading] = useState(false);
  const [formError, setFormError] = useState<Error | null>(null);
  const [attempt, setAttempt] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const methods = useAsync((signal) => api.get<{ data: string[] }>('/payment/getPaymentMethods', { signal }).then((r) => Object.values(r.data ?? {})), []);

  useEffect(() => {
    setSchema({});
    setFormError(null);
    setLoaded({});
    setConfig({});
    setError('');
    if (!gateway) {
      setFormLoading(false);
      return;
    }
    const ctrl = new AbortController();
    setFormLoading(true);
    // 编辑时带上 id：表单里是这条支付方式已保存的配置（密钥为掩码）
    api.post<{ data: DynamicSchema }>('/payment/getPaymentForm', { payment: gateway, ...(payment?.payment === gateway ? { id: payment.id } : {}) }, { signal: ctrl.signal })
      .then((r) => {
        if (ctrl.signal.aborted) return;
        const s = r.data ?? {};
        const init = initialDynamicValues(s);
        setSchema(s);
        setLoaded(init);
        setConfig(init);
      })
      .catch((e) => {
        if (ctrl.signal.aborted) return;
        setSchema({});
        setFormError(e instanceof Error ? e : new Error('请稍后重试'));
      })
      .finally(() => !ctrl.signal.aborted && setFormLoading(false));
    return () => ctrl.abort();
  }, [gateway, payment, attempt]);

  const epay = ['EPay', 'EPays'].includes(gateway) && Boolean(schema.api_version);
  const v2 = epay && config.api_version === 'v2';
  const fields = Object.fromEntries(Object.entries(schema).filter(([k]) => {
    if (!epay) return true;
    return v2 ? k !== 'key' : !['merchant_private_key', 'platform_public_key'].includes(k);
  }));
  const submit = async () => {
    if (busy || formError || methods.loading || methods.error) return;
    if (name.trim().length < 2 || name.trim().length > 30) return setError('显示名称需要 2 到 30 个字');
    if (!gateway) return setError('请选择支付接口');
    if (formLoading || Object.keys(fields).length === 0) return setError('请等待支付表单加载成功');
    if (notifyDomain && !/^https?:\/\/\S+/.test(notifyDomain)) return setError('自定义通知域名需要以 http:// 或 https:// 开头');
    if (feePercent && !validPrice(feePercent, 99.99)) return setError('百分比手续费须为 0 至 99.99，最多两位小数');
    if (feeFixed && !validPrice(feeFixed)) return setError('固定手续费须为 0 至 21474836.47 元，最多两位小数');
    const pct = feePercent === '' ? null : Number(feePercent);
    const fixed = feeFixed === '' ? null : Math.round(Number(feeFixed) * 100);
    setBusy(true);
    setError('');
    try {
      await api.post('/payment/save', {
        ...(payment ? { id: payment.id } : {}),
        name: name.trim(),
        icon: icon.trim() || null,
        payment: gateway,
        config: Object.fromEntries(Object.keys(fields).map((key) => [key, config[key]])),
        notify_domain: notifyDomain.trim() || null,
        handling_fee_fixed: fixed,
        handling_fee_percent: pct,
      });
      fb.success(payment ? '支付方式已保存' : '支付方式已添加');
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : '保存失败');
    } finally {
      setBusy(false);
    }
  };

  const methodList = methods.data ?? [];
  return (
    <Drawer submitting={busy} open title={payment ? '编辑支付方式' : '添加支付方式'} subtitle={payment ? `#${payment.id} · ${payment.payment}` : undefined} onClose={onClose} width={720}
      footer={<><Button variant="ghost" disabled={busy} onClick={onClose}>取消</Button><Button variant="primary" loading={busy} disabled={formLoading || !!formError || methods.loading || !!methods.error || !Object.keys(fields).length} onClick={submit}>保存</Button></>}
    >
      <form className="form-grid" onSubmit={(e) => { e.preventDefault(); submit(); }}>
        <div className="form-section">基本信息</div>
        <Field label="显示名称" required hint="用户支付时看到的名称">
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="例如：支付宝" autoFocus />
        </Field>
        <Field label="支付接口" required hint={payment ? '更换接口后需要重新填写下方配置' : undefined}>
          <Select value={gateway} disabled={busy || methods.loading || !!methods.error} onChange={(e) => setGateway(e.target.value)}>
            <option value="">{methods.loading ? '加载中…' : '请选择支付接口'}</option>
            {methodList.map((m) => <option key={m} value={m}>{m}</option>)}
            {gateway && !methodList.includes(gateway) && !methods.loading && !methods.error && <option value={gateway}>{gateway}（未启用）</option>}
          </Select>
        </Field>
        {methods.error ? <div className="field-full"><LoadFailure title="支付接口列表加载失败" error={methods.error} onRetry={methods.reload} /></div> : null}
        <Field label="图标 URL" full hint="可选，显示在支付方式名称前">
          <Input value={icon} onChange={(e) => setIcon(e.target.value)} placeholder="https://example.com/alipay.svg" />
        </Field>
        <Field label="自定义通知域名" full hint="网关回调使用的域名，留空则使用站点网址">
          <Input value={notifyDomain} onChange={(e) => setNotifyDomain(e.target.value)} placeholder="https://pay.example.com" />
        </Field>
        <Field label="百分比手续费" hint="按用户实付金额计算，费率须低于 100%">
          <Input type="number" step="0.01" min={0} max={99.99} value={feePercent} onChange={(e) => setFeePercent(e.target.value)} placeholder="0" suffix="%" />
        </Field>
        <Field label="固定手续费" hint="每笔收取一次，零元订单免收">
          <Input type="number" step="0.01" min={0} value={feeFixed} onChange={(e) => setFeeFixed(e.target.value)} placeholder="0" suffix="元" />
        </Field>
        <div className="field-full field-hint">用户实付 =（抵扣后应付金额 + 固定手续费）÷（1 − 费率），四舍五入到分。</div>
        {gateway && (
          <>
            <div className="form-section">接口配置</div>
            <div className="field-full">
              {formLoading ? <Spinner /> : formError ? <LoadFailure title="支付方式表单加载失败" error={formError} onRetry={() => setAttempt((n) => n + 1)} /> : Object.keys(schema).length === 0 ? (
                <Empty title="这个接口没有需要填写的配置" />
              ) : (
                <DynamicFields schema={fields} values={config} original={loaded} onChange={(k, v) => setConfig((c) => ({ ...c, [k]: v }))} />
              )}
            </div>
          </>
        )}
        {error && <div className="form-error field-full" role="alert">{error}</div>}
      </form>
    </Drawer>
  );
}

export default function PaymentsPage() {
  const fb = useFeedback();
  const { data, loading, error, reload, setData } = useAsync((signal) => api.get<{ data: PaymentMethod[] }>('/payment/fetch', { signal }).then((r) => r.data ?? []), []);
  const list = useMemo(() => data ?? [], [data]);
  const [editing, setEditing] = useState<PaymentMethod | 'new' | null>(null);
  const [sorting, setSorting] = useState(false);
  const [toggling, setToggling] = useState(false);

  const toggle = async (p: PaymentMethod) => {
    if (toggling || loading || error) return;
    setToggling(true);
    // payment/show 是切换接口
    setData(list.map((x) => (x.id === p.id ? { ...x, enable: !x.enable } : x)));
    try {
      await api.post('/payment/show', { id: p.id });
      fb.success(p.enable ? `已停用「${p.name}」` : `已启用「${p.name}」`);
    } catch (e) {
      fb.error(e);
    } finally {
      setToggling(false);
      reload();
    }
  };

  const drop = async (p: PaymentMethod) => {
    const ok = await fb.confirm({ title: `删除支付方式「${p.name}」？`, description: '删除后用户将无法再用它支付，已有订单不受影响。', confirmText: '删除', danger: true });
    if (!ok) return;
    try {
      await api.post('/payment/drop', { id: p.id });
      fb.success('已删除');
      reload();
    } catch (e) {
      fb.error(e);
    }
  };

  const copy = async (text: string) => {
    if (await copyText(text)) fb.success('回调地址已复制');
    else fb.toast('复制失败，请手动复制', 'error');
  };

  return (
    <>
      <PageHeader
        title="支付配置"
        description="用户下单时可选的支付方式，按排序从上到下展示。"
        actions={<>
          <Button icon={<ArrowUpDown size={16} />} onClick={() => setSorting(true)} disabled={list.length < 2 || loading || !!error || toggling || sorting}>调整顺序</Button>
          <Button variant="primary" icon={<Plus size={16} />} disabled={sorting} onClick={() => setEditing('new')}>添加支付方式</Button>
        </>}
      />
      {sorting ? (
        <SortList
          title="调整支付方式顺序"
          items={list}
          rowKey={(p) => p.id}
          render={(p) => <><span className="cell-main">{p.name}</span><span className="code-chip">{p.payment}</span>{!p.enable && <Badge>已停用</Badge>}</>}
          onClose={() => setSorting(false)}
          onSave={async (items) => {
            try {
              await api.post('/payment/sort', { ids: items.map((p) => p.id) });
              fb.success('排序已保存');
              setSorting(false);
              reload();
            } catch (e) {
              fb.error(e);
            }
          }}
        />
      ) : loading && !data ? <Card><Spinner /></Card> : error ? <Card><LoadFailure title="支付方式加载失败" error={error} onRetry={reload} /></Card> : list.length === 0 ? (
        <Card>
          <Empty title="还没有支付方式" description="添加后用户下单时才能付款" icon={<CreditCard size={22} />} action={<Button variant="primary" icon={<Plus size={16} />} disabled={sorting} onClick={() => setEditing('new')}>添加支付方式</Button>} />
        </Card>
      ) : (
        <div className="pay-grid">
          {list.map((p) => (
            <Card key={p.id} className={`pay-card${p.enable ? '' : ' is-muted'}`}>
              <div className="pay-head">
                <span className="pay-icon">{p.icon ? <img src={p.icon} alt="" /> : <CreditCard size={18} />}</span>
                <div className="pay-title">
                  <b>{p.name}</b>
                  <span className="row small muted" style={{ gap: 6 }}><span className="code-chip">{p.payment}</span>#{p.id}</span>
                </div>
                <Switch disabled={loading || toggling} checked={!!p.enable} onChange={() => toggle(p)} label={<span className="sr-only">{p.name} 启用</span>} />
              </div>
              <dl className="pay-meta">
                <div><dt>手续费</dt><dd>{feeText(p)}</dd></div>
                <div><dt>状态</dt><dd>{p.enable ? <Badge tone="success" dot>启用中</Badge> : <Badge>已停用</Badge>}</dd></div>
              </dl>
              <div className="copy-line" title={p.notify_url}>
                <span className="mono small">{p.notify_url}</span>
                <Button size="sm" variant="ghost" icon={<Copy size={13} />} onClick={() => copy(p.notify_url)} aria-label={`复制 ${p.name} 回调地址`}>复制</Button>
              </div>
              <div className="pay-actions">
                <Button size="sm" variant="ghost" icon={<Pencil size={14} />} onClick={() => setEditing(p)}>编辑</Button>
                <Menu items={[{ label: '删除', icon: <Trash2 size={15} />, danger: true, onClick: () => drop(p) }]} />
              </div>
            </Card>
          ))}
        </div>
      )}
      {editing && (
        <PaymentForm
          payment={editing === 'new' ? null : editing}
          onClose={() => setEditing(null)}
          onSaved={() => { setEditing(null); reload(); }}
        />
      )}
    </>
  );
}

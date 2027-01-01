import { useState } from 'react';
import { api, ApiError, downloadBlob } from '../../lib/api';
import { usePlanCatalog } from '../../lib/catalog';
import { localInputToTs, tsToLocalInput } from '../../lib/format';
import { PERIODS, type Coupon } from '../../lib/types';
import { Button, CheckItem, Field, Input, OptionStatus, Segmented } from '../../components/ui';
import { Drawer, Modal, useFeedback } from '../../components/feedback';

const PRESETS: Array<[string, number]> = [['1 周', 7], ['2 周', 14], ['1 个月', 30], ['3 个月', 90], ['6 个月', 180], ['1 年', 365]];

const numOrNull = (v: string): number | null => (v.trim() === '' ? null : Number(v));

type FormActions = { onClose: () => void; onSaved: () => void; onRefresh: () => void };

function writeError(error: unknown, refresh: () => void): string {
  const apiError = error instanceof ApiError ? error : null;
  if (!apiError || !apiError.status || apiError.status >= 500 || (apiError.body === null && apiError.status === 200)) {
    // A proxy may lose the response after commit. Refresh the list without replaying the request.
    refresh();
    if (!apiError?.body && apiError?.status !== 200) {
      const reason = apiError?.status ? `HTTP ${apiError.status}` : '网络中断或超时';
      return `未能确认优惠券保存结果（${reason}），请先核对列表，避免重复提交`;
    }
  }
  return error instanceof Error ? error.message : '保存失败';
}

function codeError(value: string, editing: boolean) {
  if (editing && !value) return '修改时券码不能为空';
  if ([...value].length > 255) return '券码不能超过 255 个字符';
  return '';
}

function CodeField({ value, onChange, editing, focus }: { value: string; onChange: (v: string) => void; editing: boolean; focus?: boolean }) {
  return (
    <Field label="自定义券码" required={editing} full={editing} hint={editing ? '保存后旧券码失效，剩余次数和使用记录保留' : '留空自动生成 8 位券码'}>
      <Input value={value} onChange={(e) => onChange(e.target.value)} className="mono" placeholder={editing ? '输入新券码' : '输入券码或留空'}
        autoFocus={focus} autoComplete="off" autoCapitalize="none" autoCorrect="off" spellCheck={false} />
    </Field>
  );
}

export function CouponCodeDialog({ coupon, onClose, onSaved, onRefresh }: FormActions & { coupon: Coupon }) {
  const fb = useFeedback();
  const [code, setCode] = useState(coupon.code);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const next = code.trim();
  const submit = async () => {
    if (busy || next === coupon.code) return;
    const invalid = codeError(next, true);
    if (invalid) return setError(invalid);
    setBusy(true);
    setError('');
    try {
      await api.post('/coupon/update', { id: coupon.id, original_code: coupon.code, code: next });
      fb.success('券码已修改');
      onSaved();
    } catch (e) {
      setError(writeError(e, onRefresh));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal open title="修改券码" submitting={busy} onClose={onClose} width={440}
      footer={<><Button variant="ghost" disabled={busy} onClick={onClose}>取消</Button><Button variant="primary" disabled={next === coupon.code} loading={busy} onClick={submit}>保存</Button></>}>
      <form className="form-grid" onSubmit={(e) => { e.preventDefault(); submit(); }}>
        <div className="field-full muted small" style={{ overflowWrap: 'anywhere' }}>{coupon.name} · 原券码 {coupon.code}</div>
        <CodeField value={code} onChange={setCode} editing focus />
        {error && <div className="form-error field-full" role="alert">{error}</div>}
      </form>
    </Modal>
  );
}

export function CouponForm({ coupon, onClose, onSaved, onRefresh }: FormActions & { coupon: Coupon | null }) {
  const fb = useFeedback();
  const planQuery = usePlanCatalog();
  const { plans } = planQuery;
  const now = Math.floor(Date.now() / 1000);
  const [name, setName] = useState(coupon?.name ?? '');
  const [type, setType] = useState<1 | 2>((coupon?.type as 1 | 2) ?? 1);
  // 金额类在界面上用「元」，提交时换成「分」；比例类就是百分比
  const [value, setValue] = useState(coupon ? String(coupon.type === 1 ? coupon.value / 100 : coupon.value) : '');
  const [startedAt, setStartedAt] = useState<number | null>(coupon?.started_at ?? now);
  const [endedAt, setEndedAt] = useState<number | null>(coupon?.ended_at ?? now + 7 * 86400);
  const [limitUse, setLimitUse] = useState(coupon?.limit_use != null ? String(coupon.limit_use) : '');
  const [limitUseWithUser, setLimitUseWithUser] = useState(coupon?.limit_use_with_user != null ? String(coupon.limit_use_with_user) : '');
  const [planIds, setPlanIds] = useState<number[]>((coupon?.limit_plan_ids ?? []).map(Number));
  const [periods, setPeriods] = useState<string[]>(coupon?.limit_period ?? []);
  const [code, setCode] = useState(coupon?.code ?? '');
  const [count, setCount] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const custom = code.trim();
  const quantity = coupon ? null : numOrNull(count);
  const batch = quantity === 1 && custom ? null : quantity;

  const toggle = <T,>(list: T[], set: (v: T[]) => void, v: T, on: boolean) => set(on ? [...list, v] : list.filter((x) => x !== v));

  const submit = async () => {
    if (busy) return;
    const n = Number(value);
    if (!name.trim()) return setError('请填写优惠券名称');
    const invalid = codeError(custom, !!coupon);
    if (invalid) return setError(invalid);
    if (batch !== null && (!Number.isInteger(batch) || batch < 1 || batch > 500)) return setError('批量生成数量须为 1–500 的整数');
    if (batch && custom) return setError('自定义券码只能生成一张，请清空批量数量或填写 1');
    if (value.trim() === '' || !Number.isFinite(n) || n <= 0) return setError(type === 1 ? '请填写优惠金额' : '请填写优惠比例');
    if (type === 1 && Math.round(n * 100) / 100 !== n) return setError('优惠金额最多保留两位小数');
    if (type === 2 && n > 100) return setError('优惠比例不能超过 100%');
    if (type === 2 && !Number.isInteger(n)) return setError('优惠比例只能是整数');
    if (!startedAt || !endedAt) return setError('请填写有效期');
    if (endedAt <= startedAt) return setError('结束时间必须晚于开始时间');
    if ([limitUse, limitUseWithUser].some(v => v.trim() && (!Number.isSafeInteger(Number(v)) || Number(v) < 0))) {
      return setError('使用次数须为不小于 0 的整数，留空不限制');
    }
    setBusy(true);
    setError('');
    const payload = {
      ...(coupon ? { id: coupon.id, original_code: coupon.code } : {}),
      name: name.trim(),
      type,
      value: type === 1 ? Math.round(n * 100) : n,
      started_at: startedAt,
      ended_at: endedAt,
      // A redemption while the editor is open must not be undone by an unrelated edit.
      ...(!coupon || numOrNull(limitUse) !== coupon.limit_use ? { limit_use: numOrNull(limitUse) } : {}),
      limit_use_with_user: numOrNull(limitUseWithUser),
      limit_plan_ids: planIds,
      limit_period: periods,
      code: custom || null,
      ...(batch ? { generate_count: batch } : {}),
    };
    try {
      if (batch) {
        // 批量生成时接口直接返回 CSV 文本
        const res = await api.post<Blob>('/coupon/generate', payload, { blob: true });
        if (res instanceof Blob) downloadBlob(res, `coupons_${Date.now()}.csv`);
        fb.success(`已生成 ${batch} 张优惠券，CSV 已下载`);
      } else {
        await api.post('/coupon/generate', payload);
        fb.success(coupon ? '已保存' : '已创建，默认停用，在列表里打开「启用」后用户才能使用');
      }
      onSaved();
    } catch (e) {
      setError(writeError(e, onRefresh));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Drawer submitting={busy} open title={coupon ? '编辑优惠券' : '添加优惠券'} subtitle={coupon ? <div className="ellipsis">{coupon.code}</div> : '支持按金额或按比例优惠，可限制套餐、周期和次数'} onClose={onClose} width={680}
      footer={<>
        {error && <div className="form-error" role="alert" style={{ flexBasis: '100%', overflowWrap: 'anywhere' }}>{error}</div>}
        <Button variant="ghost" disabled={busy} onClick={onClose}>取消</Button>
        <Button variant="primary" loading={busy} onClick={submit}>{coupon ? '保存' : batch !== null ? '批量生成' : '创建'}</Button>
      </>}
    >
      <form className="form-grid" onSubmit={(e) => { e.preventDefault(); submit(); }}>
        <div className="form-section">基本信息</div>
        <Field label="优惠券名称" required full>
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="例如：新年八折券" autoFocus />
        </Field>
        <CodeField value={code} onChange={setCode} editing={!!coupon} />
        {!coupon && (
          <Field label="批量生成数量" hint={custom ? '已填写券码，数量请留空或填 1' : '填写 1–500，随机生成并启用，下载 CSV'}>
            <Input type="number" min={1} max={500} step={1} value={count} onChange={(e) => setCount(e.target.value)} placeholder="只生成一张" suffix="张" />
          </Field>
        )}
        <Field label="优惠方式" required group>
          <Segmented value={type} onChange={(v) => { setType(v); setValue(''); }} options={[{ value: 1, label: '按金额' }, { value: 2, label: '按比例' }]} />
        </Field>
        <Field label={type === 1 ? '优惠金额' : '优惠比例'} required hint={type === 1 ? '下单时直接减去这个金额' : '例如 20 表示减免 20%（相当于八折）'}>
          <Input type="number" min={0} step={type === 1 ? '0.01' : '1'} value={value} onChange={(e) => setValue(e.target.value)} suffix={type === 1 ? '元' : '%'} placeholder="0" />
        </Field>

        <div className="form-section">有效期</div>
        <Field label="开始时间" required>
          <Input type="datetime-local" value={tsToLocalInput(startedAt)} onChange={(e) => setStartedAt(localInputToTs(e.target.value))} />
        </Field>
        <Field label="结束时间" required>
          <Input type="datetime-local" value={tsToLocalInput(endedAt)} onChange={(e) => setEndedAt(localInputToTs(e.target.value))} />
        </Field>
        <div className="field-full row wrap" style={{ gap: 6 }}>
          <span className="muted small">从开始时间起：</span>
          {PRESETS.map(([label, days]) => (
            <button key={label} type="button" className="chip-btn" onClick={() => setEndedAt((startedAt ?? now) + days * 86400)}>{label}</button>
          ))}
        </div>

        <div className="form-section">使用限制</div>
        <Field label={coupon ? '剩余使用次数' : '最大使用次数'} hint="所有用户合计，留空不限制">
          <Input type="number" min={0} step={1} value={limitUse} onChange={(e) => setLimitUse(e.target.value)} placeholder="不限制" suffix="次" />
        </Field>
        <Field label="每个用户可用次数" hint="留空不限制">
          <Input type="number" min={0} step={1} value={limitUseWithUser} onChange={(e) => setLimitUseWithUser(e.target.value)} placeholder="不限制" suffix="次" />
        </Field>
        <Field label="指定套餐" full group hint={planIds.length ? `仅限勾选的 ${planIds.length} 个套餐使用` : '都不勾选表示所有套餐可用'}>
          <div className="check-list">
            {plans.map((p) => <CheckItem key={p.id} label={p.name} checked={planIds.includes(p.id)} onChange={(on) => toggle(planIds, setPlanIds, p.id, on)} />)}
            <OptionStatus label="套餐" query={planQuery} />
            {!planQuery.loading && !planQuery.error && planIds.filter((id) => !plans.some((p) => p.id === id)).map((id) => <CheckItem key={id} label={`#${id}（已删除）`} checked onChange={(on) => toggle(planIds, setPlanIds, id, on)} />)}
            {!planQuery.loading && !planQuery.error && !plans.length && <span className="muted small">还没有套餐</span>}
          </div>
        </Field>
        <Field label="指定周期" full group hint={periods.length ? `仅限勾选的周期使用` : '都不勾选表示所有周期可用'}>
          <div className="check-list">
            {PERIODS.map((p) => <CheckItem key={p.key} label={p.label} checked={periods.includes(p.key)} onChange={(on) => toggle(periods, setPeriods, p.key, on)} />)}
          </div>
        </Field>
      </form>
    </Drawer>
  );
}

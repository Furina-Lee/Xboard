import { useState } from 'react';
import { Modal, useFeedback } from '../../components/feedback';
import { Button, Field, Input, OptionStatus, Select, Switch } from '../../components/ui';
import { api } from '../../lib/api';
import type { PlanCatalog } from '../../lib/catalog';

export type BatchAction = 'extend' | 'add_traffic' | 'set_plan' | 'unban';

const TITLES: Record<BatchAction, string> = {
  extend: '批量延长到期',
  add_traffic: '批量增加流量',
  set_plan: '批量更换套餐',
  unban: '批量解除封禁',
};

/** 用户批量修改：范围（已选/筛选结果/全部）由用户列表传入，与发邮件、封禁一致 */
export function BatchUpdateModal({ action: initialAction, scopeText, body, planQuery, onClose, onDone }: {
  action?: BatchAction; scopeText: string; body: Record<string, unknown>; planQuery: PlanCatalog; onClose: () => void; onDone: () => void;
}) {
  const fb = useFeedback();
  const { plans } = planQuery;
  const plansUnavailable = planQuery.loading || !!planQuery.error || !plans.length;
  const [action, setAction] = useState<BatchAction>(initialAction ?? 'extend');
  const [days, setDays] = useState('3');
  const [includeExpired, setIncludeExpired] = useState(false);
  const [gb, setGb] = useState('10');
  const [planId, setPlanId] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const describe = () => {
    if (action === 'extend') return <>到期时间延后 <b>{days} 天</b>{includeExpired ? '（已过期的从今天起算）' : '（只延长还没过期的用户）'}</>;
    if (action === 'add_traffic') return <>总流量增加 <b>{gb} GB</b></>;
    if (action === 'set_plan') return <>套餐改为 <b>{plans.find((p) => String(p.id) === planId)?.name}</b>，权限组跟随套餐</>;
    return <>已封禁的用户恢复正常</>;
  };

  const submit = async () => {
    if (busy) return;
    setError('');
    const payload: Record<string, unknown> = { ...body, action };
    if (action === 'extend') {
      const n = Number(days);
      if (!Number.isInteger(n) || n < 1 || n > 3650) return setError('天数需为 1–3650 的整数');
      payload.days = n;
      payload.include_expired = includeExpired;
    }
    if (action === 'add_traffic') {
      const n = Number(gb);
      if (!(n >= 0.01 && n <= 100000)) return setError('流量需在 0.01 至 100000 GB 之间');
      payload.traffic_gb = n;
    }
    if (action === 'set_plan') {
      if (plansUnavailable || !plans.some(p => String(p.id) === planId)) return setError('请选择套餐');
      payload.plan_id = Number(planId);
    }
    setBusy(true);
    try {
      const { data } = await api.post<{ data: { matched: number; confirmation: string } }>('/user/batchUpdate', payload);
      if (!data.matched) return setError('没有符合条件的普通用户，未做修改');
      if (!data.confirmation) return setError('未收到确认凭据，请刷新后重试');
      const ok = await fb.confirm({
        title: `确认${TITLES[action].replace('批量', '')}？`,
        description: <>{scopeText}中有 <b>{data.matched} 人</b> 符合条件。{describe()}。操作会写入日志，无法一键撤销。</>,
        confirmText: '确认执行',
        typeToConfirm: body.scope === 'all' ? '全部用户' : undefined,
      });
      if (!ok) return;
      const res = await api.post<{ data: { matched: number; updated: number } }>('/user/batchUpdate', {
        ...payload, confirmation: data.confirmation,
      });
      const { matched, updated } = res.data;
      if (!Number.isInteger(updated) || updated < 0 || updated > matched || matched !== data.matched) {
        throw new Error('无法确认实际更新人数，请刷新后核对，避免重复执行');
      }
      fb.success(matched === 0 ? '没有符合条件的用户，未做修改' : `已修改 ${updated} 个用户`);
      onDone();
    } catch (e) {
      fb.error(e);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal submitting={busy} open title={initialAction ? TITLES[action] : '批量管理'} subtitle={`${scopeText} · 已排除管理员和员工`} onClose={onClose} width={480}
      footer={
        <>
          <Button variant="ghost" disabled={busy} onClick={onClose}>取消</Button>
          <Button variant="primary" loading={busy} disabled={action === 'set_plan' && plansUnavailable} onClick={submit}>预览影响人数</Button>
        </>
      }
    >
      <fieldset disabled={busy} className="stack" style={{ gap: 14, minWidth: 0, margin: 0, padding: 0, border: 0 }}>
        {!initialAction && (
          <Field label="批量操作">
            <Select aria-label="批量操作" value={action} onChange={(e) => { setAction(e.target.value as BatchAction); setError(''); }}>
              {Object.entries(TITLES).map(([id, text]) => <option key={id} value={id}>{text}</option>)}
            </Select>
          </Field>
        )}
        {action === 'extend' && (
          <>
            <Field label="延长天数" required hint="常用于节点故障补偿、活动赠送。长期有效（无到期时间）的用户不受影响。">
              <Input type="number" inputMode="numeric" min={1} value={days} onChange={(e) => setDays(e.target.value)} suffix="天" />
            </Field>
            <div className="chips">
              {[1, 3, 7, 30].map((d) => <button key={d} type="button" className="chip-btn" onClick={() => setDays(String(d))}>{d} 天</button>)}
            </div>
            <Switch checked={includeExpired} onChange={setIncludeExpired} label="已过期的用户也延长（从今天起算）" />
          </>
        )}
        {action === 'add_traffic' && (
          <>
            <Field label="增加流量" required hint="加在当前总流量上，不影响已用流量。">
              <Input type="number" inputMode="decimal" min={0.01} step={0.01} value={gb} onChange={(e) => setGb(e.target.value)} suffix="GB" />
            </Field>
            <div className="chips">
              {[10, 50, 100, 500].map((d) => <button key={d} type="button" className="chip-btn" onClick={() => setGb(String(d))}>{d} GB</button>)}
            </div>
          </>
        )}
        {action === 'set_plan' && <OptionStatus label="套餐" query={planQuery} />}
        {action === 'set_plan' && !planQuery.error && !planQuery.loading && !plans.length && <span className="muted">还没有可分配的套餐</span>}
        {action === 'set_plan' && (
          <Field label="新套餐" required hint="只改套餐和权限组，到期时间和流量保持不变，与单个编辑用户时一致。">
            <Select value={planId} disabled={plansUnavailable} onChange={(e) => setPlanId(e.target.value)}>
              <option value="">请选择</option>
              {plans.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </Select>
          </Field>
        )}
        {action === 'unban' && <p className="muted" style={{ margin: 0 }}>只处理范围内已封禁的用户，正常用户不受影响。解封后用户需要重新登录。</p>}
        {error && <div className="form-error" role="alert">{error}</div>}
      </fieldset>
    </Modal>
  );
}

import { useState } from 'react';
import { Modal, useFeedback } from '../../components/feedback';
import { Button, Field, Input, LoadFailure, Select } from '../../components/ui';
import { api } from '../../lib/api';
import { usePlanCatalog } from '../../lib/catalog';
import { validPrice } from '../../lib/format';
import { PERIODS, type Plan } from '../../lib/types';

function listedPrice(plan: Plan | undefined, period: string): string {
  const key = PERIODS.find((p) => p.legacy === period)?.key;
  const value = key ? plan?.prices?.[key] : null;
  return value == null ? '' : String(value).trim();
}

/**
 * 手动分配订单（order/assign）。参数与旧后台一致：
 * email、plan_id、period（旧版周期键，如 month_price）、total_amount（分）。
 * 生成的是「待支付」订单，需要再标记为已支付才会开通。
 */
export function AssignOrderModal({ email: initialEmail, onClose, onDone }: { email?: string; onClose: () => void; onDone: (tradeNo: string) => void }) {
  const fb = useFeedback();
  const { plans, loading, error: loadError, reload } = usePlanCatalog(true);
  const [email, setEmail] = useState(initialEmail ?? '');
  const [planId, setPlanId] = useState('');
  const [period, setPeriod] = useState('');
  const [amount, setAmount] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const plan = plans.find((p) => String(p.id) === planId);
  const selectPrice = (nextPlan: string, nextPeriod: string) => {
    setPlanId(nextPlan);
    setPeriod(nextPeriod);
    setAmount(listedPrice(plans.find((p) => String(p.id) === nextPlan), nextPeriod));
    setError('');
  };

  const submit = async () => {
    if (busy || loading || loadError) return;
    setError('');
    if (!email.trim()) return setError('请填写用户邮箱');
    if (!plan) return setError('请选择套餐');
    if (!period) return setError('请选择周期');
    const cents = Math.round(Number(amount) * 100);
    if (!validPrice(amount)) {
      return setError('请填写 0 至 21474836.47 元的金额，最多两位小数');
    }
    setBusy(true);
    try {
      const r = await api.post<{ data: string }>('/order/assign', {
        email: email.trim(),
        plan_id: Number(planId),
        period,
        total_amount: cents,
      });
      fb.success('订单已创建（待支付），可在订单列表中标记为已支付');
      onDone(r.data);
    } catch (e) {
      setError(e instanceof Error ? e.message : '创建失败');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal submitting={busy} open title="分配订单" subtitle="为用户创建一笔待支付订单" onClose={onClose} width={480}
      footer={
        <>
          <Button variant="ghost" disabled={busy} onClick={onClose}>取消</Button>
          <Button variant="primary" loading={busy} disabled={loading || !plans.length || !!loadError} onClick={submit}>创建订单</Button>
        </>
      }
    >
      <div className="stack" style={{ gap: 14 }}>
        <Field label="用户邮箱" required>
          <Input value={email} onChange={(e) => setEmail(e.target.value)} placeholder="user@example.com" autoFocus={!initialEmail} />
        </Field>
        {loadError ? <LoadFailure title="套餐加载失败" error={loadError} onRetry={reload} /> : null}
        <Field label="套餐" required hint={!loadError && !loading && !plans.length ? '还没有套餐，请先添加套餐' : undefined}>
          <Select value={planId} disabled={busy || loading || !plans.length} onChange={(e) => selectPrice(e.target.value, period)}>
            <option value="">请选择</option>
            {plans.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </Select>
        </Field>
        <Field label="周期" required>
          <Select value={period} disabled={busy} onChange={(e) => selectPrice(planId, e.target.value)}>
            <option value="">请选择</option>
            {PERIODS.map((p) => {
              const price = plan?.prices?.[p.key];
              return <option key={p.legacy} value={p.legacy}>{p.label}{price != null ? `（¥${price}）` : ''}</option>;
            })}
          </Select>
        </Field>
        <Field label="支付金额" required hint={plan && period && !listedPrice(plan, period) ? '此周期未定价，请手动填写金额' : '选择套餐和周期后会按定价自动填入'}>
          <Input type="number" min={0} step="0.01" disabled={busy} value={amount} onChange={(e) => setAmount(e.target.value)} suffix="元" />
        </Field>
        {error && <div className="form-error" role="alert">{error}</div>}
      </div>
    </Modal>
  );
}

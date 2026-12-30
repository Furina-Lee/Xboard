import { useState } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { api } from '../../../lib/api';
import { usePlanCatalog } from '../../../lib/catalog';
import { localInputToTs, tsToLocalInput } from '../../../lib/format';
import { GIFT_CARD_TYPES, type GiftCardTemplate } from '../../../lib/types';
import { Button, CheckItem, Field, Input, OptionStatus, Segmented, Select, Switch, Textarea } from '../../../components/ui';
import { Drawer, useFeedback } from '../../../components/feedback';

type Obj = Record<string, unknown>;
const GB = 1024 ** 3;

/** 后端把空对象存成 []，读出来统一当对象处理 */
const asObj = (v: unknown): Obj => (v && typeof v === 'object' && !Array.isArray(v) ? { ...(v as Obj) } : {});
const str = (v: unknown) => (v == null || v === '' ? '' : String(v));
const amount = (v: unknown, scale: number) => (str(v) && Number.isFinite(Number(v)) ? String(Number(v) / scale) : '');
const yuan = (cents: unknown) => amount(cents, 100);
const gb = (bytes: unknown) => amount(bytes, GB);
const positiveInt = (v: string) => Number.isSafeInteger(Number(v)) && Number(v) > 0;
const quantityKeys = ['balance', 'transfer_enable', 'expire_days', 'device_limit'];
const hasReward = (o: Obj) => quantityKeys.some((key) => Number(o[key]) > 0);

interface RandomItem { original?: Obj; weight: string; balance: string; transfer_enable: string; expire_days: string; device_limit: string }

/** 把表单里的字符串写回对象：空则删掉该键，否则按换算函数写入 */
function put(o: Obj, key: string, v: string, conv: (n: number) => number = (n) => n) {
  if (v.trim() === '' || isNaN(Number(v))) delete o[key];
  else o[key] = conv(Number(v));
}

export function TemplateForm({ template, onClose, onSaved }: { template: GiftCardTemplate | null; onClose: () => void; onSaved: () => void }) {
  const fb = useFeedback();
  const planQuery = usePlanCatalog();
  const { plans } = planQuery;
  const r0 = asObj(template?.rewards);
  const c0 = asObj(template?.conditions);
  const l0 = asObj(template?.limits);
  const s0 = asObj(template?.special_config);

  const [name, setName] = useState(template?.name ?? '');
  const [description, setDescription] = useState(template?.description ?? '');
  const [type, setType] = useState(Number(template?.type ?? 1));
  const [status, setStatus] = useState(template ? !!template.status : true);
  const [sort, setSort] = useState(String(template?.sort ?? 0));
  const [themeColor, setThemeColor] = useState(template?.theme_color || '#1890ff');
  const [icon, setIcon] = useState(template?.icon ?? '');
  const [bg, setBg] = useState(template?.background_image ?? '');

  // 奖励（余额用元、流量用 GB 显示，提交时换算回分和字节，与旧后台一致）
  const [balance, setBalance] = useState(yuan(r0.balance));
  const [transfer, setTransfer] = useState(gb(r0.transfer_enable));
  const [expireDays, setExpireDays] = useState(str(r0.expire_days));
  const [deviceLimit, setDeviceLimit] = useState(str(r0.device_limit));
  const [resetPackage, setResetPackage] = useState(!!r0.reset_package);
  const [planId, setPlanId] = useState(str(r0.plan_id));
  const [planDays, setPlanDays] = useState(str(r0.plan_validity_days));
  const [randoms, setRandoms] = useState<RandomItem[]>(
    (Array.isArray(r0.random_rewards) ? r0.random_rewards : []).map(asObj).map((x) => ({ original: x, weight: str(x.weight), balance: yuan(x.balance), transfer_enable: gb(x.transfer_enable), expire_days: str(x.expire_days), device_limit: str(x.device_limit) })),
  );

  // 使用条件与限制
  const [newUserOnly, setNewUserOnly] = useState(!!c0.new_user_only);
  const [newUserDays, setNewUserDays] = useState(str(c0.new_user_max_days));
  const [paidOnly, setPaidOnly] = useState(!!c0.paid_user_only);
  const [requireInvite, setRequireInvite] = useState(!!c0.require_invite);
  const [allowed, setAllowed] = useState<number[]>(Array.isArray(c0.allowed_plans) ? (c0.allowed_plans as number[]).map(Number) : []);
  const [disallowed, setDisallowed] = useState<number[]>(Array.isArray(c0.disallowed_plans) ? (c0.disallowed_plans as number[]).map(Number) : []);
  const [maxPerUser, setMaxPerUser] = useState(str(l0.max_use_per_user));
  const [cooldown, setCooldown] = useState(str(l0.cooldown_hours));
  const [inviteRate, setInviteRate] = useState(str(r0.invite_reward_rate ?? l0.invite_reward_rate));
  const [startTime, setStartTime] = useState<number | null>(typeof s0.start_time === 'number' ? s0.start_time : null);
  const [endTime, setEndTime] = useState<number | null>(typeof s0.end_time === 'number' ? s0.end_time : null);
  const [bonus, setBonus] = useState(str(s0.festival_bonus));

  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const setRandom = (i: number, k: keyof RandomItem, v: string) => setRandoms(randoms.map((x, j) => (j === i ? { ...x, [k]: v } : x)));
  const togglePlan = (list: number[], set: (v: number[]) => void, id: number, on: boolean) => set(on ? [...list, id] : list.filter((x) => x !== id));

  const submit = async () => {
    if (busy) return;
    if (!name.trim()) return setError('请填写模板名称');
    if (themeColor && !/^#[0-9A-Fa-f]{6}$/.test(themeColor)) return setError('主题颜色格式不正确');
    if (type === 2 && !positiveInt(planId)) return setError('套餐礼品卡需要选择一个套餐');
    if (type === 2 && planDays && !positiveInt(planDays) && planDays !== '0') return setError('套餐有效期需为整数天，留空使用默认值');
    if (type === 3 && !randoms.length) return setError('请至少添加一项随机奖励');
    if (type === 3 && randoms.some((x) => !positiveInt(x.weight))) return setError('随机奖励的权重必须是正整数');
    if (inviteRate && !(Number(inviteRate) >= 0 && Number(inviteRate) <= 1)) return setError('邀请人奖励比例需在 0 到 1 之间');
    if ([maxPerUser, cooldown, newUserOnly && newUserDays].some((v) => v && !positiveInt(v))) return setError('兑换次数、冷却小时和新用户天数需为正整数');
    if (allowed.some((p) => disallowed.includes(p))) return setError('同一套餐不能同时允许和禁止');
    if (startTime && endTime && startTime >= endTime) return setError('活动结束时间需晚于开始时间');
    if (bonus && (!(Number(bonus) >= 1) || !startTime || !endTime)) return setError('请填写完整的活动时间和不小于 1 的奖励倍数');

    // 切换类型时移除上一类型的奖励，保留外部插件扩展的键。
    const rewards = { ...r0 };
    if (type !== Number(template?.type)) {
      for (const key of [...quantityKeys, 'reset_package', 'plan_id', 'plan_validity_days', 'random_rewards']) delete rewards[key];
    }
    const quantities = (o: Obj, money: string, traffic: string, days: string, devices: string) => {
      put(o, 'balance', money, (n) => Math.round(n * 100));
      put(o, 'transfer_enable', traffic, (n) => Math.round(n * GB));
      put(o, 'expire_days', days);
      put(o, 'device_limit', devices);
      return o;
    };
    const invalid = (o: Obj) => quantityKeys.some((k) => o[k] != null && (!Number.isSafeInteger(o[k]) || Number(o[k]) < 0));
    if (type === 1) {
      quantities(rewards, balance, transfer, expireDays, deviceLimit);
      if (invalid(rewards)) return setError('奖励不能为负数，天数和设备数需为整数');
      if (!resetPackage && !hasReward(rewards)) return setError('请至少填写一项有效奖励');
      if (resetPackage) rewards.reset_package = true;
      else delete rewards.reset_package;
    } else if (type === 2) {
      put(rewards, 'plan_id', planId);
      put(rewards, 'plan_validity_days', planDays);
    } else if (type === 3) {
      const pool = randoms.map((x) => quantities({ ...x.original, weight: Number(x.weight) }, x.balance, x.transfer_enable, x.expire_days, x.device_limit));
      if (pool.some((o) => invalid(o) || !hasReward(o))) return setError('每个随机奖励项都需要有效的奖励内容');
      rewards.random_rewards = pool;
    }
    put(rewards, 'invite_reward_rate', inviteRate);

    const conditions = { ...c0 };
    conditions.new_user_only = newUserOnly;
    put(conditions, 'new_user_max_days', newUserDays);
    conditions.paid_user_only = paidOnly;
    conditions.require_invite = requireInvite;
    if (allowed.length) conditions.allowed_plans = allowed;
    else delete conditions.allowed_plans;
    if (disallowed.length) conditions.disallowed_plans = disallowed;
    else delete conditions.disallowed_plans;

    const limits = { ...l0 };
    put(limits, 'max_use_per_user', maxPerUser);
    put(limits, 'cooldown_hours', cooldown);
    put(limits, 'invite_reward_rate', inviteRate);

    const special = { ...s0 };
    if (startTime) special.start_time = startTime;
    else delete special.start_time;
    if (endTime) special.end_time = endTime;
    else delete special.end_time;
    put(special, 'festival_bonus', bonus);

    const payload = {
      name: name.trim(),
      description: description.trim() || null,
      type,
      status,
      sort: Math.max(0, Math.floor(Number(sort) || 0)),
      theme_color: themeColor || null,
      icon: icon.trim() || null,
      background_image: bg.trim() || null,
      rewards,
      conditions,
      limits,
      special_config: special,
    };
    setBusy(true);
    setError('');
    try {
      if (template) await api.post('/gift-card/update-template', { id: template.id, ...payload });
      else await api.post('/gift-card/create-template', payload);
      fb.success(template ? '模板已保存' : '模板已创建');
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : '保存失败');
    } finally {
      setBusy(false);
    }
  };

  const planChecks = (list: number[], set: (v: number[]) => void) => (
    <div className="check-list">
      {plans.map((p) => <CheckItem key={p.id} label={p.name} checked={list.includes(p.id)} onChange={(on) => togglePlan(list, set, p.id, on)} />)}
      {!planQuery.loading && !planQuery.error && !plans.length && <span className="muted small">还没有套餐</span>}
    </div>
  );

  return (
    <Drawer submitting={busy} open title={template ? '编辑礼品卡模板' : '添加礼品卡模板'} subtitle={template ? `#${template.id}` : '模板决定兑换后给用户什么奖励，以及谁能兑换'} onClose={onClose} width={760}
      footer={<>
        {error && <div className="form-error" role="alert">{error}</div>}
        <Button variant="ghost" disabled={busy} onClick={onClose}>取消</Button>
        <Button variant="primary" loading={busy} onClick={submit}>{template ? '保存' : '创建'}</Button>
      </>}
    >
      <form className="form-grid" onSubmit={(e) => { e.preventDefault(); submit(); }}>
        <OptionStatus label="套餐" query={planQuery} />
        <div className="form-section">基本信息</div>
        <Field label="模板名称" required>
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="例如：新用户 10 元礼包" autoFocus />
        </Field>
        <Field label="排序" hint="数字越小越靠前">
          <Input type="number" min={0} step={1} value={sort} onChange={(e) => setSort(e.target.value)} />
        </Field>
        <Field label="类型" required full group>
          <Segmented value={type} onChange={setType} options={Object.entries(GIFT_CARD_TYPES).map(([v, t]) => ({ value: Number(v), label: t.label }))} />
        </Field>
        <Field label="描述" full>
          <Textarea rows={2} value={description} onChange={(e) => setDescription(e.target.value)} placeholder="显示给用户的说明（可选）" />
        </Field>
        <div className="field field-switch field-full"><Switch checked={status} onChange={setStatus} label="启用（停用后不能再生成或兑换这个模板的卡）" /></div>

        <div className="form-section">奖励内容</div>
        {type === 1 && <>
          <Field label="奖励余额"><Input type="number" min={0} step="0.01" value={balance} onChange={(e) => setBalance(e.target.value)} suffix="元" placeholder="不奖励" /></Field>
          <Field label="奖励流量"><Input type="number" min={0} step="any" value={transfer} onChange={(e) => setTransfer(e.target.value)} suffix="GB" placeholder="不奖励" /></Field>
          <Field label="延长有效期"><Input type="number" min={0} step={1} value={expireDays} onChange={(e) => setExpireDays(e.target.value)} suffix="天" placeholder="不延长" /></Field>
          <Field label="增加设备数"><Input type="number" min={0} step={1} value={deviceLimit} onChange={(e) => setDeviceLimit(e.target.value)} suffix="台" placeholder="不增加" /></Field>
          <div className="field field-switch field-full"><Switch checked={resetPackage} onChange={setResetPackage} label="兑换时把当前套餐已用流量清零" /></div>
          <div className="field-hint field-full">流量、有效期和设备奖励要求已有套餐。长期有效或设备不限时会保留原权益，其他奖励照常发放。</div>
        </>}
        {type === 2 && <>
          <Field label="指定套餐" required>
            <Select value={planId} disabled={planQuery.loading || !!planQuery.error} onChange={(e) => setPlanId(e.target.value)}>
              <option value="">请选择套餐</option>
              {plans.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              {planId && !plans.some((p) => String(p.id) === planId) && <option value={planId}>#{planId}</option>}
            </Select>
          </Field>
          <Field label="套餐有效期" hint="留空或填 0 时取最短可购买周期的天数，纯一次性套餐长期有效">
            <Input type="number" min={0} step={1} value={planDays} onChange={(e) => setPlanDays(e.target.value)} suffix="天" />
          </Field>
          <div className="field-hint field-full">套餐礼品卡只能由当前没有有效套餐的用户兑换。</div>
        </>}
        {type === 3 && (
          <div className="field-full stack" style={{ gap: 10 }}>
            <div className="row">
              <span className="field-label">随机奖励池</span>
              <span className="toolbar-spacer" />
              <Button size="sm" icon={<Plus size={14} />} onClick={() => setRandoms([...randoms, { weight: '1', balance: '', transfer_enable: '', expire_days: '', device_limit: '' }])}>添加奖励项</Button>
            </div>
            {randoms.length === 0 && <div className="muted small">还没有奖励项。兑换时按权重随机抽取一项。</div>}
            {randoms.map((x, i) => {
              const total = randoms.reduce((s, y) => s + (Number(y.weight) || 0), 0);
              return (
                <div key={i} className="random-item">
                  <div className="row" style={{ gap: 8 }}>
                    <b className="small">奖励项 {i + 1}</b>
                    <span className="muted small">概率约 {total ? Math.round(((Number(x.weight) || 0) / total) * 1000) / 10 : 0}%</span>
                    <span className="toolbar-spacer" />
                    <Button size="sm" variant="danger-ghost" icon={<Trash2 size={14} />} aria-label={`删除奖励项 ${i + 1}`} onClick={() => setRandoms(randoms.filter((_, j) => j !== i))} />
                  </div>
                  <div className="random-grid">
                    <Field label="权重" required><Input type="number" min={1} step={1} value={x.weight} onChange={(e) => setRandom(i, 'weight', e.target.value)} /></Field>
                    <Field label="余额"><Input type="number" min={0} step="0.01" value={x.balance} onChange={(e) => setRandom(i, 'balance', e.target.value)} suffix="元" /></Field>
                    <Field label="流量"><Input type="number" min={0} step="any" value={x.transfer_enable} onChange={(e) => setRandom(i, 'transfer_enable', e.target.value)} suffix="GB" /></Field>
                    <Field label="有效期"><Input type="number" min={0} step={1} value={x.expire_days} onChange={(e) => setRandom(i, 'expire_days', e.target.value)} suffix="天" /></Field>
                    <Field label="设备数"><Input type="number" min={0} step={1} value={x.device_limit} onChange={(e) => setRandom(i, 'device_limit', e.target.value)} suffix="台" /></Field>
                  </div>
                </div>
              );
            })}
          </div>
        )}

        <div className="form-section">使用条件</div>
        <div className="field field-switch"><Switch checked={newUserOnly} onChange={setNewUserOnly} label="仅限新用户" /></div>
        <Field label="新用户注册天数" hint="仅限注册这么多天内的用户，默认 7 天">
          <Input type="number" min={1} step={1} value={newUserDays} onChange={(e) => setNewUserDays(e.target.value)} suffix="天" disabled={!newUserOnly} placeholder="7" />
        </Field>
        <div className="field field-switch"><Switch checked={paidOnly} onChange={setPaidOnly} label="仅限付费过的用户" /></div>
        <div className="field field-switch"><Switch checked={requireInvite} onChange={setRequireInvite} label="需要有邀请人" /></div>
        <Field label="允许的套餐" full group hint="都不勾选表示不限制">{planChecks(allowed, setAllowed)}</Field>
        <Field label="禁止的套餐" full group hint="都不勾选表示不限制">{planChecks(disallowed, setDisallowed)}</Field>

        <div className="form-section">使用限制</div>
        <Field label="每个用户最多兑换" hint="留空不限制"><Input type="number" min={1} step={1} value={maxPerUser} onChange={(e) => setMaxPerUser(e.target.value)} suffix="次" /></Field>
        <Field label="同模板冷却时间" hint="留空不限制"><Input type="number" min={1} step={1} value={cooldown} onChange={(e) => setCooldown(e.target.value)} suffix="小时" /></Field>
        <Field label="邀请人奖励比例" hint="例如 0.2 表示余额和流量的 20%，保存后对后续兑换生效"><Input type="number" min={0} max={1} step="0.01" value={inviteRate} onChange={(e) => setInviteRate(e.target.value)} placeholder="0.2" /></Field>

        <div className="form-section">节日加成（可选）</div>
        <Field label="活动开始"><Input type="datetime-local" value={tsToLocalInput(startTime)} onChange={(e) => setStartTime(localInputToTs(e.target.value))} /></Field>
        <Field label="活动结束"><Input type="datetime-local" value={tsToLocalInput(endTime)} onChange={(e) => setEndTime(localInputToTs(e.target.value))} /></Field>
        <Field label="奖励倍数" hint="活动期间数值奖励乘以这个倍数，例如 1.5"><Input type="number" min={1} step="0.1" value={bonus} onChange={(e) => setBonus(e.target.value)} suffix="倍" /></Field>

        <div className="form-section">显示效果</div>
        <Field label="主题颜色">
          <div className="row" style={{ gap: 8 }}>
            <Input type="color" value={/^#[0-9A-Fa-f]{6}$/.test(themeColor) ? themeColor : '#1890ff'} onChange={(e) => setThemeColor(e.target.value)} aria-label="选择主题颜色" />
            <Input value={themeColor} onChange={(e) => setThemeColor(e.target.value)} className="mono" />
          </div>
        </Field>
        <Field label="图标地址"><Input value={icon} onChange={(e) => setIcon(e.target.value)} placeholder="https://…" /></Field>
        <Field label="背景图片" full><Input value={bg} onChange={(e) => setBg(e.target.value)} placeholder="https://…" /></Field>
      </form>
    </Drawer>
  );
}

// Form actions shared by the two built-in Vue clients. Each operation owns its busy state.
function action(ref, ui, run) {
  const busy = ref(false);
  const submit = async (...args) => {
    if (busy.value) return;
    busy.value = true;
    try {
      return await run(...args);
    } catch (error) {
      ui.toast(error?.message || '操作失败，请重试。', 'error');
    } finally {
      busy.value = false;
    }
  };
  return { busy, submit };
}

function reloadAccount(session, ui) {
  return session.refresh().catch(() => ui.toast('操作已成功，账户信息刷新失败，请重新加载。', 'error'));
}

export function supportActions({ref, api, ui, session, language, categories, category, articles, selected,
  tickets, creating, subject, priority, description, detail, viewing, draft}) {
  let listId = 0, detailId = 0;
  const updateCount = () => { session.stats[1] = tickets.value.filter(item => !Number(item.status)).length; };
  async function loadTickets() {
    const id = ++listId;
    try {
      const list = await api.tickets();
      if (id !== listId) return;
      if (!Array.isArray(list)) throw Error('工单列表加载失败');
      tickets.value = list;
      updateCount();
    } catch (error) {
      if (id === listId) ui.toast(error.message, 'error');
    }
  }
  async function loadKnowledge() {
    try {
      const data = await api.knowledge(language());
      if (!data || typeof data !== 'object') throw Error('文档加载失败');
      categories.value = Object.fromEntries(Object.entries(data).filter(([,items]) => Array.isArray(items)));
      category.value = Object.keys(categories.value)[0] || '';
      selected.value = articles.value[0] || null;
    } catch (error) { ui.toast(error.message, 'error'); }
  }
  const create = action(ref, ui, async () => {
    if (!subject.value.trim() || !description.value.trim()) return ui.toast('请完整填写问题标题和描述', 'error');
    await api.createTicket(subject.value.trim(), priority.value, description.value.trim());
    creating.value = false;
    subject.value = description.value = '';
    priority.value = 0;
    ui.toast('工单已提交');
    await loadTickets();
  });
  async function view(ticket) {
    const id = ++detailId;
    try {
      const result = await api.tickets(ticket.id);
      if (id !== detailId) return;
      const next = Array.isArray(result) ? result.find(item => item.id === ticket.id) : result;
      if (!next || next.id !== ticket.id) throw Error('工单详情加载失败');
      if (detail.value?.id !== ticket.id) draft.value = '';
      detail.value = {...next, message: Array.isArray(next.message) ? next.message : []};
      viewing.value = true;
    } catch (error) {
      if (id === detailId) ui.toast(error.message, 'error');
    }
  }
  const reply = action(ref, ui, async () => {
    const item = detail.value, message = draft.value.trim();
    if (!item || item.status || !message) return;
    await api.replyTicket(item.id, message);
    const timestamp = Math.floor(Date.now() / 1000);
    item.message.push({id: Date.now(), is_me: true, message, created_at: timestamp});
    if (detail.value === item && draft.value.trim() === message) draft.value = '';
    const row = tickets.value.find(entry => entry.id === item.id);
    if (row) Object.assign(row, {reply_status: 0, updated_at: timestamp});
    ui.toast('回复已发送');
  });
  const close = action(ref, ui, async ticket => {
    await api.closeTicket(ticket.id);
    ticket.status = 1;
    if (detail.value?.id === ticket.id) detail.value.status = 1;
    updateCount();
    ui.toast('工单已关闭');
  });
  return {load: () => Promise.all([loadTickets(), loadKnowledge()]), create, view, reply, close};
}

export function rewardLabel(data, money, bytes) {
  const rewards = data?.reward_preview;
  if (!rewards) return '';
  if (typeof rewards === 'string') return rewards;
  const parts = [];
  if (rewards.plan_id) {
    const name = data.code_info?.plan_info?.name;
    parts.push(name ? name + ' 套餐' : '套餐');
    if (rewards.plan_validity_days > 0) parts.push(rewards.plan_validity_days + ' 天');
    else if (rewards.plan_validity_days === 0) parts.push('长期有效');
  }
  if (rewards.balance > 0) parts.push('余额 ' + money(rewards.balance));
  if (rewards.transfer_enable > 0) parts.push('流量 ' + bytes(rewards.transfer_enable));
  if (rewards.expire_days > 0) parts.push('延期 ' + rewards.expire_days + ' 天');
  if (rewards.device_limit > 0) parts.push('增加 ' + rewards.device_limit + ' 台设备');
  if (rewards.reset_package) parts.push('重置已用流量');
  if (rewards.random_rewards?.length) parts.push('从 ' + rewards.random_rewards.length + ' 项中随机获得一项');
  return parts.join(' · ') || '奖励将在兑换后发放';
}

export function profileActions({ref, api, ui, session, expire, traffic, code, preview, history, redeemOpen, resetOpen}) {
  let lastRequest = 0, lastCode = '', historyId = 0;
  const checking = ref(false), redeeming = ref(false);
  async function loadHistory() {
    const id = ++historyId;
    try {
      const result = await api.giftHistory();
      if (id === historyId && Array.isArray(result?.data)) history.value = result.data;
    } catch {
      // Some installations do not have the gift card feature enabled.
    }
  }
  const save = action(ref, ui, async () => {
    const values = {remind_expire: Number(expire.value), remind_traffic: Number(traffic.value)};
    try {
      await api.updateReminders(values.remind_expire, values.remind_traffic);
      if (session.user) Object.assign(session.user, values);
      ui.toast('通知设置已保存');
    } catch (error) {
      expire.value = !!Number(session.user?.remind_expire);
      traffic.value = !!Number(session.user?.remind_traffic);
      throw error;
    }
  });
  function invalidate() {
    lastRequest++;
    lastCode = '';
    preview.value = null;
    checking.value = false;
  }
  async function check() {
    if (checking.value || redeeming.value) return;
    const value = code.value.trim();
    if (value.length < 8) return ui.toast('请输入有效的礼品卡兑换码', 'error');
    const id = ++lastRequest;
    checking.value = true;
    try {
      const data = await api.giftCheck(value);
      if (id !== lastRequest || value !== code.value.trim() || !redeemOpen.value) return;
      if (!data) throw Error('礼品卡预览失败，请重试。');
      lastCode = value;
      preview.value = data;
      if (!data.can_redeem) ui.toast(data.reason || '该礼品卡无法兑换', 'error');
    } catch (error) {
      if (id !== lastRequest) return;
      invalidate();
      ui.toast(error.message, 'error');
    } finally {
      if (id === lastRequest) checking.value = false;
    }
  }
  const redeem = action(ref, ui, async () => {
    const value = code.value.trim();
    if (checking.value) return;
    if (!preview.value || lastCode !== value) await check();
    if (!redeemOpen.value || value !== lastCode || value !== code.value.trim() || !preview.value?.can_redeem) return;
    redeeming.value = true;
    try {
      const result = await api.giftRedeem(value);
      redeemOpen.value = false;
      code.value = '';
      invalidate();
      ui.toast(result?.message || '礼品卡兑换成功');
      await Promise.all([reloadAccount(session, ui), loadHistory()]);
    } finally { redeeming.value = false; }
  });
  const reset = action(ref, ui, async () => {
    const url = await api.resetSecurity();
    resetOpen.value = false;
    if (session.subscription && typeof url === 'string') session.subscription.subscribe_url = url;
    ui.toast('订阅信息已重置，请在客户端重新导入');
    await reloadAccount(session, ui);
  });
  return {loadHistory, save, invalidate, check, checking, redeeming, redeem, reset};
}

export function referralActions({ref, api, ui, session, copy, codes, stats, details, method, account, withdrawOpen}) {
  async function loadCodes() {
    try {
      const data = await api.invite();
      if (!Array.isArray(data?.codes) || !Array.isArray(data?.stat)) throw Error('邀请信息加载失败');
      codes.value = data.codes;
      stats.value = data.stat;
      method.value ||= session.userConfig.withdraw_methods?.[0] || '';
    } catch (error) { ui.toast(error.message, 'error'); }
  }
  async function loadDetails() {
    try {
      const data = await api.commissions();
      if (!Array.isArray(data?.data)) throw Error('佣金明细加载失败');
      details.value = data.data;
    } catch (error) { ui.toast(error.message, 'error'); }
  }
  const load = () => Promise.all([loadCodes(), loadDetails()]);
  const create = action(ref, ui, async () => {
    await api.createInvite();
    ui.toast('邀请码已创建');
    await loadCodes();
  });
  const link = code => location.origin + location.pathname + '#/register?code=' + encodeURIComponent(code);
  async function copyLink(code) {
    try { await copy(link(code)); ui.toast('邀请链接已复制'); }
    catch { ui.toast('复制失败，请手动复制邀请链接。', 'error'); }
  }
  const withdraw = action(ref, ui, async () => {
    if (!method.value || !account.value.trim()) return ui.toast('请完整填写提现方式与账号', 'error');
    await api.withdraw(method.value, account.value.trim());
    withdrawOpen.value = false;
    account.value = '';
    ui.toast('提现申请已提交');
  });
  const transfer = action(ref, ui, async () => {
    if (!(Number(stats.value[4]) > 0)) return ui.toast('当前没有可转入的佣金', 'error');
    await api.transfer(stats.value[4]);
    stats.value[4] = 0;
    ui.toast('佣金已转入账户余额');
    await Promise.all([reloadAccount(session, ui), load()]);
  });
  return {load, create, link, copyLink, withdraw, transfer};
}

// Shared by the two compiled themes. Use the caller's Vue runtime and Pinia store.
const messages = {
  'zh-CN': {
    button: '提前开启流量周期', title: '确定开启下一流量周期？',
    body: '开启后会扣除当前周期剩余的订阅时间，并重置已使用流量，确定继续吗？',
    success: '提前开启流量周期成功', cancel: '取消', confirm: '确定', loading: '处理中…',
    error: '操作失败', refresh: '周期已开启，订阅刷新失败，请刷新页面查看。',
  },
  'zh-TW': {
    button: '提前開啟流量週期', title: '確定開啟下一流量週期？',
    body: '開啟後會扣除目前週期剩餘的訂閱時間，並重置已使用流量，確定繼續嗎？',
    success: '提前開啟流量週期成功', cancel: '取消', confirm: '確認', loading: '處理中…',
    error: '操作失敗', refresh: '週期已開啟，訂閱重新整理失敗，請重新載入頁面。',
  },
  'en-US': {
    button: 'Start next traffic cycle early', title: 'Start the next traffic cycle?',
    body: 'This will deduct the time left in this cycle from your subscription and reset your data usage. Continue?',
    success: 'The next traffic cycle has started', cancel: 'Cancel', confirm: 'Confirm', loading: 'Processing…',
    error: 'Could not start the next cycle', refresh: 'Cycle started. Reload the page to refresh your subscription.',
  },
};

function expiresAt(sub) {
  const value = Number(sub?.expired_at);
  return value > 1e12 ? value : value * 1000;
}

export function canStartEarlyPeriod(sub, now = Date.now()) {
  if (sub?.allow_new_period !== true || !(Number(sub.plan_id) > 0)) return false;
  const limit = Number(sub.transfer_enable);
  const up = Number(sub.u ?? 0), down = Number(sub.d ?? 0);
  const expiry = expiresAt(sub);
  return [limit, up, down, expiry].every(Number.isFinite)
    && limit > 0 && up >= 0 && down >= 0 && up + down >= limit && expiry > now;
}

// Keep a single in-flight request even if the user switches tabs in the SPA.
const pending = new WeakMap();
export function createEarlyPeriod({ h, ref, watch, onBeforeUnmount, useSession, useUi, api, Modal, Icon }) {
  return {
    name: 'EarlyPeriod',
    setup() {
      const session = useSession(), ui = useUi();
      const confirm = ref(false), valid = ref(false);
      if (!pending.has(session)) pending.set(session, ref(false));
      const loading = pending.get(session);
      const copy = () => messages[ui.language] || messages['zh-CN'];
      let timer;
      function update() {
        clearTimeout(timer);
        valid.value = canStartEarlyPeriod(session.subscription);
        if (!valid.value) {
          confirm.value = false;
          return;
        }
        const remaining = expiresAt(session.subscription) - Date.now();
        timer = setTimeout(update, Math.min(2147483647, Math.max(1, remaining)));
      }
      watch(() => {
        const s = session.subscription;
        return [s?.plan_id, s?.expired_at, s?.allow_new_period, s?.transfer_enable, s?.u, s?.d];
      }, update, { immediate: true });
      onBeforeUnmount(() => clearTimeout(timer));
      function close() {
        if (!loading.value) confirm.value = false;
      }
      async function start() {
        const current = session.subscription;
        if (!confirm.value || loading.value || !canStartEarlyPeriod(current)) return;
        loading.value = true;
        const account = session.authData;
        try {
          const result = await api.newPeriod();
          if (result === false) throw new Error(copy().error);
          if (account !== session.authData) return;
          confirm.value = false;
          // A successful POST must not become retryable if the following GET fails.
          if (session.subscription === current) current.allow_new_period = false;
          ui.toast(copy().success);
          try {
            const next = await api.subscription();
            if (!next || typeof next !== 'object' || Array.isArray(next)) throw new Error();
            if (account === session.authData && session.subscription === current) session.subscription = next;
          } catch {
            if (account === session.authData) ui.toast(copy().refresh, 'error');
          }
        } catch (error) {
          if (account === session.authData) ui.toast(error?.message || copy().error, 'error');
        } finally {
          loading.value = false;
        }
      }
      return () => {
        if (!valid.value || typeof api.newPeriod !== 'function') return null;
        const text = copy(), busy = loading.value;
        return [
          h('button', { type: 'button', class: 'button ghost', disabled: busy, 'aria-busy': busy,
            onClick: () => { if (!loading.value && canStartEarlyPeriod(session.subscription)) confirm.value = true; } },
            [h(Icon, { size: 16 }), h('span', null, busy ? text.loading : text.button)]),
          h(Modal, { open: confirm.value, title: text.title, size: 'small', onClose: close }, {
            default: () => h('p', null, text.body),
            footer: () => [
              h('button', { type: 'button', class: 'button secondary', disabled: busy, onClick: close }, text.cancel),
              h('button', { type: 'button', class: 'button primary', disabled: busy, 'aria-busy': busy, onClick: start },
                busy ? text.loading : text.confirm),
            ],
          }),
        ];
      };
    },
  };
}

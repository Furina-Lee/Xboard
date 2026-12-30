import {setCurrency} from './format-C2VUhkBf.js?v=6fde4e5bf099';
import {R as defineStore, D as api} from './index-DaX8qLrE.js?v=6fde4e5bf099';
import {local} from './BrowserStorage.js?v=6fde4e5bf099';

const record = value => value && typeof value === 'object' && !Array.isArray(value);
const refreshes = new WeakMap();

// Let the first route render as soon as the account and plan are known.
// These requests have their own lifetime because initialize() closes its startup signal.
async function loadExtras(session, request) {
  const {signal} = request;
  const current = () => !signal.aborted && refreshes.get(session) === request;
  const original = [...session.stats];
  const timer = setTimeout(() => request.abort(), 3500);
  try {
    // The shared API client handles session expiry. Other failures leave the existing UI intact.
    await Promise.allSettled([
      (async () => {
        const stats = await api.stat(signal);
        if (!current() || !Array.isArray(stats)) return;
        for (const i of [0, 1, 2]) {
          if (session.stats[i] === original[i] && Number.isFinite(Number(stats[i]))) {
            session.stats[i] = Number(stats[i]);
          }
        }
      })(),
      (async () => {
        const notices = await api.notices(1, signal);
        const list = Array.isArray(notices) ? notices : notices?.data;
        if (current() && Array.isArray(list)) session.notices = list.filter(record);
      })()
    ]);
  } finally {
    clearTimeout(timer);
  }
}

const useSession = defineStore('session', {
  state: () => ({
    ready: false, loading: false, authData: local.getItem('auth_data') || '',
    user: null, subscription: null, guestConfig: {}, userConfig: {}, stats: [0,0,0],
    notices: [], avatarUrl: '', avatarFailed: false
  }),
  getters: {
    authenticated: state => !!state.authData,
    siteTitle: () => window.settings?.title || window.settings?.user_theme || 'Achen',
    displayAvatar: state => state.avatarFailed ? '' : state.avatarUrl || state.user?.avatar_url || ''
  },
  actions: {
    saveAuth(data) {
      if (!data?.auth_data || typeof data.auth_data !== 'string') throw new Error('无法读取登录信息，请重试。');
      this.authData = data.auth_data;
      local.setItem('auth_data', data.auth_data);
      if (data.token) local.setItem('token', data.token);
      else local.removeItem('token');
    },
    async initialize() {
      this.loading = true;
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 12000);
      let checkingAccount = false;
      try {
        const config = await api.guestConfig(controller.signal);
        if (!record(config)) throw new Error('无法读取站点配置');
        this.guestConfig = config;
        if (this.authData) {
          checkingAccount = true;
          const login = await api.checkLogin(controller.signal);
          if (login?.is_login === false) this.logout(false);
          else if (login?.is_login === true) await this.refresh(controller.signal);
          else throw new Error('无法确认登录状态');
        }
        this.ready = true;
      } catch (error) {
        // A timeout or temporary service error is not a reason to delete a saved login.
        if (!checkingAccount || ![401, 403].includes(error.status)) throw error;
        this.logout(false);
        this.ready = true;
      } finally {
        clearTimeout(timer);
        controller.abort();
        this.loading = false;
      }
    },
    async refresh(signal) {
      const account = this.authData;
      refreshes.get(this)?.abort();
      const request = new AbortController();
      refreshes.set(this, request);
      const [user, subscription, config] = await Promise.all([
        api.userInfo(signal), api.subscription(signal), api.userConfig(signal)
      ]);
      if (account !== this.authData || refreshes.get(this) !== request || signal?.aborted) return;
      // A user without a plan has an explicit null plan_id. A missing field can
      // also be a partial response and must not overwrite the last good state.
      if (!record(user) || !('email' in user || 'id' in user) ||
          !record(subscription) || !('plan_id' in subscription) || !record(config)) {
        throw new Error('无法读取用户或订阅信息，请重试。');
      }
      this.user = user;
      this.subscription = subscription;
      this.userConfig = config;
      setCurrency(config.currency_symbol);
      void loadExtras(this, request);
      this.avatarFailed = false;
    },
    failAvatar() { this.avatarFailed = true; },
    async authenticate(data) {
      this.saveAuth(data);
      await this.refresh();
    },
    logout(redirect = true) {
      refreshes.get(this)?.abort();
      refreshes.delete(this);
      this.authData = '';
      this.user = null;
      this.subscription = null;
      this.stats = [0, 0, 0];
      this.userConfig = {};
      setCurrency();
      this.notices = [];
      this.avatarUrl = '';
      this.avatarFailed = false;
      local.removeItem('auth_data');
      local.removeItem('token');
      if (redirect) location.hash = '#/login';
    }
  }
});
export {useSession as u};

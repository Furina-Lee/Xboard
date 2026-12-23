import {R as defineStore, D as api} from './index-DaX8qLrE.js';
import {local} from './BrowserStorage.js';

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
      this.authData = data.auth_data;
      local.setItem('auth_data', data.auth_data);
      local.setItem('token', data.token);
    },
    async initialize() {
      this.loading = true;
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 12000);
      try {
        this.guestConfig = await api.guestConfig(controller.signal);
        if (!this.guestConfig || typeof this.guestConfig !== 'object') {
          throw new Error('无法读取站点配置');
        }
        if (this.authData) {
          const login = await api.checkLogin(controller.signal);
          if (login?.is_login === false) this.logout(false);
          else if (login?.is_login === true) await this.refresh(controller.signal);
          else throw new Error('无法确认登录状态');
        }
        this.ready = true;
      } catch (error) {
        // A timeout or temporary service error is not a reason to delete a saved login.
        if (error.status !== 401 && error.status !== 403) throw error;
        this.logout(false);
        this.ready = true;
      } finally {
        clearTimeout(timer);
        controller.abort();
        this.loading = false;
      }
    },
    async refresh(signal) {
      const [user, subscription, stats, config, notices] = await Promise.all([
        api.userInfo(signal), api.subscription(signal), api.stat(signal),
        api.userConfig(signal), api.notices(1, signal)
      ]);
      this.user = user;
      this.subscription = subscription;
      this.stats = stats;
      this.userConfig = config;
      this.notices = notices.data || [];
      this.avatarFailed = false;
    },
    failAvatar() { this.avatarFailed = true; },
    async authenticate(data) {
      this.saveAuth(data);
      await this.refresh();
    },
    logout(redirect = true) {
      this.authData = '';
      this.user = null;
      this.subscription = null;
      this.avatarUrl = '';
      this.avatarFailed = false;
      local.removeItem('auth_data');
      local.removeItem('token');
      if (redirect) location.hash = '#/login';
    }
  }
});
export {useSession as u};

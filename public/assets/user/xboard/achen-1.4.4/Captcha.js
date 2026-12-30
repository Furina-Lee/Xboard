// The two built-in clients share the form. Only load the provider selected in guest config.
const scripts = new Map();
const providers = {
  turnstile: { key: 'turnstile_site_key', field: 'turnstile_token', global: 'turnstile' },
  recaptcha: { key: 'recaptcha_site_key', field: 'recaptcha_data', global: 'grecaptcha' },
  'recaptcha-v3': { key: 'recaptcha_v3_site_key', field: 'recaptcha_v3_token', global: 'grecaptcha' },
};

function timed(promise) {
  let timeout;
  const deadline = new Promise((_, reject) => {
    timeout = setTimeout(() => reject(new Error('人机验证超时，请重试。')), 15000);
  });
  return Promise.race([promise, deadline]).finally(() => clearTimeout(timeout));
}

async function load(type, key) {
  const name = providers[type].global;
  const url = type === 'turnstile'
    ? 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'
    : 'https://www.google.com/recaptcha/api.js?render=' + (type === 'recaptcha-v3' ? encodeURIComponent(key) : 'explicit');
  if (!scripts.has(url)) {
    let script;
    const loading = new Promise((resolve, reject) => {
      const ready = () => {
        const service = window[name];
        if (!service?.ready) return reject(new Error('人机验证加载失败，请重试。'));
        service.ready(() => resolve(service));
      };
      if (window[name]?.ready) return ready();
      script = document.createElement('script');
      script.src = url;
      script.async = true;
      script.onload = ready;
      script.onerror = () => reject(new Error('人机验证加载失败，请重试。'));
      document.head.appendChild(script);
    });
    scripts.set(url, timed(loading).catch(error => {
      scripts.delete(url);
      script?.remove();
      throw error;
    }));
  }
  return scripts.get(url);
}

export function createCaptcha({ config, mode, h, ref, watch, onBeforeUnmount }) {
  const active = Number(config.is_captcha ?? config.is_recaptcha) === 1;
  const type = config.captcha_type || 'recaptcha';
  const provider = providers[type];
  const key = provider && config[provider.key];
  const invisible = type === 'recaptcha-v3';
  const container = ref(null), error = ref('');
  let instance, widget, token, pending, generation = 0;
  function dispose() {
    generation++;
    if (widget != null) {
      try {
        if (type === 'turnstile') instance.remove(widget);
        else instance.reset(widget);
      } catch { /* The provider may already have removed its iframe. */ }
    }
    instance = widget = token = pending = undefined;
    error.value = '';
  }
  async function render() {
    dispose();
    const root = container.value, id = generation;
    if (!root) return;
    if (!key) {
      error.value = '站点未配置人机验证，请联系管理员。';
      return;
    }
    try {
      const service = await load(type, key);
      if (generation !== id || root !== container.value) return;
      instance = service;
      if (invisible) return;
      root.replaceChildren();
      widget = instance.render(root, {
        sitekey: key,
        size: root.clientWidth < 310 ? 'compact' : 'normal',
        callback(value) {
          if (id === generation) { token = value; error.value = ''; }
        },
        'expired-callback'() {
          if (id === generation) { token = ''; error.value = '人机验证已过期，请重试。'; }
        },
        'error-callback'() {
          if (id === generation) { token = ''; error.value = '人机验证失败，请重试。'; }
        },
      });
    } catch (e) {
      if (id === generation) error.value = e.message || '人机验证失败，请重试。';
    }
  }
  const retry = () => { pending = render(); };
  watch(container, retry, { flush: 'post' });
  onBeforeUnmount(dispose);

  async function verify(action) {
    if (!active) return {};
    const id = generation;
    await pending;
    if (!instance || id !== generation || error.value) throw Error(error.value || '请稍候再进行人机验证。');
    const response = invisible ? await timed(instance.execute(key, {action})) : token;
    if (!response || id !== generation) throw Error('请先完成人机验证。');
    token = '';
    return { [provider.field]: response };
  }
  function reset() {
    if (widget == null || invisible) return;
    try { instance.reset(widget); } catch { retry(); }
  }
  const View = {
    name: 'AccountVerification',
    setup: () => () => !active || mode.value === 'login' ? null : h('div', { class: 'auth-verification' }, [
      h('div', { ref: container }),
      error.value ? h('div', { role: 'alert' }, [
        h('span', null, error.value),
        h('button', { type: 'button', class: 'button secondary', onClick: retry }, '重新加载'),
      ]) : null,
    ]),
  };
  return { View, verify, reset };
}

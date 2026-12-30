import type { PluginAdminAssets } from './types';

type Asset = HTMLScriptElement | HTMLLinkElement;

const loading = new Map<string, Promise<void>>();

// A failed tag must not prevent a retry. Reuse in-flight downloads across
// list refreshes and never execute an already loaded plugin script again.
function attach(key: string, create: () => Asset | null): Promise<void> {
  const pending = loading.get(key);
  if (pending) return pending;
  const load = () => new Promise<void>((resolve, reject) => {
    const element = create();
    if (!element) return resolve();
    element.onload = () => resolve();
    element.onerror = () => {
      element.remove();
      reject(new Error('插件管理资源加载失败'));
    };
    document.head.append(element);
  });
  const promise = load().catch(load).finally(() => loading.delete(key));
  loading.set(key, promise);
  return promise;
}

export async function loadPluginAssets(code: string, assets: PluginAdminAssets) {
  const styleUrl = assets.style;
  const style = styleUrl && attach('style:' + code, () => {
    if ([...document.querySelectorAll<HTMLLinkElement>('link[data-xboard-plugin-style]')]
      .some((link) => link.dataset.xboardPluginStyle === code)) return null;
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = styleUrl;
    link.dataset.xboardPluginStyle = code;
    return link;
  });
  const script = attach('script:' + code, () => {
    const id = assets.script_id || `xboard-plugin-${code}-admin-script`;
    if (document.getElementById(id)) return null;
    const tag = document.createElement('script');
    tag.id = id;
    tag.src = assets.script;
    tag.defer = true;
    tag.dataset.xboardPlugin = code;
    if (assets.api_base) tag.dataset.apiBase = assets.api_base;
    if (styleUrl) tag.dataset.styleUrl = styleUrl;
    return tag;
  });
  await Promise.all([style, script]);
}

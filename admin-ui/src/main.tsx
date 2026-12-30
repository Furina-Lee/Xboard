import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import { legacyUrl } from './nav';
import './styles.css';

const root = createRoot(document.getElementById('root')!);

function hasStyles() {
  return getComputedStyle(document.documentElement).getPropertyValue('--xboard-admin-style-ready').trim() === '1';
}

// Use a real stylesheet link without swapping its media. WebKit can issue
// another request on a media change even after the first load has fired.
function fetchStyle(link: HTMLLinkElement, retry: boolean) {
  return new Promise<boolean>((resolve) => {
    const finish = (ok: boolean) => {
      link.onload = link.onerror = null;
      resolve(ok);
    };
    link.onload = () => finish(true);
    link.onerror = () => finish(false);
    const url = new URL(link.dataset.href || link.href, document.baseURI);
    if (retry) url.searchParams.set('retry', String(Date.now()));
    link.href = url.toString();
  });
}

async function loadStyles() {
  if (import.meta.env.DEV || hasStyles()) return true;
  const links = Array.from(document.querySelectorAll<HTMLLinkElement>(
    'link[rel="stylesheet"][data-href^="/assets/admin-next/"], link[rel="stylesheet"][href^="/assets/admin-next/"]',
  ));
  if (!links.length) return false;
  for (const retry of [false, true]) {
    const loaded = await Promise.all(links.map(link => fetchStyle(link, retry)));
    // A CDN can return success with an empty stylesheet.
    if (loaded.every(Boolean) && hasStyles()) return true;
  }
  return false;
}

function render(ready: boolean) {
  root.render(ready ? (
    <StrictMode>
      <App />
    </StrictMode>
  ) : (
    <main role="alert" style={{ maxWidth: 480, padding: 24, margin: '10vh auto', fontFamily: 'system-ui, sans-serif', lineHeight: 1.6 }}>
      <h2>后台样式加载失败</h2>
      <p>请检查网络并刷新页面，也可以先使用旧版后台。</p>
      <button style={{ padding: '8px 16px', marginRight: 16, font: 'inherit' }} onClick={() => window.location.reload()}>刷新页面</button>
      <a href={legacyUrl('/')}>返回旧版后台</a>
    </main>
  ));
}

// A slow response can still arrive after the recovery links have appeared.
// Never restart an in-flight download just because it has taken a long time.
const fallback = window.setTimeout(() => render(false), 10_000);
void loadStyles().catch(() => false).then(ready => {
  window.clearTimeout(fallback);
  render(ready);
});

@php($assetPath = '/assets/user/xboard/achen-1.4.4')
@php($classic = $userTheme === 'Achen')
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="theme-color" content="#f5f5f7" />
  <meta name="description" content="{{ $description }}" />
  <title>{{ $title }}</title>
  @if(!empty($logo))
  <link rel="icon" href="{{ $logo }}" />
  <link rel="apple-touch-icon" href="{{ $logo }}" />
  @else
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='16' fill='%230071e3'/%3E%3Ctext x='32' y='44' font-size='34' font-family='-apple-system,Helvetica,Arial,sans-serif' font-weight='700' fill='white' text-anchor='middle'%3E{{ $classic ? 'A' : 'M' }}%3C/text%3E%3C/svg%3E" />
  @endif
  <style id="theme-startup-style">
    #theme-startup { position:fixed; inset:0; z-index:1000; display:grid; place-content:center; justify-items:center; padding:24px; background:var(--canvas,#f5f5f7); color:var(--text,#1d1d1f); text-align:center; font:16px/1.55 -apple-system,BlinkMacSystemFont,"PingFang SC",sans-serif }
    #theme-startup strong { font-size:22px; overflow-wrap:anywhere }
    #theme-startup p { margin:8px 0 20px; max-width:22em }
    #theme-startup button { min-height:44px; padding:0 24px; border:0; border-radius:22px; background:#0066cc; color:white; font:inherit; cursor:pointer }
    #theme-startup [hidden] { display:none }
    #theme-startup ~ #app { visibility:hidden }
  </style>
  <link id="theme-style" rel="stylesheet" fetchpriority="high" data-href="{{ $assetPath }}/app.css?v=3958f3d7f4c6-{{ $version }}" />
</head>
<body>
<div id="theme-startup" role="status" aria-live="polite" data-no-translate>
  <strong>{{ $title ?: $userTheme }}</strong>
  <p>正在加载用户中心…</p>
  <button type="button" hidden>重新加载</button>
  <noscript>请在浏览器中启用 JavaScript 后重新加载。</noscript>
</div>
<div id="app"></div>
<script>
  window.routerBase = "/";
  window.settings = {
    user_theme: @json($userTheme),
    title: @json($title ?? ''),
    description: @json($description ?? ''),
    assets_path: @json($assetPath),
    theme: { color: @json($theme_config['theme_color'] ?? 'default') },
    version: @json($version ?? ''),
    background_url: @json($theme_config['background_url'] ?? ''),
    logo: @json($logo ?? ''),
    downloads: {
      android: @json($theme_config['android_url'] ?? ''),
      windows: @json($theme_config['windows_url'] ?? ''),
      macos: @json($theme_config['macos_url'] ?? ''),
      ios: @json($theme_config['ios_url'] ?? '')
    },
    i18n: ['zh-CN', 'en-US', 'zh-TW']
  };
</script>
<script id="theme-startup-script">
  // This must work even if Safari cannot parse or fetch the module graph.
  (function () {
    var panel = document.getElementById('theme-startup');
    var retry = panel.querySelector('button');
    var timer = setTimeout(failed, 15000);
    function failed() {
      clearTimeout(timer);
      panel.querySelector('p').textContent = '用户中心加载失败，请检查网络后重试。';
      retry.hidden = false;
    }
    retry.onclick = function () {
      // WebKit can remember a failed module response across a reload.
      try {
        history.replaceState(Object.assign({}, history.state, { themeRetry: Date.now() }), '');
      } catch (error) { /* Reload also works without access to history state. */ }
      location.reload();
    };
    function hasStyles() {
      return getComputedStyle(document.documentElement).getPropertyValue('--xboard-client-style-ready').trim() === '1';
    }
    var mounted = false;
    var styled = false;
    function complete() {
      if (!mounted || !styled) return;
      clearTimeout(timer);
      window.removeEventListener('theme:failed', failed);
      panel.remove();
    }
    window.addEventListener('theme:failed', failed);
    window.addEventListener('theme:ready', function () {
      mounted = true;
      complete();
    }, { once: true });
    // Start the CSS request only after the fallback can render. Changing the
    // media of a loaded stylesheet can trigger another download in WebKit.
    document.addEventListener('DOMContentLoaded', function () {
      var style = document.getElementById('theme-style');
      if (!style || !style.dataset.href) return failed();
      var retried = false;
      function checkStyle() {
        styled = hasStyles();
        if (styled || retried) {
          style.removeEventListener('load', checkStyle);
          style.removeEventListener('error', checkStyle);
          return styled ? complete() : failed();
        }
        retried = true;
        style.href += '&retry=' + Date.now();
      }
      style.addEventListener('load', checkStyle);
      style.addEventListener('error', checkStyle);
      style.href = style.dataset.href;
    }, { once: true });
  })();
</script>
<script type="module" src="{{ $assetPath }}/app.js?v=3958f3d7f4c6-{{ $userTheme }}-{{ $version }}" onerror="window.dispatchEvent(new Event('theme:failed'))"></script>
{!! $theme_config['custom_html'] ?? '' !!}
</body>
</html>

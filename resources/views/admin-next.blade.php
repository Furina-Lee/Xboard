<!DOCTYPE html>
<html lang="zh-CN">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title>{{ $title }} · 管理后台</title>
  @php
    $settings = [
      'base_url' => '/',
      'title' => $title,
      'version' => $version,
      'logo' => $logo,
      'secure_path' => $secure_path,
    ];
  @endphp
  <script>
    window.settings = {!! json_encode($settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!};
  </script>
  {{-- 新版后台：源码在 admin-ui/，构建产物在 public/assets/admin-next/（由 Vite manifest 注入） --}}
  @php
    $manifestPath = public_path('assets/admin-next/manifest.json');
    $manifest = file_exists($manifestPath) ? json_decode(file_get_contents($manifestPath), true) : null;
    $entry = is_array($manifest) ? ($manifest['src/main.tsx'] ?? null) : null;
    $assetVersion = !empty($entry['file']) && file_exists(public_path('assets/admin-next/' . $entry['file']))
      ? (string) filemtime(public_path('assets/admin-next/' . $entry['file']))
      : null;
  @endphp
  @if(!empty($entry['file']))
    @foreach(($entry['css'] ?? []) as $css)
      <link rel="stylesheet" href="/assets/admin-next/{{ $css }}{{ $assetVersion ? '?v=' . $assetVersion : '' }}" />
    @endforeach
    <script type="module" src="/assets/admin-next/{{ $entry['file'] }}{{ $assetVersion ? '?v=' . $assetVersion : '' }}"></script>
  @endif
</head>

<body>
  <div id="root">
    <p style="font-family: sans-serif; padding: 24px">
      {{ empty($entry['file']) ? '新版后台资源暂不可用。' : '正在加载新版后台。如果页面长时间没有响应，请刷新或' }}
      <a href="/{{ $secure_path }}?legacy=1#/">返回旧版后台</a>
    </p>
  </div>
</body>

</html>

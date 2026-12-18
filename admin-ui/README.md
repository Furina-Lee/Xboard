# Xboard 新版管理后台

源自 [sp1128 的 Xboard PR #1107](https://github.com/cedar2025/Xboard/pull/1107) 的 `admin-ui`，基于提交 `fec6fb3243d20de59dbbf0088b3fc05265998d90` 适配本仓库 API 和原有管理入口。许可见 [LICENSE](../LICENSE)。

## 本地开发

使用 Node.js 24，在本目录运行以下命令。

```sh
npm ci
npm run dev
```

开发服务器使用 `index.html` 的本地占位设置，默认后台路径为 `admin`，接口代理地址为 `http://127.0.0.1:8000`，可通过环境变量 `XBOARD_BACKEND` 指定本地测试服务。

## 验证与提交

```sh
npm run lint
npm run build
npx playwright install chromium
npm run test:e2e
```

构建会重新生成 `../public/assets/admin-next/`。提交时同时包含源码、manifest 和全部带哈希的 JS、CSS 文件。生产入口由 `resources/views/admin-next.blade.php` 注入站点设置，默认从原后台地址加载，保留 `/next` 兼容入口。显式指定 `?legacy=1` 或关闭实验性功能可使用旧版。构建目录不包含独立 HTML。

Playwright 使用本地回环端口 4173 和测试接口，覆盖桌面与手机交互。已有 Chromium 浏览器时，可通过 `CHROMIUM_PATH` 指定浏览器可执行文件。项目根目录的 PHP 测试检查入口、开关、资源完整性和后端逻辑。

用户端主题、旧版后台主题和新版个人风格各自独立。MX 与 V1 / V2 支付配置使用现有管理接口，切勿在测试中填写生产密钥或连接正式收款账户。

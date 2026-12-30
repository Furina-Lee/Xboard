# Xboard MX / Mundo Edition

基于 Xboard 的代理协议管理面板，支持 MX 节点、Mundo Connect 1（`mc1`）、Mundo RDP（`mundordp`）和通用订阅中的 `mx://` URI。订阅客户端需要支持对应协议和传输方式。

## 用户端默认主题

在 **主题配置 → 用户端主题** 中可切换两套内置主题。**Mira** 是默认增强版，沿用 `Xboard` 的内部标识及原有站点配置，支持下单预览、优惠券推荐和手续费试算。**Achen**（`AchenBuiltin`）保留 Achen 1.4.4 经典购买和支付流程。两者共用基础组件，颜色、背景、下载链接和自定义 HTML 分开保存。升级不会重置手动选择的 Achen 或其他主题。独立静态前端需要单独维护。

Achen 继续使用经典下单页，两套主题共用付款逻辑。余额或优惠券已全额抵扣时，用户确认开通即可，无须选择外部渠道。升级时保留 v700 的旧分包，供尚未刷新的标签页加载。若使用 CDN，部署后请刷新首页和用户端静态资源缓存。

两套内置主题均从当前访问地址加载脚本和样式。站点网址留空时，访客接口和客户端配置使用当前请求的地址。订阅地址仍优先使用单独配置的订阅域名。开启强制 HTTPS 后，面板生成的站点链接使用 HTTPS。

第三方主题缺少模板或服务端渲染失败时，本次访问临时使用 Mira 并记录错误，原有主题选择保持不变。浏览器加载内置资源失败时可重试。修改内置资源后运行 `node scripts/version-builtin-theme.mjs` 同步各分包和入口的版本，再用 `node scripts/version-builtin-theme.mjs --check` 检查。

定时发送的到期和流量提醒邮件没有浏览器访问地址。邮件优先使用站点网址，留空时使用部署配置中的 `APP_URL`。若后者也为空或是默认本机地址，默认模板会省略跳转链接。

在「我的套餐」中，只有订阅接口明确返回 `allow_new_period: true`、存在未过期套餐且流量已经用完时，才会在续费旁显示「提前开启流量周期」。功能由 EarlyNewPeriod 插件提供。未安装、未启用或插件不允许提前开启时，页面隐藏该按钮。

## 管理后台主题

管理员登录后，在侧栏 **主题配置** 下方打开 **后台主题**，可查看 **简约主题**、**原始主题**、**Liquid Glass** 和已上传的主题。在主题卡片上点击 **应用到所有管理员** 即可切换。选项保存在服务器中，其他管理员重新打开或刷新后台后会看到同一主题。首次设置前使用 `XBOARD_ADMIN_THEME` 指定的部署默认值，未指定时为简约主题。

### 创建并上传自己的主题

1. 保存以下内容为 `my-theme.json`，修改 ID 和配色。浅色与深色各至少填一项，未填写的颜色继承简约主题。颜色格式为整数 HSL 通道（色相 0–360，饱和度和亮度 0%–100%）。

   ```json
   {
     "id": "my-theme",
     "light": { "primary": "163 69% 26%", "primary-foreground": "0 0% 100%" },
     "dark": { "primary": "153 56% 69%", "primary-foreground": "163 44% 11%" }
   }
   ```

2. 在 **后台主题** 点击 **上传主题**，选择 JSON 色板。服务端检查文件大小（最多 4 KB）、JSON 结构、主题 ID、重复名称、允许的颜色变量与数值范围。校验通过后才会把色板写入数据库。上传支持 JSON 色板，样式表、脚本、归档和外部资源地址均不接受。
3. 在下拉列表中选择新主题，再点 **应用到所有管理员**。上传本身不会切换主题。

开发者可在 [后台前端产物仓库](https://github.com/Furina-Lee/xboard-admin-dist/tree/master) 复制 `themes/minimal/theme.css`，修改主题 ID 和选择器并用 `preview.html` 预览。需要自定义 CSS 布局时，将主题作为受信任的构建产物提交，更新主仓库的 `public/assets/admin` 子模块指针并部署新镜像。部署后，在后台选中新主题并点击 **应用到所有管理员**。完整的目录约定和预览步骤见[后台主题开发指南](https://github.com/Furina-Lee/xboard-admin-dist/blob/master/README.md#新建主题)。

## 换购折抵与 MX 兼容

**换购规则默认生效。** 保留站点原来的换购和折抵开关，未设置时均默认开启。未到期的同类套餐按套餐流量额度判断降级。周期套餐之间、一次性流量包之间均不能换成流量更小的套餐。到期后可重新选购，跨类换购、同套餐续费和流量重置沿用相应的购买条件。

换购先扣优惠券和会员优惠，再从旧套餐剩余价值中折抵，最多抵扣优惠后价格的 50%，不足一分的部分舍去。多余价值不退余额。余额在折抵之后扣除，通道手续费按支付方式另计。升级前已经生成的订单继续按原订单金额和折抵记录处理。

周期套餐仅计算当前连续订阅的购买和续费记录。以付款时间起算，旧记录缺少付款时间时用创建时间。可折抵的剩余时间受实际到期时间和已购买时长共同限制。一次性流量包仅按当前包的剩余流量计算，重置包不参与折抵。

MX 订阅、节点同步兼容数值和字符串两种权限组 ID。无需修改 MX 节点配置或更换内核。每次构建会自动检查 MX 配置、用户同步、流量去重、支付、订单和 13 种订阅输出。订阅检查仅在测试中运行，不向用户或节点发起请求。

复制节点时，副本保留服务器绑定并默认隐藏、停用。请核对服务端口后再启用。删除仍有关联的父节点时，先解除子节点的关联，或同时选中父子节点删除。分时倍率支持跨午夜，起止分钟都适用，时段重叠时使用列表中第一条匹配的规则。

在线换绑节点时，原机器的其他节点保持连接。新机器收到节点列表后会同步新分配节点的配置和用户。停用或移除节点时会清除它的 WebSocket 心跳和在线设备记录。升级后请确保队列进程和 WebSocket 服务已随面板重启。

用户用量和用户日报对每次上报的上、下行分别应用倍率，四舍五入到整字节。节点日报和节点累计流量保留原始字节数。新入队的日报任务按面板收到上报时的站点日期汇总，跨日处理不改变归属日期。升级前已入队且未记录日期的任务仍使用执行日。

## 管理后台与运营功能

管理员创建用户时明确选择「无」套餐会跳过试用。用户自行注册时仍按站点试用设置处理。套餐最大用户数留空表示不限，设为 0 表示售罄。批量封禁与解封都跳过管理员和员工。

保存系统配置时，同次提交的站点设置、主题选择和订阅模板在数据库中一起生效。站点名称和描述按文本显示，包括纯数字以及带方括号的名称。主题文件已移除时需要重新选择可用主题。

套餐周期价格留空代表停售，填 0 代表免费，价格最多保留两位小数。后台手动分配订单以管理员确认的最终金额为准。试用时长允许填写小数，0.5 小时代表 30 分钟。

用户的邀请佣金比例留空时沿用站点设置，明确设为 0 时不计佣金。启用三级分销时，保存的三级比例之和不得超过 100%。按每笔订单的累计比例四舍五入到分，再取各级差额。某一笔入账失败会回滚这一笔并报告错误，其他订单继续处理。升级不会重算已发佣金，请核对旧配置中的比例。

套餐礼品卡有效期留空或填 0 时，采用该套餐已配置的最短付费周期天数。只有一次性买断选项时长期有效。旧模板仅在限制项中存有邀请奖励比例的，升级后不会自动发奖。请先确认比例，再在新版后台保存模板。

删除套餐前需先移除对应的注册试用设置，并处理仍能兑换该套餐的礼品卡，包括可多次使用的分享码和盲盒。发码时会再次核对奖励套餐。每批最多生成 10000 个兑换码，任一批内写入失败会撤销整批。暂停和恢复分享码都会保留已有使用次数。

节点趋势、VPS 资产、告警中心、用户时间线与批量管理、经营分析、异常使用分析和下单预览已作为常规功能提供。新旧后台均无需启用总开关，升级会忽略原来的开关值。已保存的资产、趋势记录和独立的用户到期提醒设置继续保留。部分功能移植自 [sp1128 提交的 Xboard PR #1107](https://github.com/cedar2025/Xboard/pull/1107)。

**原后台地址默认打开新版管理后台**。两版共用同一浏览器的登录状态。新版侧栏底部可「切换到旧版后台」，手机上请先展开菜单。也可以在原后台地址的 `#` 前加 `?legacy=1`，即使新版资源加载失败也能回到旧版。旧版右上角的「新版后台」可切回。原 `/next` 链接继续可用。

新版支持 MX 节点与服务器安装命令、易支付 V1 / V2、用户端主题管理和旧版后台主题管理。新版的三种界面风格单独保存在当前浏览器。批量修改可对选中用户、全部筛选结果或全站普通用户操作。在新版 **用户与财务 → 用户时间线与批量管理** 中可查看时间线、批量处理和设置 Telegram 到期提醒。经营分析的到期日历可直接打开当天即将到期的用户列表。邮件和公告沿用现有的即时发送与发布流程。

从已完成迁移的 v701 更新无需新增数据库迁移。新版构建产物已随仓库提供，服务器无需安装 Node.js。前端开发与验证步骤见 [admin-ui/README.md](admin-ui/README.md)。

新版侧栏的 **订阅与节点** 和 **概览** 下可查看以下页面。

- **节点趋势** 展示 24 小时在线人数峰值、近 7 天估算掉线时长、14 天流量和配额。在线人数每 5 分钟采样一次，保留 30 天。没有采样的时段不计入掉线时长。子节点共用主节点的心跳。超过 10 分钟没有心跳会按离线统计，离线与恢复均不再推送通知。
- **VPS 资产** 支持关联服务器、管理供应商、到期日、续费状态和流量额度，可按手动设置的汇率把美元、日元和人民币账单折算为月成本。资产和已用流量需自行录入或批量导入。请勿填写密码、私钥或带登录凭据的链接。
- **告警中心** 汇总节点流量、队列、定时任务、邮件、工单、佣金、VPS 到期和流量预警，仪表盘同步显示摘要。告警与趋势数据最多缓存 1 分钟。

新版在 **用户与财务** 和 **概览** 下提供以下功能，旧版保留原有入口。

- **用户时间线与批量管理** 可按用户 ID、邮箱、套餐、账号状态查找用户，从时间线跳转到订单和工单。可批量延长到期时间、增加流量额度、修改套餐和权限组或解封。改套餐只改套餐和关联权限组，时间、流量和限速保持原值。批量操作排除管理员和员工，先预览人数，再在 5 分钟内确认一次。范围变化须重新预览。操作每 200 人提交一次，中途中断时请先核对已完成的用户。
- **到期提醒** 在上述页面单独启用，默认关闭。先配置 Telegram 机器人，预览待提醒人数，再保存设置。每小时检查已绑定 Telegram、允许到期提醒且未被封禁的用户。同一到期时间提前 N 天和最后 24 小时各提醒一次，N 为 0 或 1 时只提醒最后一次。保留原邮件通知流程。
- **经营分析** 包含收入构成、注册转化、月度数据、未来 30 天续费日历、留存和到期未续名单。日历可跳转到对应日期的用户列表。
- **异常使用分析** 汇总并发 IP、流量突增、邀请异常和同 IP 集中注册，供人工复核，不自动封禁。新注册用户会记录注册 IP，历史账号不回填。并发峰值仅额外存储每个账号的在线 IP 数、网段数量和时间，Redis 最多保留约 8 天。

**内置 Mira 主题** 的购买页会按套餐、周期和优惠券试算，分别列出原价、优惠券、会员优惠、旧套餐折抵、余额抵扣与订单应付。优惠券不适用时，可直接切换到推荐的套餐和周期。选择支付方式后，页面会显示预计手续费和实付金额，并将选择带到支付页。零元订单免手续费。预览不创建订单、不扣余额、不消耗优惠券。提交时后端重新计算，若应付金额变化会要求重新确认。

自定义用户主题可从登录后的 `GET /api/v1/user/comm/config` 读取 `order_preview_enabled`，本版本固定返回 `true`。预览时调用 `POST /api/v1/user/order/preview`，参数与下单的 `plan_id`、`period`、`coupon_code` 一致。各金额单位为分。正式下单时将预览的 `payable_amount` 原样传入 `expected_amount`，其中不含支付通道手续费。手续费按支付时选择的通道结算。

Mira 同时将 `balance_amount` 传入 `expected_balance`，即使应付均为零也核对余额扣款。Achen 经典购买页用 `expected_subtotal` 核对原价减优惠券后的小计。金额变化时两者均收到 HTTP 409，刷新后需用户再次确认。只传 `expected_amount` 的旧主题仍收到 HTTP 400。新增参数均可选。提交超时后先检查订单列表，避免重复下单。

### 订单检查与配置脱敏

- 订单检查只派发开通中的订单和等待支付已满 2 小时的订单。支付回调和主动查单保持原有流程。
- 站点、支付和插件配置中的常见密钥以及操作日志中的敏感字段会被遮盖。编辑配置时保留星号或留空即可沿用原密钥。变更易支付商户或网关时请重新填写密钥。V2 商户私钥始终加密保存。查看历史日志不会自动改写数据库。

### 升级与检查

在更新前备份数据库和部署配置。若从未完成相关迁移的旧版更新，在应用目录执行 `php artisan migrate --force` 创建节点采样、监控状态、VPS 资产和 Telegram 到期提醒记录四张表，并为用户表添加可空的注册 IP 列及其索引。大型用户表请预留加索引的时间。已自动执行迁移的环境可用 `php artisan migrate:status` 核对结果。Docker 构建会自动生成旧后台资源。直接从 Git 部署时，先初始化 `public/assets/admin` 子模块，再执行 `php scripts/patch-admin-mc1.php`。更新后重启应用、队列和调度常驻服务并确认原有调度器每分钟执行 `schedule:run`。MX 节点端无需升级。

可以在应用目录运行下列预览命令。它们不会发送通知、写入资产或改写历史日志。

```sh
php artisan telegram:remind-expire --dry-run
php artisan vps:import /path/to/assets.json --dry-run
php artisan audit-log:redact --dry-run
```

更新后核对管理员登录、节点趋势、原订单、换购金额、MX 心跳和订阅。回退时保留新增表和列，恢复更新前的应用和队列镜像以及原配置。不要直接撤销数据库迁移或覆盖更新后产生的订单。

资产导入接受 JSON 数组，按 `name` 和 `provider` 匹配，新增记录还需提供 `region`。更新已有记录时只修改提交的字段。确认预览后去掉 `--dry-run` 即可导入。历史日志脱敏命令去掉 `--dry-run` 后会永久改写可识别的 `request_data` 字段，请先确认备份。

## 彩虹易支付 V1 和 V2

内置 EPay 已合并 Furina Cloud 的 EPays 扫码功能。新建支付渠道请选择 **EPay**，已有 `EPay` 和 `EPays` 渠道保留原支付方式标识、商户配置和通知地址。无需再上传旧版插件。请保持内置 EPay 启用。

在后台支付渠道中填写可信的 HTTPS 网关根地址（可含子目录）和商户 ID，按渠道选择认证版本。旧配置没有版本字段时沿用 V1。建议为 V2 另建渠道，等旧订单处理完再停用旧渠道，避免切换后在途通知验签失败。

| 认证版本 | 商户后台所需资料 | 收银台 | 扫码下单 | 主动查单 |
| --- | --- | --- | --- | --- |
| V1（MD5） | 通信密钥 | `submit.php` | `mapi.php` | `api.php?act=order` |
| V2（RSA-SHA256） | 商户私钥和平台公钥 | `api/pay/submit` | `api/pay/create` | `api/pay/query` |

V2 在易支付商户后台的「个人资料 → API 信息」获取密钥，支持 PEM 和纯 Base64。请保管好商户私钥，平台公钥用于验证通知、下单和查单响应。面板用 `APP_KEY` 加密保存私钥，编辑同一网关、同一商户的渠道时留空可保留它。请备份 `APP_KEY`，各面板和队列容器使用同一值。V2 需要 PHP OpenSSL 扩展和准确的服务器时间，通知及接口响应允许 5 分钟时差。验签失败不会降级到 V1。

| 支付接口（interface） | 支付类型（type） | 付款方式 |
| --- | --- | --- |
| 留空或 `submit` | 可选 | 跳转到收银台 |
| `mapi` | 必填，如 `alipay`、`wxpay` 或 `qqpay` | 面板展示二维码，网关仅返回支付链接时打开链接 |

使用 `mapi` 时请按支付类型分别配置渠道，确保面板能从可信代理获取客户 IP。V2 使用网页模式，支持二维码、HTTPS 跳转及受支持的客户端链接。收到有效的成功通知后，面板会按渠道所选版本向同一网关独立查询商户订单。仅当查询成功、支付状态为已付、商户和双方订单号一致，且通知金额、查单金额都等于应付金额加支付手续费时才会开通。余额抵扣已计入应付金额。

- 升级前确认网关已开放对应版本的单笔查单接口。查单不跟随重定向。V1 查询参数含密钥，网关及代理的访问日志应排除查询字符串。
- 使用默认 Redis 队列时，确保 Horizon 的 `order_handle` 队列正常运行。查单超时、未确认支付或返回格式错误时，订单保持待支付，按 15 秒、60 秒、180 秒间隔重查，期间仍可接收网关重发的通知。已取消、已处理或切换支付方式的订单不会通过旧任务开通。
- 订单信息不符或重试结束仍未确认时，查找日志 `EPay verification failed`。已启用 Telegram 机器人并绑定管理员时，会按支付渠道和异常类型在五分钟内最多提醒一次。请核对商户实收账单后处理，不要仅凭支付返回页面补单。
- 更新面板及独立队列容器后，用一笔小额订单核对支付、手续费和实际开通记录。无需新增数据库表。

## 节点管理

在 **服务器管理** 创建机器和 MX 节点，并管理节点的绑定及启用状态。通过机器详情可复制安装命令。 命令中的 `--panel` 取节点设置中 WebSocket 地址的主机和端口，使用 HTTPS 并省略路径。WebSocket 地址留空时使用当前后台请求的主机和端口。该入口需能访问 Xboard 的机器 API。

在 **系统配置 → 节点设置 → 节点安装源** 可覆盖安装脚本地址及版本，也可设置生成命令时使用的节点实例名称。清空这些字段后，面板使用部署默认值。如果部署的 `.env` 设置了 `XBOARD_NODE_INSTALLER_URL`、`XBOARD_NODE_INSTALLER_VERSION` 或 `XBOARD_NODE_INSTALLER_INSTANCE`，面板会使用相应的部署值。

在 Alpine Linux（OpenRC）主机上，复制「服务器管理」生成的命令即可在 root 的默认 shell 执行。命令会自动安装 Bash、curl 和 CA 证书。非 root 用户需要 sudo 或 doas 权限。使用旧版自定义安装地址或固定版本时，请先确认脚本支持 Alpine。

在 **系统配置 → 节点通信** 中可以调整「到期用户移除通知」。默认开启，每分钟检查，默认宽限 60 秒。设为 0 时，在到期后的首次检查中通知在线 WebSocket 节点。宽限时间只影响通知，不延长套餐有效期或删除账号。通过 HTTP 拉取用户列表的 MX 节点会在到期后的下一次拉取中更新，续期后恢复。请保持面板调度器运行。可用 `php artisan check:expired --dry-run` 预览待通知的数量，不发送通知或写入同步标记。

节点机的安装、升级、旧版迁移、多实例和运行验收见 [MX-WebSocket-Node 部署文档](https://github.com/Furina-Lee/MX-WebSocket-Node/blob/dev/README.md)。

## 订阅与 MX 配置

### 客户端 UA 识别

在 **系统配置 → 订阅设置 → 客户端 UA 识别** 每行填写一条 `关键字=模板`，例如 `NewClient=clashmeta`。匹配不区分大小写，多条规则命中时优先使用最长关键字。普通订阅先匹配自定义规则，再回退到内置识别。显式 `flag`、`format=uri`、Loon 专用格式和纯 MX 订阅沿用原有分流。清空并保存可恢复内置识别。

### Loon 完整配置

在后台 **系统配置 → 订阅模板 → Loon** 编辑模板，修改后自动保存。`[Proxy]` 段中保留独占一行的 `{{PROXIES}}`，面板会在此填入用户有权使用的兼容节点。策略组里可以用 `{{PROXY_NAMES}}` 引用这些节点，无兼容节点时替换为 `DIRECT`。DNS、分流和远程规则可按 Loon 的配置格式编写。

在用户的订阅链接后添加 `?format=loon-config`。如果已经有查询参数，用 `&format=loon-config`。把生成的 URL 作为 **远程配置** 导入 Loon。用户订阅 API 也会返回 `loon_config_url`。在 **系统配置 → 订阅设置** 打开 **Loon 通用订阅下发完整配置** 后，Loon 的「远程配置」可直接使用通用订阅链接。此开关默认关闭。打开后，旧的 Loon 远程节点订阅可在链接上添加 `format=loon-nodes`，继续获取节点列表。

### MX 协议配置

#### MC1 配置模板

选择 MX 的 Mundo Connect 1 传输后，协议配置编辑器可插入 MC1 模板。默认 `mode` 为 `auto`，`host` 取 TLS 的 SNI，`path` 为斜杠加 16 位随机十六进制字符。每次插入模板或复制节点会生成新的路径。保存已有节点时保留明确填写的路径和 Host。

SNI 输入框右侧的按钮可生成形如 `mx-<随机值>.example` 的合法域名。该名称用于配置，无需 DNS 解析。若启用常规证书校验，应使用与实际服务端证书匹配的 SNI。无 Docker 的部署在更新管理后台文件后，可运行 `php scripts/patch-admin-mc1.php` 生成新版管理后台资源。

#### MundoRDP 配置模板

MX 节点的传输选择切到 MundoRDP 后，协议配置立即载入一个只含 `username` 的模板。用户名由 `user` 加 12 位随机十六进制字符组成。打开已有 MundoRDP 节点时会保留现有配置；可以在协议配置编辑器中主动插入新模板。

#### FlClash-FOSS 的 MX 订阅

FlClash-FOSS 的 Mundo 模式默认以 `mundoconnect/1.0` 请求订阅。面板会返回纯文本 URI，每行一个节点，MX 节点使用 `mx://`。只请求 MX 节点时也会使用这个格式。若客户端使用自定义 User-Agent，可在订阅地址追加 `format=uri`；只导入 MX 时，可同时加入 `types=mx`。已有查询参数使用 `&` 拼接。

普通 Clash 客户端的混合协议订阅继续使用原来的 YAML 格式。要在 FlClash-FOSS 使用 MX，请把 URI 订阅导入 Mundo 模式。

#### MX 的 TLS 和订阅链接

普通 TLS 的 MX 配置不会下发 `tls_settings.private_key`。在面板的 TLS 设置开启「允许不安全」时，生成的 MX 链接带 `allowInsecure=1`。这个参数交给客户端决定是否跳过证书校验。更改节点的传输、SNI 或证书设置后，应刷新客户端订阅。生产环境使用常规证书校验时，SNI 应与服务端证书匹配。

### 升级到流量配额修复版

先在面板部署目录按[更新现有 Docker 部署](#更新现有-docker-部署)升级 Xboard。更新脚本会备份数据库并执行迁移。面板恢复访问后，确认配额上报迁移状态为 **Ran**：

```bash
docker compose exec xboard php artisan migrate:status | grep node_traffic_reports
```

若部署使用多个 Compose 文件，请沿用实际部署的全部 `-f` 参数。

## Docker 镜像

两个版本使用相同的 Xboard 面板代码，均支持 MX/Mundo、内置 Redis 和 Linux AMD64 / ARM64。两种镜像都默认启动节点 WebSocket worker，HTTP 和 WebSocket 的入口方式不同。

| | 标准版 | 完整版 |
| --- | --- | --- |
| 镜像 | `ghcr.io/furina-lee/xboard:standard` | `ghcr.io/furina-lee/xboard:full` |
| HTTP 入口 | Octane 直接监听 `7001` | Caddy 监听 `7001`，转发给 Octane |
| 节点 WebSocket | worker 默认开启，外部反代将 `/ws` 转发到 `8076` | worker 默认开启，内置 Caddy 在 `7001` 处理 `/ws` |
| 适用场景 | 1Panel OpenResty、aaPanel Nginx 等外部反向代理，以及直接访问面板 | 希望通过同一个容器入口代理 HTTP 和 WebSocket |

完整版的 Caddy 在容器内提供 HTTP 转发。公网 HTTPS 可交由宿主机上的反向代理处理。WebSocket 入口与 MX 节点兼容性还取决于节点端实现。

GitHub Actions 从 `master` 构建镜像。可用 `standard-<SHA>` 或 `full-<SHA>` 固定版本。兼容标签 `1panel` 对应标准版，`latest` 对应完整版。

### 节点 WebSocket 与 1Panel 反代

| 参数 | 标准版默认值 | 完整版默认值 | 用途 |
| --- | --- | --- | --- |
| `ENABLE_WS_SERVER` | `true` | `true` | 是否启动节点 WebSocket worker |
| `ENABLE_CADDY` | `false` | `true` | 是否使用容器内 Caddy |
| `OCTANE_PORT` | `7001` | `7002` | 面板 HTTP 服务在容器内的监听端口 |
| `WS_HOST` | `0.0.0.0` | `127.0.0.1` | worker 在容器内的绑定地址 |
| `WS_PORT` | `8076` | `8076` | worker 在容器内的监听端口 |
| `CADDY_LISTEN_PORT` | 未使用 | `7001` | 完整版容器的 HTTP / WebSocket 统一入口 |

Xboard 后台「系统配置 → 节点配置」的 WebSocket 开关与容器变量分开生效。后台需要开启 WebSocket，且能从缓存读取 worker 心跳，才会向节点公布 WebSocket 地址。使用 HTTPS 面板时，节点应收到可访问的 `wss://你的面板域名/ws`。若 TLS 在反代终止，请正确转发 `X-Forwarded-Proto`；也可在后台显式设置完整的 `wss://` 地址。

**1Panel 一键部署**

默认通过 `7001` 提供面板和节点 HTTPS API。安装模板关闭 WebSocket worker，节点通过面板 HTTPS 获取配置并上报状态和流量。站点反向代理指向宿主机 `127.0.0.1:7001` 即可。

**标准版手动启用 WebSocket**

1. 在「容器 → 编排」检查 Xboard 服务的 Compose 配置。旧编排或旧迁移生成的 override 可能仍有 `ENABLE_WS_SERVER: "false"`，需要改为 `"true"` 或删除该覆盖。要应用镜像或环境变量变更，请重新创建容器。单纯重启不会加载新的 Compose 环境变量。
2. 宿主机运行 OpenResty 时，保留现有 HTTP 映射，并增加 `127.0.0.1:8076:8076`。此映射可按需手动添加。若已有端口占用，可用 `127.0.0.1:18076:8076`，并把反代上游端口改成 `18076`。如果反代本身在容器内，且与 Xboard 在同一 Docker 网络，用 Xboard 容器的网络别名和 `8076`，不要用反代容器自己的 `127.0.0.1`。
3. 在 1Panel 对应网站的 OpenResty 配置中，站点原来的 HTTP 上游继续指向 `7001`。在同一个 `server` 块内添加或修改下面的 `/ws` 规则。此例适用于宿主机上的 OpenResty。

```nginx
location = /ws {
    proxy_pass http://127.0.0.1:8076;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 120s;
    access_log off;
}
```

**完整版**

外部 HTTPS 反代只需将面板 HTTP 和 `/ws` 都送到 `7001`，并传递 WebSocket 升级头。容器内 Caddy 会把 `/ws` 转到 worker，无需向宿主机发布 `8076`。

**验收**

```bash
docker compose ps
docker compose logs --tail=100 xboard | grep -Ei 'Starting services|ws-server|websocket'
```

容器启动日志应出现 `ws=true`，随后出现 `ws-server` 进入 `RUNNING` 的记录。若 worker 已运行但面板依然返回 `websocket.enabled=false`，检查后台开关及 Web 与 worker 是否使用同一缓存连接和前缀。若已经返回地址却无法连接，检查 HTTPS 证书、`/ws` 代理和访问规则。节点连通性与上报验收见 [节点端验收文档](https://github.com/Furina-Lee/MX-WebSocket-Node/blob/dev/README.md#验收与维护)。

## 全新安装

在 Linux 上准备 [Docker Engine 和 Docker Compose v2](https://docs.docker.com/engine/install/) 及 `curl`。先在终端用 `cd` 进入要部署的目录，再执行对应版本的命令。安装器会在**当前目录**写入 `compose.yaml`、`.env`、`.docker/`、`storage/` 和 `plugins/`。SQLite 数据库位于 `.docker/.data/database.sqlite`，内置 Redis 数据位于 `.docker/redis/`。当前目录已有 `.env`、Compose 文件或部署数据目录时，脚本会退出。

**标准版**

```bash
installer="$(curl -fsSL https://raw.githubusercontent.com/Furina-Lee/Xboard/master/scripts/install.sh)" && bash -c "$installer" -- standard
```

**完整版**

```bash
installer="$(curl -fsSL https://raw.githubusercontent.com/Furina-Lee/Xboard/master/scripts/install.sh)" && bash -c "$installer" -- full
```

### 1Panel 一键部署

先在终端进入部署目录，确认 1Panel 的 Docker 网络 `1panel-network` 已存在，然后执行：

```bash
installer="$(curl -fsSL --proto '=https' --proto-redir '=https' https://raw.githubusercontent.com/Furina-Lee/Xboard/master/scripts/install-1panel.sh)" && bash -c "$installer"
```

脚本使用标准版镜像，加入 `1panel-network`，只映射 `7001`。在 1Panel 中把 HTTPS 网站反代到 `http://127.0.0.1:7001`。使用同一 Docker 网络上的数据库时，安装菜单中的数据库主机填写容器名。

### 选择数据库

| 数据库 | 安装前准备 |
| --- | --- |
| SQLite | 直接选择 SQLite，安装器会在当前部署目录创建数据库文件。 |
| MySQL / MariaDB | 准备一个 Xboard 容器可访问的空库。在菜单选择 MySQL，默认端口为 `3306`。 |
| PostgreSQL | 准备一个 Xboard 容器可访问的空库，默认端口为 `5432`。此选项需要含 `pdo_pgsql` 的新版面板镜像。 |

使用 SQLite 时，安装器会按需创建 `.docker/.data/`。已有安装可继续使用相对于项目目录的数据库路径，也支持绝对路径。旧配置以斜杠开头时，如果项目目录下已有对应的库文件，将继续使用该文件。升级前请核对实际使用的数据库文件并做好备份。

使用外部数据库时，按提示填写容器可访问的主机、端口、数据库名、用户名和密码。同一 Docker 网络里的数据库可以使用服务名或容器名。管理员账号按安装提示填写。

保存安装程序输出的管理员凭据和后台路径，访问 `http://服务器地址:7001`。排查启动问题可在当前部署目录执行 `docker compose logs --tail=100 xboard`。

- **aaPanel** 使用标准版并将站点反向代理指向 `127.0.0.1:7001`。需要宿主机网络时，可使用 [host 模板](./compose.host.sample.yaml)。

## 迁移已有 Docker 部署

在现有部署目录下载脚本并预览，确认输出的 Compose 文件、服务名、镜像、已有 override 和备份目录。在终端省略 `--edition` 会提示选择标准版或完整版。

```bash
curl -fsSL --retry 3 https://raw.githubusercontent.com/Furina-Lee/Xboard/master/scripts/migrate-to-mx-mundo.sh -o migrate-to-mx-mundo.sh.new &&
bash -n migrate-to-mx-mundo.sh.new &&
mv migrate-to-mx-mundo.sh.new migrate-to-mx-mundo.sh
bash migrate-to-mx-mundo.sh --health-url http://127.0.0.1:7001/ --dry-run
bash migrate-to-mx-mundo.sh --health-url http://127.0.0.1:7001/ --apply
```

也可传 `--edition standard` 或 `--edition full`。迁移会备份 MySQL 或 SQLite 及部署配置、拉取镜像并更新数据库。完整版迁移会先列出并停止检测到的反向代理容器。自定义代理可用 `--proxy-container 容器名` 补充。代理停机可能影响同机其他站点。迁移失败时脚本会尝试恢复原镜像、原 Compose override 和本次停止的代理。数据库变更需根据备份单独处理。基础 Compose 和 `.env` 保持原样。迁移后按脚本打印的 Compose 命令启动，保留命令中的所有 `-f` 文件。详细参数及回滚见下文。

## 更新现有 Docker 部署

适用于本仓库的 GHCR 镜像及旧版 1Panel 本地镜像 `xboard:mx-mundo-1panel`。在原部署目录下载上面的最新版脚本后执行：

```bash
bash migrate-to-mx-mundo.sh --upgrade --health-url http://127.0.0.1:7001/
```

脚本识别现有版本，备份后拉取同版最新镜像，执行更新并检查 HTTP。首次启动默认最多等待 600 秒，可用 `--health-timeout 900` 延长到 15 分钟。超时时会在快照目录保存 `startup.log`。升级失败会尝试恢复旧镜像。升级保持外部代理运行。自定义 Compose 文件或 override 可通过 `--compose` 和 `--override` 指定。

### 下载返回 503 时

可通过 GitHub API 下载同一份脚本：

```bash
curl -fsSL --retry 3 \
  -H 'Accept: application/vnd.github.raw+json' \
  'https://api.github.com/repos/Furina-Lee/Xboard/contents/scripts/migrate-to-mx-mundo.sh?ref=master' \
  -o migrate-to-mx-mundo.sh.new &&
bash -n migrate-to-mx-mundo.sh.new &&
mv migrate-to-mx-mundo.sh.new migrate-to-mx-mundo.sh
```

MySQL 和 MariaDB 的备份命令使用 `--no-tablespaces`，应用账号无需为表空间导出获得 `PROCESS` 权限。如果旧脚本报这个错误，重新下载后再运行原命令。

### 手动回退

```bash
bash migrate-to-mx-mundo.sh --rollback /path/to/snapshot --yes
```

将路径替换为脚本输出的快照目录。手动回退恢复原应用镜像和部署配置，数据库使用备份单独恢复。

### 迁移脚本参数

| 参数 | 用途 |
| --- | --- |
| `--dry-run` | 默认模式，仅预览。加在 `--upgrade` 后可预览升级。 |
| `--apply` | 执行迁移。 |
| `--upgrade` | 识别当前版本并升级到对应的 GHCR 镜像。 |
| `--rollback SNAPSHOT_DIR` | 从指定快照回退，需加 `--yes`。 |
| `--edition standard\|full` | 指定标准版或完整版。迁移时交互终端省略此参数会提示选择，非交互默认标准版。 |
| `--root DIR` | 原部署目录，默认当前目录。 |
| `--compose FILE` | 主 Compose 文件，默认使用 `compose.yaml` 或 `compose.yml`。 |
| `--override FILE` | 已有 override 文件，默认检测 `compose.mx-mundo.override.yaml`。 |
| `--service NAME` | Xboard 服务名，默认 `xboard`。 |
| `--mysql-service NAME` | 执行 MySQL 导出的 Compose 服务，默认使用 Xboard 服务。 |
| `--backup-dir DIR` | 快照目录，默认在部署目录的上一级创建带时间戳的备份目录。 |
| `--image IMAGE` | 迁移时指定镜像，可填写固定版本标签。`--upgrade` 自动选取当前版本对应的发布标签。 |
| `--health-url URL` | 指定宿主机可访问的检查地址。省略时检查容器内的 HTTP。 |
| `--health-timeout SEC` | 等待 HTTP 就绪的秒数，默认 600。可传 `--health-timeout 900`。 |
| `--proxy-container NAME` | 迁移完整版时将自定义代理加入停机列表，可重复传入。 |
| `--skip-db-backup` | 跳过脚本的数据库备份，仅在已有外部备份时使用。 |
| `--yes` | 跳过确认，包括已列出的代理停机。 |
| `-h`、`--help` | 显示用法。 |
| `--dockerfile FILE` | 兼容旧命令。`Dockerfile` 对应完整版，`Dockerfile.1panel` 对应标准版。 |

例如，先预览 1Panel 升级，并给冷启动留出 15 分钟：

```bash
bash migrate-to-mx-mundo.sh --upgrade --dry-run \
  --health-url http://127.0.0.1:7001/ --health-timeout 900
```

- [已有部署迁移补充说明](./docs/en/installation/migrate-existing-compose.md)
- [GitHub Actions 构建记录](https://github.com/Furina-Lee/Xboard/actions/workflows/docker-publish.yml)
- [GitHub Container Registry](https://github.com/Furina-Lee/Xboard/pkgs/container/xboard)

本仓库发布的面板镜像在管理后台左下角显示固定版本编号。编号取自 master 分支的第一父链提交数，同一提交的标准版、完整版和重新构建使用同一编号。

## 运行测试

修改内置用户主题后，运行 `node scripts/version-builtin-theme.mjs` 同步资源版本，再运行 `node --test tests/JavaScript/*.test.mjs` 检查静态资源和模块依赖。后台源码及浏览器测试的本地运行方法见 [admin-ui/README.md](admin-ui/README.md)。

镜像发布前的浏览器测试直接加载仓库中将要发布的前端文件，使用本地模拟接口检查桌面和手机布局。修改后台源码后请先构建并提交相应产物。

在仓库根目录构建测试镜像。修改源码后重新构建，运行时可追加 PHPUnit 参数筛选用例。

```bash
docker build -f .docker/test/Dockerfile -t xboard-tests .
docker run --rm --network none xboard-tests
```

[TLS 证书固定与 AnyTLS 客户端指纹配置](docs/en/operations/tls-certificate-pinning.md)

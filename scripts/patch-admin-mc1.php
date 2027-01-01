<?php

// Xboard ships its admin frontend as a pinned, prebuilt submodule.
$root = $argv[1] ?? dirname(__DIR__) . '/public/assets/admin';
$manifestFile = $root . '/manifest.json';
$manifest = json_decode(file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
$entry = $manifest['index.html']['file'];
$source = file_get_contents($root . '/' . $entry);
// A previous release may already have patched the manifest. Always rebuild from
// the pinned inputs so a change to a page or stylesheet gets a new asset URL.
if (str_starts_with($entry, 'assets/index-mc1-') || str_contains($source, 'function xboardGenerateMc1Template(')) {
    $source = file_get_contents($root . '/assets/index-023810aa2cb7.js');
}

function replaceOnce(string $source, string $before, string $after): string
{
    if (substr_count($source, $before) !== 1) {
        throw new RuntimeException('Unsupported admin bundle: ' . substr($before, 0, 120));
    }

    return str_replace($before, $after, $source);
}

$helpers = <<<'JS'
// Consume only failures already shown by Axios, and only at terminal UI
// callbacks. Errors in a success handler must still surface.
const xboardReportedFailures = new WeakSet();
function xboardRejectReported(reason) {
  const error = reason && typeof reason === "object" ? reason : {code: -1, message: reason, data: null};
  xboardReportedFailures.add(error);
  return Promise.reject(error);
}
function xboardHandleReported(error) {
  if (!xboardReportedFailures.has(error)) throw error;
}
function xboardAfterWrite(request, onSuccess) {
  return request.then(onSuccess, xboardHandleReported);
}
function xboardPaymentFeeText(field) {
  const labels = {
    "zh-CN": {
      percent: "百分比手续费须为 0 至 99.99，最多两位小数",
      fixed: "固定手续费须为 0 至 21474836.47 元，最多两位小数",
      formula: "实付 =（应付 + 固定手续费）÷（1 − 费率）",
    },
    "ru-RU": {
      percent: "Ставка от 0 до 99,99 %, до двух знаков после запятой",
      fixed: "Фиксированная комиссия от 0 до 21474836,47, до двух знаков после запятой",
      formula: "К оплате = (сумма + фиксированная комиссия) ÷ (1 − ставка)",
    },
    en: {
      percent: "Enter 0 to 99.99% with up to two decimal places",
      fixed: "Enter 0 to 21474836.47 with up to two decimal places",
      formula: "Total = (amount + fixed fee) ÷ (1 − rate)",
    },
  };
  return (labels[lL.language] || labels.en)[field];
}
function xboardCouponText(key) {
  const labels = {
    "zh-CN": {
      code: "自定义券码",
      edit: "保存后旧券码失效，剩余次数和使用记录保留",
      count: "自定义券码时留空或填 1。批量生成 1–500 张随机券码会自动启用并下载 CSV。",
      invalid: "请检查优惠券名称、金额、数量和有效期",
      check: "未能确认优惠券保存结果，请先核对列表，避免重复提交",
    },
    "ru-RU": {
      code: "Свой код купона",
      edit: "Старый код перестанет действовать. Остаток и история сохранятся.",
      count: "Для своего кода оставьте поле пустым или введите 1. Пакет из 1–500 случайных кодов активируется и скачивается в CSV.",
      invalid: "Проверьте название, сумму, количество и срок действия купона",
      check: "Сохранение не подтверждено. Проверьте список, прежде чем повторить операцию.",
    },
    en: {
      code: "Custom coupon code",
      edit: "The old code will stop working. Remaining uses and history are kept.",
      count: "For a custom code leave this blank or enter 1. Batches of 1–500 random codes are activated and exported to CSV.",
      invalid: "Check the coupon name, value, quantity and dates",
      check: "Save unconfirmed. Check the coupon list before submitting again.",
    },
  };
  return (labels[lL.language] || labels.en)[key];
}
function xboardCouponPayload(values, original) {
  const payload = {...values, code: values.code?.trim() || null};
  if (original?.id) {
    payload.original_code = original.code;
    if (String(values.limit_use ?? "") === String(original.limit_use ?? "")) delete payload.limit_use;
  }
  if (payload.code && payload.generate_count === 1) payload.generate_count = null;
  return payload;
}
function xboardCouponError(error, fallback) {
  const path = error.config?.url?.split("?")[0] || "";
  if (!/\/coupon\/(generate|update)$/.test(path)) return fallback;
  const status = error.response?.status;
  const detail = Object.values(error.response?.data?.errors || {}).flat().find(item => typeof item === "string" && item.trim());
  if (detail) return detail;
  if (fallback && fallback !== lL.t("common:http.unknownException")) return fallback;
  if (status === 422) return xboardCouponText("invalid");
  return xboardCouponText("check") + (status ? " (HTTP " + status + ")" : "");
}
function xboardUnconfirmedWrite() {
  const message = ({"zh-CN":"未能确认保存结果，请刷新后核对","ru-RU":"Не удалось подтвердить сохранение. Обновите страницу и проверьте данные."})[lL.language] || "Could not confirm the save. Refresh and check the result.";
  gE.error(message);
  return xboardRejectReported({code: -1, message, data: null});
}
function XboardWriteSwitch({value, save, refresh}) {
  const [pending, setPending] = H.useState(false);
  const lock = H.useRef(false);
  async function toggle(next) {
    if (lock.current) return;
    lock.current = true;
    setPending(true);
    try {
      const result = await save(next);
      if (result !== true && result?.data !== true) await xboardUnconfirmedWrite();
      await refresh();
    } catch (error) {
      xboardHandleReported(error);
    } finally {
      lock.current = false;
      setPending(false);
    }
  }
  return Q.jsx(oZt, {checked: value === true || value === 1 || value === "1", disabled: pending, onCheckedChange: toggle});
}
function xboardMc1Random(size) {
  return Array.from(crypto.getRandomValues(new Uint8Array(size)),
    byte => byte.toString(16).padStart(2, "0")).join("");
}
function xboardGenerateMundoRdpTemplate() {
  return {username: "user" + xboardMc1Random(6)};
}
function xboardChangeMxTransport(form, field, next) {
  if (next === "mundordp" && field.value !== next) {
    form.setValue("network_settings", xboardGenerateMundoRdpTemplate(), {shouldDirty: true});
  }
  field.onChange(next);
}
function xboardGenerateMc1Sni() {
  return "mx-" + xboardMc1Random(6) + ".example";
}
function xboardSetMc1Sni(form, previous, next) {
  const settings = form.getValues("network_settings") || {};
  if (!settings.host || settings.host === previous) {
    form.setValue("network_settings", {...settings, host: next}, {shouldDirty: true});
  }
}
function xboardGenerateMc1Template(form) {
  let sni = (form.getValues("tls_settings.server_name") || "").trim();
  if (!sni) {
    sni = xboardGenerateMc1Sni();
    form.setValue("tls_settings.server_name", sni, {shouldDirty: true});
  }
  return {host: sni, mode: "auto", path: "/" + xboardMc1Random(8)};
}
function xboardMxForm(props) {
  return Q.jsx(k4t, {...props, mxMode: true});
}
function xboardMc1SniControl(form, field, t) {
  const label = {"zh-CN": "随机生成 SNI", "ru-RU": "Сгенерировать SNI"}[lL.language] || "Generate random SNI";
  const input = Q.jsx(u8e, {
    className: "font-mono text-xs min-w-0",
    placeholder: t("dynamic_form.vmess.tls_settings.server_name.placeholder"),
    ...field,
    onChange(event) {
      const next = event.target.value;
      xboardSetMc1Sni(form, field.value, next);
      field.onChange(event);
    },
  });
  return Q.jsxs("div", {className: "flex items-center gap-2", children: [
    Q.jsx(Yy, {children: input}),
    Q.jsx(Lf, {type: "button", variant: "outline", size: "icon", className: "shrink-0",
      title: label, "aria-label": label, onClick() {
        const next = xboardGenerateMc1Sni();
        xboardSetMc1Sni(form, field.value, next);
        field.onChange(next);
      }, children: Q.jsx("span", {"aria-hidden": true, children: "⟳"})}),
  ]});
}
JS;

// The percentage applies to the gross charge. A 100% rate leaves no net proceeds.
$source = replaceOnce($source,
    'handling_fee_percent:yy().min(0).max(100).optional().nullable()',
    'handling_fee_percent:yy().min(0,xboardPaymentFeeText("percent")).max(99.99,xboardPaymentFeeText("percent")).multipleOf(0.01,xboardPaymentFeeText("percent")).optional().nullable()');
$source = replaceOnce($source,
    'placeholder:r("form.fields.handling_fee_percent.placeholder")',
    'placeholder:"0–99.99",description:xboardPaymentFeeText("formula")');
$source = replaceOnce($source,
    'handling_fee_fixed:yy().min(0).optional().nullable()',
    'handling_fee_fixed:yy().min(0,xboardPaymentFeeText("fixed")).max(2147483647,xboardPaymentFeeText("fixed")).int(xboardPaymentFeeText("fixed")).optional().nullable()');
$source = replaceOnce($source,
    'value:g?g(e):e.value??"",onChange:t=>{h?h(t.target.value,e):e.onChange(t)}',
    'step:["handling_fee_fixed","handling_fee_percent"].includes(t)?"0.01":undefined,value:g?g(e):e.value??"",onChange:t=>{h?h(t.target.value,e):e.onChange(t)}');
$source = replaceOnce($source,
    'onChangeCustom:(e,t)=>{t.onChange(100*parseFloat(e))}',
    'onChangeCustom:(e,t)=>{const cents=Number(e)*100;t.onChange(e===""?null:/^\d*(?:\.\d{0,2})?$/.test(e)?Math.round(cents):cents)}');

// Reject business errors before the legacy mutation callbacks can show a success toast.
$source = replaceOnce($source,
    'TL.interceptors.response.use(e=>e?.data||{code:-1,message:lL.t("common:http.unknownError")},e=>{',
    <<<'JS'
TL.interceptors.response.use(e=>{
  const data = e?.data;
  const path = e?.config?.url?.split("?")[0] || "";
  const write = e?.config?.method?.toLowerCase() === "post" &&
    !["/fetch","/getThemeConfig","/getPaymentForm","/getStatUser","/order/detail"].some(suffix=>path.endsWith(suffix));
  const failed = ["fail","failed","error",false].includes(data?.status) || data?.success === false || data?.ok === false;
  if (failed) {
    const message = Object.values(data.errors || {}).flat()[0] || data.message || lL.t("common:http.unknownError");
    gE.error(message);
    return xboardRejectReported({code: -1, message, data: null});
  }
  if (write && e.config.responseType === "blob") {
    if (!(data instanceof Blob) || /json/i.test(data.type)) return xboardUnconfirmedWrite();
    return data.slice(0, 512).text().then(prefix => {
      const [header, row] = prefix.trimStart().split(/\r?\n/, 2);
      if (["<", "{", "["].includes(header[0]) || !header.includes(",") ||
          (!path.endsWith("/user/dumpCSV") && !row?.trim())) return xboardUnconfirmedWrite();
      return data;
    });
  }
  // The legacy coupon generator receives the CSV as text, not a JSON envelope.
  if (write && path.endsWith("/coupon/generate") && typeof data === "string") {
    return /^"?(?:名称|name)"?,[^\n]*\n[^\n]*\S/i.test(data.trimStart()) ? data : xboardUnconfirmedWrite();
  }
  if (write && data !== true) {
    const rejected = data?.data === false || data?.data === null || data?.data?.success === false || data?.data?.ok === false;
    const confirmed = data?.status === "success" || data?.success === true || data?.ok === true || data?.data != null ||
      (path.includes("/plugin/") && typeof data?.message === "string" && data.message.trim());
    if (rejected || !confirmed) return xboardUnconfirmedWrite();
  }
  return data ?? {code:-1,message:lL.t("common:http.unknownError")};
},e=>{
JS);

$source = replaceOnce($source, 'Promise.reject(e.response?.data||{data:null,code:-1,message:lL.t("common:http.unknownError")})',
    'xboardRejectReported(e.response?.data||{data:null,code:-1,message:lL.t("common:http.unknownError")})');
$source = replaceOnce($source, 'gE.error(n||i[t]||lL.t("common:http.unknownException"))',
    'gE.error(xboardCouponError(e,n||i[t])||lL.t("common:http.unknownException"))');

// Keep the code visible for quantity 1 and use the same JSON/CSV distinction as the API.
$source = replaceOnce($source,
    '"create"===n&&Q.jsx(TYt,{control:m.control,name:"generate_count",type:"number",label:o("form.generateCount.label"),placeholder:o("form.generateCount.placeholder"),description:o("form.generateCount.description"),className:"w-full"}),(!m.watch("generate_count")||null==m.watch("generate_count"))&&Q.jsx(TYt,{control:m.control,name:"code",label:o("form.code.label"),placeholder:o("form.code.placeholder"),description:o("form.code.description"),className:"w-full"})',
    'Q.jsx(TYt,{control:m.control,name:"code",label:xboardCouponText("code"),placeholder:o("form.code.placeholder"),description:"edit"===n?xboardCouponText("edit"):o("form.code.description"),className:"w-full"}),"create"===n&&Q.jsx(TYt,{control:m.control,name:"generate_count",type:"number",label:o("form.generateCount.label"),placeholder:o("form.generateCount.placeholder"),description:xboardCouponText("count"),onChangeCustom:(v,f)=>f.onChange(v===""?null:Number(v)),className:"w-full"})');
$source = replaceOnce($source, 'async e=>{const i=await nT(e);if(e.generate_count&&"string"==typeof i)',
    'async values=>{const payload=xboardCouponPayload(values,e);const i=await nT(payload).catch(err=>{xboardHandleReported(err);if(!err.errors&&!err.status)t()});if(i===undefined)return;if(payload.generate_count&&"string"!=typeof i){await xboardUnconfirmedWrite().catch(xboardHandleReported);return}if(payload.generate_count)');

// The pinned build uses uncontrolled switches. A rejected toggle must not look saved.
$switches = [
    'defaultChecked:t.getValue("enable"),onCheckedChange:async()=>{const{data:n}=await fD({id:t.original.id});n||e()}' => 'value:t.getValue("enable"),save:()=>fD({id:t.original.id})',
    'defaultChecked:t.getValue("show"),onCheckedChange:async()=>{const{data:n}=await wD(t.original.id);n||e()}' => 'value:t.getValue("show"),save:()=>wD(t.original.id)',
    'defaultChecked:t.getValue("show"),onCheckedChange:async()=>{DD({id:t.original.id}).then(({data:t})=>{t||e()})}' => 'value:t.getValue("show"),save:()=>DD({id:t.original.id})',
    'defaultChecked:t.original.show,onCheckedChange:n=>{rT({id:t.original.id,show:n}).then(({data:t})=>!t&&e())}' => 'value:t.original.show,save:n=>rT({id:t.original.id,show:n})',
];
foreach (['show', 'sell', 'renew'] as $flag) {
    $from = 'defaultChecked:t.getValue("' . $flag . '"),onCheckedChange:n=>{MD({id:t.original.id,' . $flag . ':n}).then(({data:t})=>{!t&&e()})}';
    $switches[$from] = 'value:t.getValue("' . $flag . '"),save:n=>MD({id:t.original.id,' . $flag . ':n})';
}
foreach ($switches as $before => $after) {
    $source = replaceOnce($source, 'Q.jsx(oZt,{' . $before . '})', 'Q.jsx(XboardWriteSwitch,{' . $after . ',refresh:e})');
}

// Do not swallow failures in the shared HTTP client. Only these fire-and-forget
// forms/actions omit an error callback in the pinned build.
foreach ([
    'kT.saveSettings(e)', '_D({ids:a.map(e=>e.id)})', 'WL(e,t)', 'HL(t)', 'zL(i)',
    'kT.updateSystemConfig({frontend_theme:e})', 'yD(t)', 'xD(n.original.id)', 'CD(m.map(e=>e.id))',
    'ED(t)', 'LD({id:t.original.id})', 'TD({ids:a.map(e=>e.id)})', 'rD(t)', 'YL({id:e.id})',
    'JL({id:e.id})', 'KL({id:e.id})', 'sD({id:n.original.id})', 'cD({id:n.original.id})',
    'AD({id:e.id})', 'OD(e)', 'PD(e)', 'zD(t)', 'iT({id:e.id})', 'lT(t.original.id)', 'aT(i)',
] as $request) {
    $source = replaceOnce($source, $request . '.then(', 'xboardAfterWrite(' . $request . ',');
}

// The remaining async click handlers have no catch. Stop *before* the success
// effects (closing the form, clearing the ticket draft, etc.) on a rejected API call.
foreach ([
    'QL(t)', 'VD({trade_no:n.original.trade_no})', 'WD({trade_no:n.original.trade_no})',
    'HD({trade_no:n.original.trade_no,commission_status:J$t.PROCESSING})',
    'HD({trade_no:n.original.trade_no,commission_status:J$t.INVALID})',
    'wT(r.original.id)', 'wT(_)', 'wT(n)', 'xT({id:_,message:e})',
] as $request) {
    $source = replaceOnce($source, 'await ' . $request . ',', 'if(!await xboardAfterWrite(' . $request . ',()=>true))return;');
}
foreach (['pD(t)', 'qL({...s,type:l,transfer_enable:i})'] as $request) {
    $source = replaceOnce($source, '(await ' . $request . ').data&&', '(await ' . $request . '.catch(xboardHandleReported))?.data&&');
}
foreach ([
    'const{data:n}=await mD({id:t.original.id})',
    'const{data:t}=await fT({user_id:e.id,reason:o.trim()||void 0})',
    'const{data:s}=await cT(n)',
] as $statement) {
    $source = replaceOnce($source, $statement . ';', $statement . '.catch(xboardHandleReported)??{};');
}
$source = replaceOnce($source, 'const s=await cT(n);if(s&&s instanceof Blob)',
    'const s=await cT(n).catch(xboardHandleReported);if(s&&s instanceof Blob)');

$source = replaceOnce($source, 'function m4t({dialogTrigger:e,value:t,setValue:n,templateType:i})',
    "\n" . $helpers . "\n" . 'function m4t({dialogTrigger:e,value:t,setValue:n,templateType:i,mc1Template:mxTemplate,mundoRdpTemplate:rdpTemplate})');
$source = replaceOnce($source, 'case"xhttp":return["xhttp"];default:return[]',
    'case"xhttp":return["xhttp"];case"mc1":return mxTemplate?["mc1"]:[];case"mundordp":return rdpTemplate?["mundordp"]:[];default:return[]');
$source = replaceOnce($source, 'const e=JSON.stringify(t.content,null,2);l(e),d(null)',
    'const a=JSON.stringify(e==="mc1"&&mxTemplate?mxTemplate():e==="mundordp"&&rdpTemplate?rdpTemplate():t.content,null,2);l(a),d(null)');
$source = replaceOnce($source, 'mx:{schema:C4t(e,t),component:k4t}',
    'mx:{schema:C4t(e,t),component:xboardMxForm}');
$source = replaceOnce($source, 'k4t=({form:e,t:t})=>',
    'k4t=({form:e,t:t,mxMode:mxMode})=>');
$source = replaceOnce($source,
    'name:"tls_settings.server_name",render:({field:e})=>Q.jsxs(Gy,{className:"flex-[2]",children:[Q.jsx(Zy,{className:"text-[12px] font-mono text-foreground/80",children:t("dynamic_form.vmess.tls_settings.server_name.label")}),Q.jsx(Yy,{children:Q.jsx(u8e,{className:"font-mono text-xs",placeholder:t("dynamic_form.vmess.tls_settings.server_name.placeholder"),...e})})]',
    'name:"tls_settings.server_name",render:({field:n})=>Q.jsxs(Gy,{className:"flex-[2]",children:[Q.jsx(Zy,{className:"text-[12px] font-mono text-foreground/80",children:t("dynamic_form.vmess.tls_settings.server_name.label")}),mxMode&&e.watch("network")==="mc1"?xboardMc1SniControl(e,n,t):Q.jsx(Yy,{children:Q.jsx(u8e,{className:"font-mono text-xs",placeholder:t("dynamic_form.vmess.tls_settings.server_name.placeholder"),...n})})]');
if (substr_count($source, 'templateType:e.watch("network")})]') < 1) {
    throw new RuntimeException('Unsupported admin bundle: network settings editor');
}
$position = strpos($source, 'templateType:e.watch("network")})]', strpos($source, 'k4t=({form:e,t:t,mxMode:mxMode})'));
$source = substr_replace($source,
    'templateType:e.watch("network"),mc1Template:mxMode?()=>xboardGenerateMc1Template(e):undefined,mundoRdpTemplate:mxMode?xboardGenerateMundoRdpTemplate:undefined})]',
    $position, strlen('templateType:e.watch("network")})]'));

$transportControl = 'onValueChange:n.onChange,value:n.value,children:[Q.jsx(Czt,{className:"font-mono text-xs",children:Q.jsx(wzt,{placeholder:t("dynamic_form.vmess.network.placeholder")})})';
$source = replaceOnce($source, $transportControl, str_replace('onValueChange:n.onChange', 'onValueChange:mxMode?next=>xboardChangeMxTransport(e,n,next):n.onChange', $transportControl));

$source = replaceOnce($source, 'const {node_installer_url, node_installer_version, ...e}=s.data.server',
    'const {node_installer_url, node_installer_version, node_installer_instance, ...e}=s.data.server');
$source = replaceOnce($source, '  const chinese = i18n.language?.startsWith("zh");', <<<'JS'
  const chinese = i18n.language?.startsWith("zh");
  const xboardInstallerInstanceLabels = {
    "zh-CN": ["节点实例名称", "用于在同一台机器上区分不同面板。小写字母、数字和连字符，最多 32 位。留空使用默认实例。"],
    "en-US": ["Node instance name", "Use a different name for each panel on the same host. Up to 32 lowercase letters, digits or hyphens. Leave blank for the default instance."],
    "ru-RU": ["Имя экземпляра узла", "Используйте разные имена для панелей на одном сервере. До 32 строчных латинских букв, цифр или дефисов. Пустое поле выбирает экземпляр по умолчанию."],
  };
  const instanceCopy = xboardInstallerInstanceLabels[i18n.language] || xboardInstallerInstanceLabels["en-US"];
JS);
$source = replaceOnce($source, '    node_installer_version: current?.node_installer_version ?? "",',
    '    node_installer_version: current?.node_installer_version ?? "",' . "\n" . '    node_installer_instance: current?.node_installer_instance ?? "",');
$source = replaceOnce($source, '        node_installer_version: values.node_installer_version.trim() || null,',
    '        node_installer_version: values.node_installer_version.trim() || null,' . "\n" . '        node_installer_instance: values.node_installer_instance.trim() || null,');
$source = replaceOnce($source, '      field("node_installer_version", "XBOARD_NODE_INSTALLER_VERSION", "text", 128),',
    '      field("node_installer_version", "XBOARD_NODE_INSTALLER_VERSION", "text", 128),' . "\n"
    . '      field("node_installer_instance", instanceCopy[0], "text", 32),' . "\n"
    . '      Q.jsx("p", {className:"text-sm text-muted-foreground", children:instanceCopy[1]}),');

// Use the existing node settings form and its debounced save in the legacy panel.
$source = replaceOnce($source, 'server_ws_enable:uy().nullable(),server_ws_url:cy().nullable()',
    'server_ws_enable:uy().nullable(),server_ws_url:cy().nullable(),expiry_remove_enable:uy(),expiry_grace_seconds:yy().int().nonnegative()');
$source = replaceOnce($source, 'server_ws_enable:!1,server_ws_url:""',
    'server_ws_enable:!1,server_ws_url:"",expiry_remove_enable:!0,expiry_grace_seconds:60');
$expiryAnchor = 'Q.jsx($y,{control:r.control,name:"server_ws_enable",';
$source = replaceOnce($source, $expiryAnchor, <<<'JS'
Q.jsx($y,{control:r.control,name:"expiry_remove_enable",render:({field:t})=>Q.jsxs(Gy,{
  className:"flex flex-row items-center justify-between rounded-lg border p-4",children:[
    Q.jsxs("div",{className:"space-y-0.5",children:[
      Q.jsx(Zy,{className:"text-base",children:"到期用户移除通知"}),
      Q.jsx(Xy,{children:"每分钟检查一次，通知在线 WebSocket 节点移除到期用户。不会删除面板账号。"})
    ]}),
    Q.jsx(Yy,{children:Q.jsx(oZt,{checked:t.value??true,onCheckedChange:t.onChange})})
  ]
})}),
r.watch("expiry_remove_enable")&&Q.jsx($y,{control:r.control,name:"expiry_grace_seconds",render:({field:t})=>Q.jsxs(Gy,{
  children:[
    Q.jsx(Zy,{className:"text-base",children:"到期通知宽限时间（秒）"}),
    Q.jsx(Yy,{children:Q.jsx(u8e,{...t,type:"number",min:0,step:1,value:t.value??"",onChange:e=>t.onChange(e.target.value===""?undefined:Number(e.target.value))})}),
    Q.jsx(Xy,{children:"默认 60 秒。填 0 则在到期后的首次检查时通知，不延长订阅有效期。"}),
    Q.jsx(Qy,{})
  ]
})}),
JS
    . $expiryAnchor);

require_once __DIR__ . '/patch-admin-certificate-pin.php';
$source = patchCertificatePinForm($source);
require_once __DIR__ . '/patch-admin-operations.php';
$source = patchAdminOperations($source);

// Ship the custom element and its scoped CSS with the same two assets as
// the legacy shell. A proxy or separate asset host cannot drop just the pages.
function adminAsset(string $file): string
{
    $content = file_get_contents($file);
    if ($content === false || trim($content) === '') {
        throw new RuntimeException("Missing admin asset: {$file}");
    }
    return $content;
}

function writeAdminAsset(string $file, string $content): void
{
    if (file_put_contents($file, $content) !== strlen($content)) {
        throw new RuntimeException("Cannot write admin asset: {$file}");
    }
}

$public = dirname(__DIR__) . '/public';
$operations = adminAsset($public . '/js/admin-operations.js');
$source = "try {\n" . $operations . "\n} catch (error) { console.error('Xboard admin operations', error); }\n" . $source;
$baseCss = $manifest['index.html']['css'][0] ?? '';
if (str_starts_with($baseCss, 'assets/index-mc1-')) {
    $baseCss = 'assets/index-DiYa-_z_.css';
}
$css = adminAsset($root . '/' . $baseCss) . "\n" . adminAsset($public . '/css/admin-operations.css');
$name = 'assets/index-mc1-' . substr(hash('sha256', $source), 0, 12) . '.js';
$style = 'assets/index-mc1-' . substr(hash('sha256', $css), 0, 12) . '.css';
writeAdminAsset($root . '/' . $name, $source);
writeAdminAsset($root . '/' . $style, $css);
$manifest['index.html']['file'] = $name;
$manifest['index.html']['css'][0] = $style;
writeAdminAsset($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

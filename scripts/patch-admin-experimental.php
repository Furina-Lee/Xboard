<?php

// The legacy React bundle is pinned by the admin submodule. Keep the settings
// control and hash routes inside its router, with the pages in source files.
function patchExperimentalFeatures(string $source): string
{
    $source = replaceOnce($source, 'function sht(){', <<<'JS'
function sht(){
  return Q.jsxs(Q.Fragment,{children:[
    window.settings?.experimental_features === true && Q.jsx("a",{
      className:"text-sm font-medium text-primary whitespace-nowrap",href:"/"+window.settings.secure_path+"/next#/",children:"新版后台"
    }),Q.jsx(XboardLegacyProfile,{})
  ]});
}
function XboardLegacyProfile(){
JS);
    $source = replaceOnce($source, 'const lZt=py({logo:', 'const lZt=py({experimental_features:dy().optional(),logo:');
    $source = replaceOnce($source, 'Q.jsx($y,{control:o.control,name:"stop_register",', <<<'JS'
Q.jsxs("div",{className:"flex items-center justify-between gap-4",children:[
  Q.jsxs("div",{className:"space-y-0.5",children:[
    Q.jsx("label",{htmlFor:"xboard-experimental",className:"text-base font-medium",children:"实验性功能"}),
    Q.jsx("p",{className:"text-sm text-muted-foreground",id:"xboard-experimental-hint",
      children:"开启新版后台、节点监控、VPS 资产、用户时间线、批量管理、经营分析、异常使用分析、到期提醒设置、下单预览与优惠券推荐，并优化订单队列和敏感配置显示。换购折抵规则独立生效。保存后自动刷新。"})
  ]}),
  Q.jsx(oZt,{id:"xboard-experimental","aria-describedby":"xboard-experimental-hint",
    checked:Boolean(o.watch("experimental_features")),disabled:!r?.data?.site||t,
    onCheckedChange:value=>o.setValue("experimental_features",Number(value),{shouldDirty:true})})
]}),Q.jsx($y,{control:o.control,name:"stop_register",
JS);
    // Avoid resending the flag on unrelated edits from an old tab.
    $source = replaceOnce($source, 'await a(t),i.current=e', <<<'JS'
const changed = Boolean(t.experimental_features) !== Boolean(i.current?.experimental_features);
if (!changed) delete t.experimental_features;
const saved = await a(t);
if (saved.data) {
  i.current = {...e};
  if (changed) window.location.reload();
}
JS);
    $source = replaceOnce($source, '{id:"machine-management",title:"nav:machineManagement"', <<<'JS'
...(window.settings?.experimental_features === true ? [
  {id:"server-trend",title:"节点趋势",rawTitle:"节点趋势",label:"",href:"/server/trend",icon:Q.jsx(tf,{size:18})},
  {id:"vps-assets",title:"VPS 资产",rawTitle:"VPS 资产",label:"",href:"/server/vps",icon:Q.jsx(_f,{size:18})},
  {id:"server-alerts",title:"告警中心",rawTitle:"告警中心",label:"",href:"/server/alerts",icon:Q.jsx(vf,{size:18})}
] : []),{id:"machine-management",title:"nav:machineManagement"
JS);
    $source = replaceOnce($source, '{path:"machine",lazy:', <<<'JS'
...(window.settings?.experimental_features === true ? ["trend","vps","alerts"].map(path=>({
  path,Component:()=>Q.jsx(XboardOperationsPage,{path})
})) : []),{path:"machine",lazy:
JS);
    $source = replaceOnce($source, '{id:"ticket-management",title:"nav:ticketManagement"', <<<'JS'
...(window.settings?.experimental_features === true ? [
  {id:"user-operations",title:"用户时间线与批量管理",rawTitle:"用户时间线与批量管理",label:"",href:"/user/operations",icon:Q.jsx(Sf,{size:18})},
  {id:"user-analytics",title:"经营分析",rawTitle:"经营分析",label:"",href:"/user/analytics",icon:Q.jsx(tf,{size:18})},
  {id:"user-risk",title:"异常使用分析",rawTitle:"异常使用分析",label:"",href:"/user/risk",icon:Q.jsx(vf,{size:18})}
] : []),{id:"ticket-management",title:"nav:ticketManagement"
JS);
    $source = replaceOnce($source, '{path:"ticket",lazy:', <<<'JS'
...(window.settings?.experimental_features === true ? ["operations","analytics","risk"].map(path=>({
  path,Component:()=>Q.jsx(XboardOperationsPage,{path})
})) : []),{path:"ticket",lazy:
JS);
    $source = replaceOnce($source, 'Q.jsx(T8t,{label:n("dialog.fields.lastLoginAt"),', <<<'JS'
window.settings?.experimental_features === true && Q.jsx("a",{className:"text-primary underline",href:"#/user/operations?id="+i.id,children:"查看用户时间线 →"}),
Q.jsx(T8t,{label:n("dialog.fields.lastLoginAt"),
JS);
    $source = replaceOnce($source, 'e("subscribe.surplus_enable.description")',
        '"换购时，旧套餐剩余价值最多抵扣优惠后价格的 50%，超出部分不退余额。订阅未到期时，同类套餐不能换成更小的流量额度。"');
    $source = replaceOnce($source, 'Object.entries({user_id:"string",order_id:"string",',
        'Object.entries({user_id:"string",order_id:"string",...(window.settings?.experimental_features === true ? {trade_no:"string"} : {}),');
    $source = replaceOnce($source, 'function y9t(){', <<<'JS'
function y9t(){
const fromTimeline = window.settings?.experimental_features === true
    ? Number(new URLSearchParams(location.hash.split("?")[1]).get("id")) || null : null;
JS);
    $source = replaceOnce($source, '[h,g]=H.useState(null),[p,m]=H.useState(aqt.OPENING),[f,_]=H.useState(!1)',
        '[h,g]=H.useState(fromTimeline),[p,m]=H.useState(aqt.OPENING),[f,_]=H.useState(Boolean(fromTimeline))');
    $source = replaceOnce($source, 'function XboardAdminThemes(){', <<<'JS'
function XboardOperationsPage({path}) {
  return Q.jsxs(eot,{children:[
    Q.jsxs(tot,{className:"flex items-center justify-between",children:[
      Q.jsx(Eut,{}),Q.jsxs("div",{className:"flex items-center space-x-4",children:[Q.jsx(Lut,{}),Q.jsx(sht,{})]})
    ]}),
    Q.jsx(not,{children:window.customElements?.get("xboard-operations")
      ? Q.jsx("xboard-operations",{page:path},path)
      : Q.jsxs("div",{role:"alert",className:"space-y-4",children:[
          Q.jsx("p",{children:"功能页面加载失败，请刷新后台。若仍无法加载，请检查浏览器兼容性和后台静态资源版本。"}),
          Q.jsx(Lf,{type:"button",onClick:()=>window.location.reload(),children:"刷新后台"})
        ]})})
  ]});
}
function XboardAdminThemes(){
JS);
    return replaceOnce($source, 'children:[Q.jsx(uqt,{}),Q.jsx($$t,{})',
        'children:[window.settings?.experimental_features === true&&Q.jsx("xboard-operations",{page:"banner"}),Q.jsx(uqt,{}),Q.jsx($$t,{})');
}

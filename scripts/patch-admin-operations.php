<?php

// Inject the operations pages into the router of the pinned legacy React bundle.
function patchAdminOperations(string $source): string
{
    $source = replaceOnce($source, 'function sht(){', <<<'JS'
function sht(){
  return Q.jsxs(Q.Fragment,{children:[
    Q.jsx("a",{
      className:"text-sm font-medium text-primary whitespace-nowrap",href:"/"+window.settings.secure_path+"/next#/",children:"新版后台"
    }),Q.jsx(XboardLegacyProfile,{})
  ]});
}
function XboardLegacyProfile(){
JS);
    $source = replaceOnce($source, '{id:"machine-management",title:"nav:machineManagement"', <<<'JS'
  {id:"server-trend",title:"节点趋势",rawTitle:"节点趋势",label:"",href:"/server/trend",icon:Q.jsx(tf,{size:18})},
  {id:"vps-assets",title:"VPS 资产",rawTitle:"VPS 资产",label:"",href:"/server/vps",icon:Q.jsx(_f,{size:18})},
  {id:"server-alerts",title:"告警中心",rawTitle:"告警中心",label:"",href:"/server/alerts",icon:Q.jsx(vf,{size:18})},
  {id:"machine-management",title:"nav:machineManagement"
JS);
    $source = replaceOnce($source, '{path:"machine",lazy:', <<<'JS'
...["trend","vps","alerts"].map(path=>({
  path,Component:()=>Q.jsx(XboardOperationsPage,{path})
})),{path:"machine",lazy:
JS);
    $source = replaceOnce($source, '{id:"ticket-management",title:"nav:ticketManagement"', <<<'JS'
  {id:"user-operations",title:"用户时间线与批量管理",rawTitle:"用户时间线与批量管理",label:"",href:"/user/operations",icon:Q.jsx(Sf,{size:18})},
  {id:"user-analytics",title:"经营分析",rawTitle:"经营分析",label:"",href:"/user/analytics",icon:Q.jsx(tf,{size:18})},
  {id:"user-risk",title:"异常使用分析",rawTitle:"异常使用分析",label:"",href:"/user/risk",icon:Q.jsx(vf,{size:18})},
  {id:"ticket-management",title:"nav:ticketManagement"
JS);
    $source = replaceOnce($source, '{path:"ticket",lazy:', <<<'JS'
...["operations","analytics","risk"].map(path=>({
  path,Component:()=>Q.jsx(XboardOperationsPage,{path})
})),{path:"ticket",lazy:
JS);
    $source = replaceOnce($source, 'Q.jsx(T8t,{label:n("dialog.fields.lastLoginAt"),', <<<'JS'
Q.jsx("a",{className:"text-primary underline",href:"#/user/operations?id="+i.id,children:"查看用户时间线 →"}),
Q.jsx(T8t,{label:n("dialog.fields.lastLoginAt"),
JS);
    $source = replaceOnce($source, 'e("subscribe.surplus_enable.description")',
        '"换购时，旧套餐剩余价值最多抵扣优惠后价格的 50%，超出部分不退余额。订阅未到期时，同类套餐不能换成更小的流量额度。"');
    $source = replaceOnce($source, 'Object.entries({user_id:"string",order_id:"string",',
        'Object.entries({user_id:"string",order_id:"string",trade_no:"string",');
    $source = replaceOnce($source, 'function y9t(){', <<<'JS'
function y9t(){
const fromTimeline = Number(new URLSearchParams(location.hash.split("?")[1]).get("id")) || null;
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
        'children:[Q.jsx("xboard-operations",{page:"banner"}),Q.jsx(uqt,{}),Q.jsx($$t,{})');
}

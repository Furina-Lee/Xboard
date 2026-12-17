<?php

// The legacy React bundle is pinned by the admin submodule. Keep the settings
// control and hash routes inside its router, with the pages in source files.
function patchExperimentalFeatures(string $source): string
{
    $source = replaceOnce($source, 'const lZt=py({logo:', 'const lZt=py({experimental_features:dy().optional(),logo:');
    $source = replaceOnce($source, 'Q.jsx($y,{control:o.control,name:"stop_register",', <<<'JS'
Q.jsxs("div",{className:"flex items-center justify-between gap-4",children:[
  Q.jsxs("div",{className:"space-y-0.5",children:[
    Q.jsx("label",{htmlFor:"xboard-experimental",className:"text-base font-medium",children:"实验性功能"}),
    Q.jsx("p",{className:"text-sm text-muted-foreground",id:"xboard-experimental-hint",
      children:"开启节点趋势、掉线与恢复通知、VPS 资产、告警中心、订单队列优化和敏感配置脱敏。保存后自动刷新。关闭后保留已有资产和历史记录。"})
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
    $source = replaceOnce($source, 'function XboardAdminThemes(){', <<<'JS'
function XboardOperationsPage({path}) {
  return Q.jsxs(eot,{children:[
    Q.jsxs(tot,{className:"flex items-center justify-between",children:[
      Q.jsx(Eut,{}),Q.jsxs("div",{className:"flex items-center space-x-4",children:[Q.jsx(Lut,{}),Q.jsx(sht,{})]})
    ]}),
    Q.jsx(not,{children:Q.jsx("xboard-operations",{page:path},path)})
  ]});
}
function XboardAdminThemes(){
JS);
    return replaceOnce($source, 'children:[Q.jsx(uqt,{}),Q.jsx($$t,{})',
        'children:[window.settings?.experimental_features === true&&Q.jsx("xboard-operations",{page:"banner"}),Q.jsx(uqt,{}),Q.jsx($$t,{})');
}

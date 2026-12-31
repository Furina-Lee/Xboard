import {u as usePaymentSession} from "./session-B1aGeDh3.js?v=0b1ce07d9dd2";
import {v as watchTrade} from "./index-DaX8qLrE.js?v=0b1ce07d9dd2";
import{handlingFee as paymentFee}from"./CheckoutAmounts.js?v=0b1ce07d9dd2";import{b as V,u as T}from"./vue-router-ChLwtTDG.js?v=0b1ce07d9dd2";import{Q as q}from"./browser-BeMEBtOm.js?v=0b1ce07d9dd2";import{_ as S}from"./BaseModal.vue_vue_type_script_setup_true_lang-mBX16sMK.js?v=0b1ce07d9dd2";import{c as E,d as A,o as F,G,a as r,b as t,u as n,e as i,m as g,t as o,F as M,r as Q,l as R,w,g as p,h as x,D as k,j as d,n as B}from"./index-DaX8qLrE.js?v=0b1ce07d9dd2";import{u as j}from"./ui-DORHdVle.js?v=0b1ce07d9dd2";import{a as f,f as H}from"./format-C2VUhkBf.js?v=0b1ce07d9dd2";import{p as K}from"./index-u8dOoKxG.js?v=0b1ce07d9dd2";import{A as O}from"./arrow-left-DNiC38vr.js?v=0b1ce07d9dd2";import{P as J}from"./package-BDS-fYQP.js?v=0b1ce07d9dd2";import{R as W}from"./receipt-text-DiiYigNG.js?v=0b1ce07d9dd2";import{C as X}from"./check-BPBePuD2.js?v=0b1ce07d9dd2";import{C as Y}from"./clock-3-C36Cq2hn.js?v=0b1ce07d9dd2";import{C as Z}from"./circle-check-CC4e-ehu.js?v=0b1ce07d9dd2";import{_ as tt}from"./_plugin-vue_export-helper-DlAUqK2U.js?v=0b1ce07d9dd2";const st=E("credit-card",[["rect",{width:"20",height:"14",x:"2",y:"5",rx:"2",key:"ynyp8z"}],["line",{x1:"2",x2:"22",y1:"10",y2:"10",key:"1b3vmo"}]]);const lt=E("shield-check",[["path",{d:"M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z",key:"oel41y"}],["path",{d:"m9 12 2 2 4-4",key:"dzmm74"}]]),et={class:"page-heading"},nt={key:0,class:"payment-grid"},at={class:"payment-left"},ot={class:"card card-padding"},it={class:"card-header"},rt={class:"card-title-group"},dt={class:"icon-tile blue"},ut={class:"info-list"},pt={class:"card card-padding"},vt={class:"card-header"},ct={class:"card-title-group"},mt={class:"icon-tile"},ft={class:"info-list"},yt={class:"mono"},_t={class:"card card-padding payment-panel"},gt={class:"card-header"},kt={class:"card-title-group"},Ct={class:"icon-tile green"},bt={class:"method-list"},zt=["onClick"],ht=["src","alt","onError"],wt={key:0},xt={key:1},Pt={class:"payment-total"},$t={key:0},It={class:"grand-total"},St=["disabled"],Mt={class:"safe-payment"},Rt={class:"qr-payment"},Bt=["src"],Et={class:"payment-success"},Nt=A({__name:"PaymentPage",setup(Dt){const N=T(),y=V(),v=j(),e=p(null),C=p([]),c=p(null),_=p(!1),m=p(""),P=p(!1);let u;const b=p({}),z=x(()=>C.value.find(a=>a.id===c.value)),h=x(()=>{
  const order=e.value;
  if (order && [1,3,4].includes(order.status)) return Number(order.handling_amount || 0);
  return paymentFee(order?.total_amount || 0,z.value);
}),D=x(()=>Number(e.value?.total_amount||0)+h.value);
const session=usePaymentSession(), loadError=p(""), redirect=p("");
let generation=0;
function stopPoll() {
  clearTimeout(u);
  u=undefined;
}
async function loadOrder(previousMethod) {
  const seq=++generation, trade=String(N.params.tradeNo||"");
  stopPoll();
  loadError.value="";
  redirect.value="";
  e.value=null;
  C.value=[];
  c.value=null;
  m.value="";
  P.value=false;
  _.value=false;
  if (!trade) return;
  try {
    const order=await k.orderDetail(trade);
    if (seq!==generation) return;
    if (!order || String(order.trade_no)!==trade || order.total_amount==null || !Number.isSafeInteger(Number(order.total_amount)) || Number(order.total_amount)<0 || ![0,1,2,3,4].includes(Number(order.status))) throw Error("订单数据不完整，请重试。");
    const methods=order.total_amount>0 && Number(order.status)===0 ? await k.paymentMethods().catch(()=>[]) : [];
    if (seq!==generation) return;
    e.value={...order,total_amount:Number(order.total_amount),status:Number(order.status)};
    C.value=Array.isArray(methods) ? methods.filter(item=>item && Number(item.id)>0 &&
      typeof item.name==="string" && paymentFee(e.value.total_amount,item)!==null) : [];
    const preferred=window.settings?.user_theme==="Achen"?null:C.value.find(item=>String(item.id)===N.query.method);
    c.value=C.value.find(item=>item.id===previousMethod)?.id??preferred?.id??C.value[0]?.id??null;
    if (e.value.status===1) poll(seq);
  } catch (err) {
    if (seq===generation) loadError.value=err.message||"订单加载失败，请重试。";
  }
}
watchTrade(()=>N.params.tradeNo,loadOrder,{immediate:true});
G(()=>{++generation;stopPoll()});
async function L(){
  const order=e.value, seq=generation;
  if (!order||order.status!==0||_.value||P.value) return;
  if (order.total_amount>0&&!c.value) return v.toast("请选择支付方式","error");
  _.value=true;
  try {
    const result=await k.checkout(order.trade_no,c.value,D.value);
    if (seq!==generation || order.status!==0) return;
    order.handling_amount=h.value;
    if (result.type===-1 && result.data===true) return success();
    if ([0,1].includes(result.type) && (typeof result.data!=="string" || !result.data.trim())) throw Error("支付信息为空，请重试。");
    if (result.type===0) {
      const image=await q.toDataURL(String(result.data),{width:260,margin:1});
      if (seq!==generation || order.status!==0) return;
      m.value=image;
      poll(seq);
    } else if (result.type===1) {
      const url = result.data.trim();
      if (!/^(?:https?|weixin|alipays|mqqapi):\/\//i.test(url)) throw Error("支付链接无效，请切换支付方式。");
      redirect.value=url;
      poll(seq);
      try { window.open(url,"_blank","noopener,noreferrer"); } catch { /* The link stays available below. */ }
      v.toast("若未自动跳转，请点击继续支付。","info");
    } else v.toast("该支付方式需要额外验证，请按页面提示完成","info");
  } catch (err) {
    if (seq===generation) {
      v.toast(err.message,"error");
      if (err.status===409) await loadOrder(c.value);
    }
  } finally {
    if (seq===generation) _.value=false;
  }
}
function poll(seq) {
  if (u || seq!==generation || P.value) return;
  u=setTimeout(async()=>{
    let status;
    try { status=Number(await k.orderStatus(e.value.trade_no)); }
    catch { /* Temporary connection errors must not stop an outstanding order. */ }
    if (seq!==generation || P.value) return;
    u=undefined;
    if (status===3) return success();
    if (status===2 || status===4) {
      e.value.status=status;
      redirect.value="";
      C.value=[];
      m.value="";
      v.toast(status===2?"订单已取消":"订单已折抵","info");
      return;
    }
    if (status===1) {
      e.value.status=1;
      C.value=[];
      m.value=redirect.value="";
    }
    poll(seq);
  },2500);
}
function success() {
  if (P.value) return;
  stopPoll();
  e.value.status=3;
  redirect.value="";
  C.value=[];
  m.value="";
  P.value=true;
  v.toast("支付成功，订阅已开通");
  session.refresh().catch(()=>v.toast("支付已完成，订阅刷新失败，请刷新页面查看。","error"));
}
return(a,s)=>(d(),r("section",null,[t("div",et,[t("div",null,[t("button",{class:"back-link",onClick:s[0]||(s[0]=l=>n(y).push("/shop?tab=orders"))},[i(n(O),{size:17}),s[5]||(s[5]=g("返回订单",-1))]),s[6]||(s[6]=t("span",{class:"eyebrow"},"SECURE CHECKOUT",-1)),s[7]||(s[7]=t("h1",null,"完成支付",-1)),s[8]||(s[8]=t("p",null,"核对订单信息并选择支付方式。",-1))])]),loadError.value?(d(),r("div",{key:"loadError",class:"card card-padding",role:"alert"},[t("p",null,o(loadError.value),1),t("button",{class:"button secondary",onClick:loadOrder},"重新加载")])):e.value?(d(),r("div",nt,[t("div",at,[t("article",ot,[t("div",it,[t("div",rt,[t("span",dt,[i(n(J),{size:21})]),s[9]||(s[9]=t("div",null,[t("h2",null,"商品信息"),t("p",null,"你即将购买的服务")],-1))])]),t("dl",ut,[t("div",null,[s[10]||(s[10]=t("dt",null,"产品名称",-1)),t("dd",null,o(e.value.plan?.name),1)]),t("div",null,[s[11]||(s[11]=t("dt",null,"类型 / 周期",-1)),t("dd",null,o(n(K)[e.value.period]),1)]),t("div",null,[s[12]||(s[12]=t("dt",null,"产品流量",-1)),t("dd",null,o(e.value.plan?`${e.value.plan.transfer_enable} GB`:"—"),1)])])]),t("article",pt,[t("div",vt,[t("div",ct,[t("span",mt,[i(n(W),{size:21})]),s[13]||(s[13]=t("div",null,[t("h2",null,"订单信息"),t("p",null,"请保存你的订单号")],-1))])]),t("dl",ft,[t("div",null,[s[14]||(s[14]=t("dt",null,"订单号",-1)),t("dd",yt,o(e.value.trade_no),1)]),t("div",null,[s[15]||(s[15]=t("dt",null,"订单金额",-1)),t("dd",null,o(n(f)(e.value.total_amount)),1)]),t("div",null,[s[16]||(s[16]=t("dt",null,"创建时间",-1)),t("dd",null,o(n(H)(e.value.created_at,!0)),1)])])])]),t("aside",_t,[t("div",gt,[t("div",kt,[t("span",Ct,[i(n(st),{size:21})]),s[17]||(s[17]=t("div",null,[t("h2",null,"支付方式"),t("p",null,"由站点安全提供")],-1))])]),t("div",bt,[C.value.length?R("",!0):(d(),r("p",{key:"state"},e.value.status!==0?({1:"开通中",2:"订单已取消",3:"订单已完成",4:"订单已折抵"}[e.value.status]||"订单无法支付"):e.value.total_amount>0?"暂无可用的支付方式，请刷新或联系站点客服。":"无需外部支付，不收手续费。",1)),(!C.value.length && e.value.status===0 && e.value.total_amount>0) ? (d(),r("button",{key:"reload",class:"button secondary",onClick:loadOrder},"重新加载支付方式")) : R("",!0),(d(!0),r(M,null,Q(C.value,l=>(d(),r("button",{key:l.id,class:B({active:c.value===l.id}),disabled:_.value,onClick:()=>{if(c.value!==l.id){redirect.value="";c.value=l.id}}},[t("span",{class:B(["payment-logo",{"has-image":l.icon&&!b.value[l.id]}])},[l.icon&&!b.value[l.id]?(d(),r("img",{key:0,src:l.icon,alt:l.name,loading:"lazy",onError:U=>b.value[l.id]=!0},null,40,ht)):(d(),r(M,{key:1},[g(o(l.name.slice(0,1)),1)],64))],2),t("div",null,[t("strong",null,o(l.name),1),Number(l.handling_fee_fixed)||Number(l.handling_fee_percent)?(d(),r("small",wt,"手续费 "+o(Number(l.handling_fee_percent||0))+"% + "+o(n(f)(Number(l.handling_fee_fixed||0))),1)):(d(),r("small",xt,"免手续费"))]),t("i",null,[i(n(X),{size:15})])],10,[...zt,"disabled"]))),128))]),t("div",Pt,[t("div",null,[s[18]||(s[18]=t("span",null,"订单金额",-1)),t("strong",null,o(n(f)(e.value.total_amount)),1)]),h.value?(d(),r("div",$t,[s[19]||(s[19]=t("span",null,"支付手续费",-1)),t("strong",null,o(n(f)(h.value)),1)])):R("",!0),t("div",It,[s[20]||(s[20]=t("span",null,"应付总额",-1)),t("strong",null,o(n(f)(D.value)),1)])]),redirect.value && e.value.status===0 ? (d(),r("a",{key:"continue",class:"button primary pay-button",href:redirect.value,target:"_blank",rel:"noopener noreferrer"},"继续支付",8,["href"])) : (d(),r("button",{key:"pay",class:"button primary pay-button",disabled:_.value||e.value.status!==0||e.value.total_amount>0&&!c.value,onClick:L},o(_.value?"正在发起支付…":e.value.status===0?e.value.total_amount>0?"立即支付":"确认开通":"订单无法支付"),9,St)),t("p",Mt,[i(n(lt),{size:14}),s[21]||(s[21]=g("支付过程由加密连接保护",-1))])])])):R("",!0),i(S,{open:!!m.value,title:"扫码完成支付",size:"small",onClose:s[1]||(s[1]=l=>m.value="")},{default:w(()=>[t("div",Rt,[t("img",{src:m.value,alt:"支付二维码"},null,8,Bt),s[23]||(s[23]=t("h3",null,"请使用所选支付应用扫码",-1)),t("p",null,[i(n(Y),{size:14}),s[22]||(s[22]=g("正在等待支付结果，请勿关闭此窗口",-1))])])]),_:1},8,["open"]),i(S,{open:P.value,size:"small",onClose:s[4]||(s[4]=l=>n(y).push("/dashboard"))},{footer:w(()=>[t("button",{class:"button secondary",onClick:s[2]||(s[2]=l=>n(y).push("/shop?tab=orders"))},"查看订单"),t("button",{class:"button primary",onClick:s[3]||(s[3]=l=>n(y).push("/dashboard"))},"返回仪表盘")]),default:w(()=>[t("div",Et,[t("span",null,[i(n(Z),{size:34})]),s[24]||(s[24]=t("h2",null,"支付成功",-1)),s[25]||(s[25]=t("p",null,"套餐已成功开通，最新订阅信息已经准备好了。",-1))])]),_:1},8,["open"])]))}}),Wt=tt(Nt,[["__scopeId","data-v-6d8b01c3"]]);export{Wt as default};

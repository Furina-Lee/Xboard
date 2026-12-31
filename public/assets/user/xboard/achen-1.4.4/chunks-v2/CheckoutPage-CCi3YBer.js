import {v as watchPlan} from "./index-DaX8qLrE.js?v=0b1ce07d9dd2";
import{c as B,d as S,o as E,a as i,b as e,u as t,e as r,m as p,t as n,F as w,r as x,A as $,B as H,l as L,g as v,h as C,D as z,j as u,n as I}from"./index-DaX8qLrE.js?v=0b1ce07d9dd2";import{b as O,u as R}from"./vue-router-ChLwtTDG.js?v=0b1ce07d9dd2";import{u as j}from"./ui-DORHdVle.js?v=0b1ce07d9dd2";import{a as k}from"./format-C2VUhkBf.js?v=0b1ce07d9dd2";import{r as q}from"./richText-CVMzBGou.js?v=0b1ce07d9dd2";import{p as M}from"./index-u8dOoKxG.js?v=0b1ce07d9dd2";import{A as F}from"./arrow-left-DNiC38vr.js?v=0b1ce07d9dd2";import{P as U}from"./package-BDS-fYQP.js?v=0b1ce07d9dd2";import{C as g}from"./check-BPBePuD2.js?v=0b1ce07d9dd2";import{S as Z}from"./shopping-bag-BuRTP8vE.js?v=0b1ce07d9dd2";import{C as G}from"./circle-question-mark-CercBFE8.js?v=0b1ce07d9dd2";import{_ as Q}from"./_plugin-vue_export-helper-DlAUqK2U.js?v=0b1ce07d9dd2";const J=B("badge-check",[["path",{d:"M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76Z",key:"3c2336"}],["path",{d:"m9 12 2 2 4-4",key:"dzmm74"}]]);const K=B("ticket-percent",[["path",{d:"M2 9a3 3 0 1 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 1 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z",key:"1l48ns"}],["path",{d:"M9 9h.01",key:"1q5me6"}],["path",{d:"m15 9-6 6",key:"1uzhvr"}],["path",{d:"M15 15h.01",key:"lqbp3k"}]]),W={class:"page-heading checkout-heading"},X={key:0,class:"purchase-grid"},Y={class:"purchase-left"},ee={class:"card card-padding product-card"},se={class:"card-header"},te={class:"card-title-group"},ae={class:"icon-tile blue"},le=["innerHTML"],oe={class:"product-facts"},ne={class:"card card-padding"},re={class:"card-header"},ie={class:"card-title-group"},ue={class:"icon-tile"},de={class:"period-grid"},ce=["onClick"],pe={class:"period-tip"},ve={class:"card card-padding order-summary"},me={class:"card-header"},_e={class:"card-title-group"},fe={class:"icon-tile orange"},he={class:"field"},ke={class:"input-row"},ge={key:0,class:"coupon-success"},ye={class:"summary-list"},be={key:0},Ce={class:"text-green"},ze={class:"summary-total"},Me=["disabled"],Ne={key:1,class:"card empty-state"},we=S({__name:"CheckoutPage",setup(xe){const P=R(),N=O(),f=j(),a=v(null),d=v("month_price"),m=v(""),c=v(0),_=v(!1),h=v(!1),T=Object.keys(M),y=C(()=>T.filter(l=>a.value?.[l]!=null)),b=C(()=>Number(a.value?.[d.value]||0)),V=C(()=>Math.max(0,b.value-c.value));
let couponVersion = 0, planVersion = 0;
const planError = v(""), checking = v(false);
function clearCoupon() {
  couponVersion++;
  _.value = false;
  c.value = 0;
  checking.value = false;
}
async function loadPlan([id, period]) {
  const seq = ++planVersion;
  if (!id) return;
  clearCoupon();
  a.value = null;
  planError.value = "";
  try {
    const data = await z.plans(Number(id));
    if (seq !== planVersion) return;
    const plan = Array.isArray(data) ? data[0] : data;
    if (!plan || Number(plan.id) !== Number(id)) throw Error("未找到套餐。");
    const options = T.filter(key => plan[key] != null);
    if (!options.length) throw Error("该套餐暂时没有可购买的周期。");
    a.value = plan;
    d.value = options.includes(period) ? period : options[0];
  } catch (err) {
    if (seq === planVersion) planError.value = err.message || "读取套餐失败，请刷新重试。";
  }
}
watchPlan(() => [P.params.planId, P.query.period], loadPlan, {immediate:true});
async function A() {
  const code = m.value.trim();
  if (!code || !a.value) return f.toast("请输入优惠券代码", "error");
  if (checking.value || h.value) return;
  clearCoupon();
  checking.value = true;
  const seq = couponVersion;
  try {
    const coupon = await z.checkCoupon(code, a.value.id, d.value);
    if (seq !== couponVersion) return;
    const amount = Number(coupon.type) === 1 ? Number(coupon.value) : Math.round(b.value * Number(coupon.value) / 100);
    if (!Number.isFinite(amount)) throw Error("无法读取优惠券金额");
    c.value = Math.min(b.value, Math.max(0, amount));
    _.value = true;
    f.toast("优惠券验证成功");
  } catch (err) {
    if (seq === couponVersion) f.toast(err.message,"error");
  } finally {
    if (seq === couponVersion) checking.value = false;
  }
}
async function D() {
  if (!a.value || h.value || checking.value) return;
  const seq = planVersion;
  h.value = true;
  try {
    const trade = await z.orderRequest('save', {
      plan_id:a.value.id, period:d.value, coupon_code:_.value ? m.value.trim() : undefined,
      expected_subtotal:V.value
    });
    if (typeof trade !== "string" || !trade.trim()) throw Error("订单号为空，请核对订单列表。");
    if (seq === planVersion) await N.push({name:"payment",params:{tradeNo:trade}});
  } catch (err) {
    if (seq === planVersion) {
      f.toast(err.message,"error");
      if (err.status === 409) await loadPlan([a.value.id, d.value]);
    }
  } finally { h.value = false; }
}
return(l,s)=>(u(),i("section",null,[e("div",W,[e("div",null,[e("button",{class:"back-link",onClick:s[0]||(s[0]=o=>t(N).back())},[r(t(F),{size:17}),s[2]||(s[2]=p("返回购物中心",-1))]),s[3]||(s[3]=e("h1",null,"确认购买",-1)),s[4]||(s[4]=e("p",null,"选择付费周期并核对订单明细。",-1))])]),a.value?(u(),i("div",X,[e("div",Y,[e("article",ee,[e("div",se,[e("div",te,[e("span",ae,[r(t(U),{size:21})]),e("div",null,[s[5]||(s[5]=e("span",{class:"eyebrow"},"SELECTED PLAN",-1)),e("h2",null,n(a.value.name),1)])]),(u(!0),i(w,null,x(a.value.tags,o=>(u(),i("span",{key:o,class:"tag"},n(o),1))),128))]),e("div",{class:"rich-content",innerHTML:t(q)(a.value.content)},null,8,le),e("div",oe,[e("span",null,[r(t(g),{size:16}),p(n(a.value.transfer_enable)+" GB 流量",1)]),e("span",null,[r(t(g),{size:16}),p(n(a.value.device_limit||"不限")+" 台设备",1)]),e("span",null,[r(t(g),{size:16}),p(n(a.value.speed_limit?`${a.value.speed_limit} Mbps`:"不限速"),1)])])]),e("article",ne,[e("div",re,[e("div",ie,[e("span",ue,[r(t(Z),{size:21})]),s[6]||(s[6]=e("div",null,[e("h2",null,"付费周期"),e("p",null,"选择最适合你的购买方式")],-1))])]),e("div",de,[(u(!0),i(w,null,x(y.value,o=>(u(),i("button",{key:o,class:I({active:d.value===o}),onClick:Le=>{if(!h.value){d.value=o;clearCoupon()}}},[e("span",null,n(t(M)[o]),1),e("strong",null,n(t(k)(Number(a.value[o]))),1),e("i",null,[r(t(J),{size:17})])],10,ce))),128))]),e("p",pe,[r(t(G),{size:14}),s[7]||(s[7]=p("续费会在当前套餐有效期基础上叠加。",-1))])])]),e("aside",ve,[e("div",me,[e("div",_e,[e("span",fe,[r(t(K),{size:21})]),s[8]||(s[8]=e("div",null,[e("h2",null,"价格明细"),e("p",null,"安全、透明地完成下单")],-1))])]),e("div",he,[s[10]||(s[10]=e("label",null,"优惠券",-1)),e("div",ke,[$(e("input",{"onUpdate:modelValue":s[1]||(s[1]=o=>{m.value=o;clearCoupon()}),class:"input",placeholder:"输入优惠券代码"},null,512),[[H,m.value]]),e("button",{class:"button secondary",onClick:A},"验证")]),_.value?(u(),i("span",ge,[r(t(g),{size:13}),s[9]||(s[9]=p("已应用优惠券",-1))])):L("",!0)]),s[16]||(s[16]=e("div",{class:"hairline"},null,-1)),e("dl",ye,[e("div",null,[s[11]||(s[11]=e("dt",null,"订单总额",-1)),e("dd",null,n(t(k)(b.value)),1)]),e("div",null,[s[12]||(s[12]=e("dt",null,"已选套餐",-1)),e("dd",null,n(a.value.name),1)]),e("div",null,[s[13]||(s[13]=e("dt",null,"付费周期",-1)),e("dd",null,n(t(M)[d.value]),1)]),c.value?(u(),i("div",be,[s[14]||(s[14]=e("dt",null,"优惠折扣",-1)),e("dd",Ce,"-"+n(t(k)(c.value)),1)])):L("",!0)]),e("div",ze,[s[15]||(s[15]=e("span",null,"套餐小计",-1)),e("strong",null,n(t(k)(V.value)),1)]),e("button",{class:"button primary order-button",disabled:h.value||checking.value,onClick:D},n(h.value?"正在创建订单…":"下单并继续"),9,Me),s[17]||(s[17]=e("p",{class:"secure-note"},"下单时还会计算会员优惠、旧套餐折抵和余额抵扣。请在支付页确认实际应付金额。",-1))])])):(u(),i("div",Ne,[e("span",null,planError.value||"正在加载套餐…",1)]))]))}}),Re=Q(we,[["__scopeId","data-v-e6649e06"]]);export{Re as default};

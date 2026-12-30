import {createCaptcha} from "../Captcha.js?v=6fde4e5bf099";
import {v as watchForm,G as leaveForm} from "./index-DaX8qLrE.js?v=6fde4e5bf099";
import{c as U,d as P,g as i,o as j,a as m,b as e,t as u,u as l,e as k,m as z,n as V,z as D,A as g,B as _,l as C,C as I,f as A,h as E,D as y,j as d}from"./index-DaX8qLrE.js?v=6fde4e5bf099";import{u as R,b as T}from"./vue-router-ChLwtTDG.js?v=6fde4e5bf099";import{u as K}from"./session-B1aGeDh3.js?v=6fde4e5bf099";import{u as L}from"./ui-DORHdVle.js?v=6fde4e5bf099";import{M as O,K as F}from"./mail-t578ZJ1g.js?v=6fde4e5bf099";import{E as H}from"./eye-Cma0bC6N.js?v=6fde4e5bf099";import{A as G}from"./arrow-right-wrXav4SR.js?v=6fde4e5bf099";import{_ as J}from"./_plugin-vue_export-helper-DlAUqK2U.js?v=6fde4e5bf099";const Q=U("eye-off",[["path",{d:"M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49",key:"ct8e1f"}],["path",{d:"M14.084 14.158a3 3 0 0 1-4.242-4.242",key:"151rxh"}],["path",{d:"M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143",key:"13bj9a"}],["path",{d:"m2 2 20 20",key:"1ooewy"}]]);const W=U("sparkles",[["path",{d:"M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z",key:"1s2grr"}],["path",{d:"M20 2v4",key:"1rf3ol"}],["path",{d:"M22 4h-4",key:"gwowj6"}],["circle",{cx:"4",cy:"20",r:"2",key:"6kqj1y"}]]),X={class:"auth-layout"},Y={class:"auth-story"},Z={class:"auth-brand"},ee={class:"story-copy"},te={class:"story-symbol"},ae={class:"auth-panel-wrap"},se={class:"auth-panel card"},le={class:"auth-heading"},oe={class:"segmented auth-tabs"},ie={class:"field"},ne={class:"input-with-icon"},re={key:0,class:"field"},ue={class:"input-row"},de=["disabled"],ve={key:1,class:"field"},pe={class:"field"},ce={class:"input-with-icon"},me=["type"],fe={key:2,class:"field"},ge=["disabled"],ye=P({__name:"AuthPage",setup(be){const b=R(),M=T(),v=K(),n=L(),a=i("login"),r=i(""),p=i(""),x=i(""),w=i(""),S=i(String(b.query.code||"")),h=i(!1),c=i(!1),f=i(0),N=E(()=>a.value==="login"?"欢迎回来":a.value==="register"?"创建你的账户":"重设密码"),$=E(()=>a.value==="login"?"登录后继续管理你的订阅与服务。":a.value==="register"?"几秒钟完成注册，开始畅游网络。":"验证邮箱后设置一个新的登录密码。");j(async()=>{const o=String(b.query.verify||"");if(o){c.value=!0;try{const t=await y.tokenLogin(o);t.data&&await v.authenticate(t.data),await M.replace(String(b.query.redirect||"/dashboard"))}catch(t){n.toast(t.message,"error")}finally{c.value=!1}}});const verification=createCaptcha({ config:v.guestConfig, mode:a, h:k, ref:i, watch:watchForm, onBeforeUnmount:leaveForm });
const sending=i(false);
const signupClosed=E(()=>Number(v.guestConfig.stop_register)===1);
const terms=E(()=>{
  const href=String(v.guestConfig.tos_url||"").trim();
  return /^https?:\/\/\S+$/i.test(href) ? href : "";
});
let countdown;
watchForm(()=>[b.path,b.query.code,signupClosed.value],([path,code,closed])=>{
  if (!closed && (path==="/register" || (path==="/login"&&code))) a.value="register";
  else if (path==="/forget" || path==="/forgot") a.value="forget";
  else a.value="login";
  S.value=String(code||"");
},{immediate:true});
leaveForm(()=>window.clearInterval(countdown));
async function q(){
  if(c.value || sending.value) return;
  if(!r.value.trim()||p.value.length<8) return n.toast("请输入有效邮箱与至少 8 位密码","error");
  if(a.value!=="login"&&p.value!==x.value) return n.toast("两次输入的密码不一致","error");
  const mode=a.value, fields={email:r.value.trim(),password:p.value};
  if(mode==="register" && Number(v.guestConfig.is_invite_force)===1 && !S.value.trim()) return n.toast("请输入邀请码","error");
  if((mode==="forget"||mode==="register"&&Number(v.guestConfig.is_email_verify)===1) && !w.value.trim()) return n.toast("请输入邮箱验证码","error");
  c.value=true;
  let consumed=false;
  try{
    if(mode==="login"){
      await v.authenticate(await y.login(fields.email,fields.password));
      await M.replace(String(b.query.redirect||"/dashboard"));
    }else if(mode==="register"){
      const verified=await verification.verify("register");
      if(a.value!==mode) return;
      consumed=true;
      const account=await y.register({...fields,email_code:w.value.trim(),invite_code:S.value.trim(),...verified});
      await v.authenticate(account);
      await M.replace("/dashboard");
    }else{
      await y.forget({...fields,email_code:w.value.trim()});
      n.toast("密码已重设，请使用新密码登录");
      a.value="login";
      w.value=p.value=x.value="";
      await M.replace("/login");
    }
  }catch(o){
    n.toast(o.message,"error");
  }finally{
    if(consumed) verification.reset();
    c.value=false;
  }
}
async function B(){
  if(c.value||sending.value||f.value>0) return;
  const email=r.value.trim();
  if(!email) return n.toast("请先填写邮箱地址","error");
  sending.value=true;
  let consumed=false;
  try{
    const verified=await verification.verify("send_email");
    if(email!==r.value.trim() || a.value==="login") return;
    consumed=true;
    await y.sendEmailCode(email,verified);
    f.value=60;
    countdown=window.setInterval(()=>{if(--f.value<=0) window.clearInterval(countdown)},1000);
    n.toast("验证码已发送");
  }catch(o){
    n.toast(o.message,"error");
  }finally{
    if(consumed) verification.reset();
    sending.value=false;
  }
}
return(o,t)=>(d(),m("main",X,[e("section",Y,[e("div",Z,[t[10]||(t[10]=e("span",{class:"brand-logo brand-mark"},window.settings?.user_theme==="Achen"?"A":"M",-1)),e("strong",null,u(l(v).siteTitle),1)]),e("div",ee,[e("span",te,[k(l(W),{size:24})]),t[11]||(t[11]=e("h1",null,[z("连接世界，"),e("br"),z("从此更简单。")],-1)),e("p",null,u(l(v).guestConfig.app_description||"一站式管理订阅、流量和每一次连接。"),1)]),t[12]||(t[12]=e("div",{class:"story-foot"},[e("span",null,"Privacy first"),e("span",null,"Fast by design"),e("span",null,"Everywhere")],-1))]),e("section",ae,[e("div",se,[e("div",le,[t[13]||(t[13]=e("span",{class:"eyebrow"},window.settings?.user_theme==="Achen"?"ACHEN ACCOUNT":"MIRA ACCOUNT",-1)),e("h2",null,u(N.value),1),e("p",null,u(signupClosed.value&&a.value==="login"?"本站暂时关闭注册，已有账户仍可登录。":$.value),1)]),signupClosed.value?C("",!0):e("div",oe,[e("button",{class:V({active:a.value==="login"}),onClick:t[0]||(t[0]=s=>a.value="login")},"登录",2),e("button",{class:V({active:a.value==="register"}),onClick:t[1]||(t[1]=s=>a.value="register")},"注册",2)]),e("form",{class:"form-grid",onSubmit:D(q,["prevent"])},[e("div",ie,[t[14]||(t[14]=e("label",null,"邮箱地址",-1)),e("div",ne,[k(l(O),{size:17}),g(e("input",{"onUpdate:modelValue":t[2]||(t[2]=s=>r.value=s),class:"input",type:"email",autocomplete:"email",placeholder:"name@example.com"},null,512),[[_,r.value]])])]),a.value==="forget"||a.value==="register"&&Number(l(v).guestConfig.is_email_verify)===1?(d(),m("div",re,[t[15]||(t[15]=e("label",null,"邮箱验证码",-1)),e("div",ue,[g(e("input",{"onUpdate:modelValue":t[3]||(t[3]=s=>w.value=s),class:"input",maxlength:"6",placeholder:"6 位数字"},null,512),[[_,w.value]]),e("button",{type:"button",class:"button secondary",disabled:sending.value||c.value||f.value>0,onClick:B},u(f.value?`${f.value}s`:"发送验证码"),9,de)])])):C("",!0),a.value==="register"?(d(),m("div",ve,[e("label",null,"邀请码"+u(Number(l(v).guestConfig.is_invite_force)===1?"":"（选填）"),1),g(e("input",{"onUpdate:modelValue":t[4]||(t[4]=s=>S.value=s),class:"input",placeholder:"输入邀请码"},null,512),[[_,S.value]])])):C("",!0),e("div",pe,[e("label",null,u(a.value==="forget"?"新密码":"密码"),1),e("div",ce,[k(l(F),{size:17}),g(e("input",{"onUpdate:modelValue":t[5]||(t[5]=s=>p.value=s),class:"input",type:h.value?"text":"password",autocomplete:"current-password",placeholder:"至少 8 位字符"},null,8,me),[[I,p.value]]),e("button",{type:"button","aria-label":"显示密码",onClick:t[6]||(t[6]=s=>h.value=!h.value)},[h.value?(d(),A(l(Q),{key:0,size:17})):(d(),A(l(H),{key:1,size:17}))])])]),a.value!=="login"?(d(),m("div",fe,[t[16]||(t[16]=e("label",null,"确认密码",-1)),g(e("input",{"onUpdate:modelValue":t[7]||(t[7]=s=>x.value=s),class:"input",type:"password",placeholder:"再次输入密码"},null,512),[[_,x.value]])])):C("",!0),k(verification.View),e("button",{class:"button primary auth-submit",disabled:c.value||sending.value},[z(u(c.value?"请稍候…":a.value==="login"?"登录":a.value==="register"?"创建账户":"重设密码"),1),k(l(G),{size:17})],8,ge)],32),a.value==="login"?(d(),m("button",{key:0,class:"forget-link",onClick:t[8]||(t[8]=s=>a.value="forget")},"忘记密码？")):a.value==="forget"?(d(),m("button",{key:1,class:"forget-link",onClick:t[9]||(t[9]=s=>a.value="login")},"返回登录")):C("",!0),e("p",{class:"auth-terms"},[z("继续即表示你同意本站的服务条款与隐私政策。"),terms.value?e("a",{href:terms.value,target:"_blank",rel:"noopener noreferrer",style:"text-decoration:underline;margin-inline-start:0.4em"},"查看服务条款"):C("")])])])]))}}),ze=J(ye,[["__scopeId","data-v-ab6f0c8c"]]);export{ze as default};

// Use the same Vue runtime, product model, currency formatter and styles as achen 1.4.4.
import {e as h, g as ref, o as onMounted, D as api} from './index-DaX8qLrE.js';
import {b as useRouter, u as useRoute} from './vue-router-ChLwtTDG.js';
import {a as money} from './format-C2VUhkBf.js';
import {r as clean} from './richText-CVMzBGou.js';
import {p as periods} from './index-u8dOoKxG.js';
import {u as useUi} from './ui-DORHdVle.js';

async function order(action, body, signal) {
  const root = (window.routerBase || '/').replace(/\/$/, '');
  const res = await fetch(root + '/api/v1/user/order/' + action, {
    method: 'POST', signal, cache: 'no-store',
    headers: {'Content-Type':'application/json', Accept:'application/json', Authorization:localStorage.getItem('auth_data') || ''},
    body: JSON.stringify(body)
  });
  const result = await res.json().catch(() => ({}));
  if (!res.ok || result.status !== 'success') {
    const error = new Error(result.message || '读取订单金额失败，请刷新后重试。');
    error.status = res.status;
    throw error;
  }
  return result.data;
}

export default {
  __scopeId: 'data-v-e6649e06',
  setup() {
    const router = useRouter(), route = useRoute(), ui = useUi();
    const plan = ref(null), cycle = ref(''), coupon = ref(''), quote = ref(null);
    const error = ref(''), alternatives = ref([]), busy = ref(false), saving = ref(false);
    let pending, generation = 0, timer;
    const request = () => ({plan_id:plan.value.id, period:cycle.value, coupon_code:coupon.value.trim() || undefined});
    function recalculate(delay = 0) {
      const seq = ++generation;
      clearTimeout(timer);
      pending?.abort();
      pending = new AbortController();
      quote.value = null;
      error.value = '';
      alternatives.value = [];
      busy.value = true;
      timer = setTimeout(async () => {
        const data = request();
        try {
          const prices = await order('preview', data, pending.signal);
          if (seq === generation) quote.value = prices;
        } catch (e) {
          if (seq !== generation) return;
          if (e.status === 404) { error.value = '预览已关闭，请刷新页面后使用原购买流程。'; return; }
          error.value = e.message;
          if (data.coupon_code && e.status === 400) {
            try { await api.checkCoupon(data.coupon_code, data.plan_id, data.period); }
            catch (err) {
              if (seq === generation) alternatives.value = err.details?.data?.alternatives || [];
            }
          }
        } finally {
          if (seq === generation) busy.value = false;
        }
      }, delay);
    }
    async function load(id, period) {
      if (saving.value) return;
      ++generation;
      clearTimeout(timer);
      pending?.abort();
      busy.value = true;
      quote.value = plan.value = null;
      error.value = '';
      try {
        const data = await api.plans(Number(id));
        const item = Array.isArray(data) ? data[0] : data;
        if (!item || Number(item.id) !== Number(id)) throw Error('未找到套餐。');
        const options = Object.keys(periods).filter(k => item[k] != null);
        if (!options.length) throw Error('该套餐暂时没有可购买的周期。');
        plan.value = item;
        cycle.value = options.includes(period) ? period : options[0];
        if (Number(route.params.planId) !== Number(item.id)) await router.replace('/checkout/' + item.id);
        recalculate();
      } catch (e) { error.value = e.message; busy.value = false; }
    }
    async function submit() {
      if (!quote.value || busy.value || saving.value) return;
      saving.value = true;
      try {
        const trade = await order('save', {...request(), expected_amount:quote.value.payable_amount});
        await router.push('/payment/' + encodeURIComponent(trade));
      } catch (e) { ui.toast(e.message, 'error'); recalculate(); }
      finally { saving.value = false; }
    }
    onMounted(() => load(route.params.planId, 'month_price'));
    const box = (cls, children) => h('div', {class:cls}, children);
    const title = (name, caption) => box('card-header',[box('',[h('h2',null,name), h('p',null,caption)])]);
    const line = (name, value, discount = false) => box('',[h('dt',null,name),h('dd',{class:discount?'text-green':''},value)]);
    return () => {
      const p = plan.value, q = quote.value;
      return h('section',null,[
        box('page-heading checkout-heading',[box('',[
          h('button',{class:'back-link',onClick:()=>router.back()},'← 返回购物中心'),h('h1',null,'确认购买'),
          h('p',null,'选择付费周期并核对订单明细。')
        ])]),
        !p ? box('card card-padding',[error.value || '正在加载套餐…']) : box('purchase-grid',[
          box('purchase-left',[
            h('article',{class:'card card-padding product-card'},[
              title(p.name, Array.isArray(p.tags) ? p.tags.join(' · ') : (p.tags || '')),
              h('div',{class:'rich-content', innerHTML:clean(p.content || '')}),
              box('product-facts',[p.transfer_enable+' GB 流量', (p.device_limit||'不限')+' 台设备', (p.speed_limit?p.speed_limit+' Mbps':'不限速')].map(t=>h('span',null,t)))
            ]),
            h('article',{class:'card card-padding'},[
              title('付费周期','切换周期后自动重新计算优惠与折抵。'),
              box('period-grid',Object.keys(periods).filter(k=>p[k]!=null).map(key=>h('button',{
                key, class:cycle.value===key?'active':'', disabled:saving.value,
                onClick:()=>{cycle.value=key;recalculate()}
              },[h('span',null,periods[key]), h('strong',null,money(Number(p[key])))]))),
              h('p',{class:'period-tip'},'原套餐未到期时，同类套餐不可降级。可折抵金额最高为优惠后价格的 50%。')
            ])
          ]),
          h('aside',{class:'card card-padding order-summary'},[
            title('价格明细',p.name+' · '+periods[cycle.value]),
            box('field',[h('label',{for:'xb-coupon'},'优惠券'), box('input-row',[
              h('input',{id:'xb-coupon',value:coupon.value,class:'input',disabled:saving.value,maxlength:255,placeholder:'输入优惠券代码',
                onInput:e=>{coupon.value=e.target.value;recalculate(450)}}),
              h('button',{class:'button secondary',disabled:saving.value,onClick:()=>recalculate()},'验证')
            ])]),
            h('div',{'aria-live':'polite'},[
              busy.value ? h('p',null,'正在重新计算…') : null,
              error.value ? h('p',{class:'text-red',role:'alert'},error.value) : null,
              ...alternatives.value.map(a=>h('button',{class:'button secondary',style:'width:100%;margin-top:8px',
                onClick:()=>load(a.plan_id,a.period)},'使用此券购买 '+a.plan_name+' · '+periods[a.period]+' →')),
              !q && !busy.value ? h('button',{class:'back-link',onClick:()=>{coupon.value='';recalculate()}},coupon.value?'取消使用优惠券':'重新计算') : null,
              q ? h('dl',{class:'summary-list'},[
                line('套餐原价', money(q.original_amount)),
                ...[['优惠券',q.coupon_amount],['会员优惠',q.vip_amount],['旧套餐折抵',q.surplus_amount],['余额抵扣',q.balance_amount]]
                  .filter(([,amount])=>amount>0).map(([label,amount])=>line(label,'− '+money(amount),true))
              ]) : null,
              q ? box('summary-total',[h('span',null,'预计应付'),h('strong',null,money(q.payable_amount))]) : null
            ]),
            h('button',{class:'button primary order-button',disabled:!q||busy.value||saving.value,onClick:submit},saving.value?'正在创建订单…':'下单并继续'),
            h('p',{class:'secure-note'},'预览不会扣款。通道手续费在选择支付方式后另计。')
          ])
        ])
      ]);
    };
  }
};

// All amounts are integer cents. Only the channel fee is estimated in the browser.
const amounts = ['original_amount', 'coupon_amount', 'vip_amount', 'surplus_amount', 'balance_amount', 'payable_amount'];

// Mirror App\Support\PaymentFee. Money is in cents and the rate is in basis points.
export function handlingFee(amount, method) {
  const net = Number(amount);
  if (!method || net === 0) return 0;
  const fixed = method.handling_fee_fixed ?? 0;
  const match = /^([0-9]+)(?:\.([0-9]{1,2}))?$/.exec(String(method.handling_fee_percent ?? 0));
  const max = 2147483647;
  if (!Number.isSafeInteger(net) || net < 0 || net > max ||
      !/^[0-9]+$/.test(String(fixed)) || Number(fixed) > max || !match || Number(match[1]) >= 100) return null;
  const rate = Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'));
  const divisor = 10000 - rate;
  const gross = Math.floor(((net + Number(fixed)) * 10000 + Math.floor(divisor / 2)) / divisor);
  const fee = gross - net;
  return fee <= max ? fee : null;
}

export function createPricing({ ref, preview, checkCoupon, paymentMethods, invalid, unavailable }) {
  const quote = ref(null), alternatives = ref([]), error = ref(''), busy = ref(false);
  const methods = ref([]), methodId = ref(''), checkingMethods = ref(false);
  let generation = 0, task, timer, expiry, methodsRequest;

  function stop() {
    generation++;
    clearTimeout(timer);
    clearTimeout(expiry);
    task?.abort();
    quote.value = null;
    alternatives.value = [];
    error.value = '';
    busy.value = false;
  }

  function reset() {
    stop();
    methodsRequest?.abort();
    methodsRequest = null;
    methods.value = [];
    methodId.value = '';
    checkingMethods.value = false;
  }

  async function fetchMethods() {
    if (methodsRequest || methods.value.length) return;
    const controller = methodsRequest = new AbortController();
    checkingMethods.value = true;
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
      const list = await paymentMethods(controller.signal);
      if (controller !== methodsRequest || !Array.isArray(list)) return;
      methods.value = list.filter(m => m && Number(m.id) > 0 && typeof m.name === 'string');
      methodId.value = String(methods.value[0]?.id ?? '');
    } catch {
      // Quoting the plan is still possible if payment channels are temporarily unavailable.
    } finally {
      clearTimeout(timeout);
      if (controller === methodsRequest) {
        methodsRequest = null;
        checkingMethods.value = false;
      }
    }
  }

  function refresh(data, delay = 0) {
    stop();
    const seq = generation;
    busy.value = true;
    timer = setTimeout(async () => {
      const controller = task = new AbortController();
      const { signal } = controller;
      expiry = setTimeout(() => {
        if (generation !== seq) return;
        controller.abort();
        busy.value = false;
        error.value = invalid();
      }, 12000);
      try {
        const q = await preview(data, signal);
        if (seq !== generation || signal.aborted) return;
        if (!q || !amounts.every(k => Number.isSafeInteger(q[k]) && q[k] >= 0) ||
            q.original_amount !== q.payable_amount + q.balance_amount + q.surplus_amount + q.vip_amount + q.coupon_amount) {
          throw Error(invalid());
        }
        quote.value = q;
        if (q.payable_amount > 0) fetchMethods();
      } catch (e) {
        if (seq !== generation || signal.aborted) return;
        if ([404, 405].includes(e.status)) {
          unavailable();
          return;
        }
        error.value = e.message || invalid();
        if (data.coupon_code && e.status === 400) {
          try {
            await checkCoupon(data, signal);
          } catch (couponError) {
            if (seq !== generation || signal.aborted) return;
            const list = couponError.details?.data?.alternatives;
            if (Array.isArray(list)) alternatives.value = list.filter(a =>
              a && Number(a.plan_id) > 0 && typeof a.plan_name === 'string' && typeof a.period === 'string'
            );
          }
        }
      } finally {
        if (seq === generation) {
          clearTimeout(expiry);
          busy.value = false;
        }
      }
    }, delay);
  }

  function availableMethods() {
    const net = quote.value?.payable_amount;
    return net > 0 ? methods.value.filter(m => handlingFee(net, m) !== null) : [];
  }

  function method() {
    const available = availableMethods();
    return available.find(m => String(m.id) === methodId.value) ?? available[0];
  }

  return { quote, alternatives, error, busy, methods, availableMethods, methodId, method, checkingMethods, refresh, stop, reset };
}

// All amounts are integer cents. Only the channel fee is estimated in the browser.
const amounts = ['original_amount', 'coupon_amount', 'vip_amount', 'surplus_amount', 'balance_amount', 'payable_amount'];

export function handlingFee(amount, method) {
  if (!method || Number(amount) <= 0) return 0;
  const fee = Number(amount) * (Number(method.handling_fee_percent || 0) / 100) + Number(method.handling_fee_fixed || 0);
  return Math.round(fee + Math.abs(fee) * Number.EPSILON);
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

  function method() {
    return quote.value?.payable_amount > 0
      ? methods.value.find(m => String(m.id) === methodId.value)
      : undefined;
  }

  return { quote, alternatives, error, busy, methods, methodId, method, checkingMethods, refresh, stop, reset };
}

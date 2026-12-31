import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {setTimeout as wait} from 'node:timers/promises';
import {handlingFee, createPricing} from '../../public/assets/user/xboard/achen-1.4.4/chunks-v2/CheckoutAmounts.js';
import {handlingFee as legacyFee} from '../../public/assets/user/xboard/achen-1.4.4/chunks/CheckoutAmounts.js';

const valid = {
  original_amount:10000, coupon_amount:1000, vip_amount:500, surplus_amount:4250,
  balance_amount:1500, payable_amount:2750
};
const channels = [
  {id:1, name:'A', handling_fee_fixed:'29', handling_fee_percent:'2'},
  {id:2, name:'B', handling_fee_fixed:50, handling_fee_percent:'1.5'}
];

function setup(overrides = {}) {
  return createPricing({
    ref: value => ({value}), invalid: () => 'invalid',
    preview: async () => valid,
    checkCoupon: async () => {}, paymentMethods: async () => channels,
    unavailable: () => assert.fail('Unexpected legacy fallback'),
    ...overrides
  });
}

test('both theme bundles match the server gross-up examples', () => {
  const examples = JSON.parse(readFileSync(new URL('../Fixtures/payment-fees.json', import.meta.url), 'utf8'));
  for (const [name, [net, fixed, percent, expected]] of Object.entries(examples)) {
    const method = {handling_fee_fixed:fixed, handling_fee_percent:percent};
    assert.equal(handlingFee(net, method), expected, name);
    assert.equal(legacyFee(net, method), expected, name);
  }
});

test('fee uses cents, accepts numeric strings and excludes zero orders', () => {
  assert.equal(handlingFee(2750, channels[0]), 86);
  assert.equal(handlingFee(2750, channels[1]), 93);
  assert.equal(handlingFee(2850, channels[1]), 94);
  assert.equal(handlingFee(0, channels[0]), 0);
  assert.equal(handlingFee(1000, null), 0);
});

test('a late response cannot replace the latest plan and method', async () => {
  let release, first;
  const state = setup({
    preview: (data, signal) => {
      if (data.id === 2) return valid;
      first = signal;
      return new Promise(resolve => { release = resolve; });
    }
  });
  state.refresh({id:1});
  await wait(12);
  state.refresh({id:2});
  assert.equal(first.aborted, true);
  assert.equal(state.quote.value, null);
  assert.equal(state.busy.value, true);
  await wait(12);
  state.methodId.value = '2';
  release({...valid, balance_amount:0, payable_amount:4250});
  await wait(0);
  assert.equal(state.quote.value, valid);
  assert.equal(state.method(), channels[1]);
  state.reset();
  assert.equal(state.method(), undefined);
});

test('coupon hints only apply to the exact active preview', async () => {
  let finish;
  const state = setup({
    preview: async ({coupon_code}) => {
      if (coupon_code) throw {status:400, message:'wrong period'};
      return valid;
    },
    checkCoupon: () => new Promise((resolve, reject) => { finish = reject; })
  });
  state.refresh({coupon_code:'YEAR'});
  await wait(12);
  state.refresh({});
  finish({details:{data:{alternatives:[{plan_id:2, plan_name:'A', period:'year_price'}]}}});
  await wait(12);
  assert.deepEqual(state.alternatives.value, []);
  assert.equal(state.error.value, '');
  assert.equal(state.quote.value, valid);
});

test('reject mismatched breakdowns, preserve zero and never charge a fixed fee on zero', async () => {
  const state = setup({preview: async data => data});
  state.refresh({...valid, payable_amount:1});
  await wait(12);
  assert.equal(state.quote.value, null);
  assert.equal(state.error.value, 'invalid');
  state.refresh({...valid, payable_amount:0, balance_amount:4250});
  await wait(12);
  assert.equal(state.quote.value.payable_amount, 0);
  assert.equal(state.method(), undefined);
});

test('only an unavailable endpoint allows fallback, server failures stay visible', async () => {
  let legacy = 0;
  const state = setup({
    preview: async data => { throw {status:data.status, message:'error'}; },
    unavailable: () => legacy++
  });
  state.refresh({status:500});
  await wait(12);
  assert.equal(legacy, 0);
  assert.equal(state.quote.value, null);
  assert.equal(state.error.value, 'error');
  state.refresh({status:404});
  await wait(12);
  assert.equal(legacy, 1);
});

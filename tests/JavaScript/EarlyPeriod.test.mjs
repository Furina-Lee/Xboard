import {test} from 'node:test';
import assert from 'node:assert/strict';
import {canStartEarlyPeriod as eligible} from '../../public/assets/user/xboard/achen-1.4.4/EarlyPeriod.js';

const now = 1800000000000;
const active = {allow_new_period: true, plan_id: 2, transfer_enable: 123, u: 23, d: 100, expired_at: now / 1000 + 1};

test('cycle start requires an explicitly enabled plugin and an unexpired, exhausted plan', () => {
  for (const patch of [
    {allow_new_period: undefined}, {allow_new_period: false}, {allow_new_period: 1}, {allow_new_period: 'true'},
    {plan_id: null}, {plan_id: 0}, {transfer_enable: 0}, {transfer_enable: -1}, {d: 99},
    {u: 'invalid'}, {u: 'Infinity'}, {d: -1}, {expired_at: null}, {expired_at: now / 1000},
    {expired_at: now / 1000 - 1}, {expired_at: now}, {expired_at: 'not-a-date'},
  ]) assert.equal(eligible({...active, ...patch}, now), false, String(Object.entries(patch)));
  assert.equal(eligible(null, now), false);
  assert.equal(eligible(active, now), true);
  assert.equal(eligible({...active, u: '23', d: '100', expired_at: now + 20}, now), true);
  assert.equal(eligible({...active, u: '2', d: '100'}, now), false);
  assert.equal(eligible({...active, d: 200}, now), true);
});

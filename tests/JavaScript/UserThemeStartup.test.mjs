import {test} from 'node:test';
import assert from 'node:assert/strict';
import {themeModule} from './userTheme.mjs';
const {D: api, y: createPinia} = await themeModule('index-DaX8qLrE.js');
const {u: useSession} = await themeModule('session-B1aGeDh3.js');

test('a partial or non-JSON response cannot be treated as an empty successful config', async t => {
  const previous = globalThis.window;
  globalThis.window = {routerBase: '/'};
  t.after(() => {
    if (previous === undefined) delete globalThis.window;
    else globalThis.window = previous;
  });
  const fetch = t.mock.method(globalThis, 'fetch', async () => ({
    ok: true, status: 200, json: async () => { throw new DOMException('timeout', 'AbortError'); }
  }));
  await assert.rejects(api.guestConfig(), {name: 'AbortError'});
  fetch.mock.mockImplementation(async () => new Response('<html>Offline</html>'));
  await assert.rejects(api.guestConfig(), {name: 'ApiError'});
});

test('missing login state requests a retry and only a negative login check clears the session', async t => {
  const session = useSession(createPinia());
  session.authData = 'test-only';
  t.mock.method(api, 'guestConfig', async () => ({app_name: 'Test'}));
  const login = t.mock.method(api, 'checkLogin', async () => ({}));
  const refresh = t.mock.method(session, 'refresh', async () => {});
  await assert.rejects(session.initialize(), /登录状态/);
  assert.equal(session.authData, 'test-only');
  assert.equal(session.ready, false);
  assert.equal(session.loading, false);
  assert.equal(refresh.mock.callCount(), 0);
  login.mock.mockImplementation(async () => ({is_login: false}));
  await session.initialize();
  assert.equal(session.authData, '');
  assert.equal(session.ready, true);
});

test('logout clears account-specific state and ignores late refresh results', async t => {
  const session = useSession(createPinia());
  session.authData = 'test-only';
  session.stats = [4, 7, 10];
  session.notices = [{id: 1}];
  session.userConfig = {currency: 'CNY'};
  for (const [name, value] of Object.entries({
    userInfo: {id: 1}, subscription: {plan_id: 7}, stat: [4, 7, 10],
    userConfig: {currency: 'CNY'}, notices: {data: [{id: 1}]},
  })) t.mock.method(api, name, async () => value);
  const loading = session.refresh();
  session.logout(false);
  await loading;
  assert.equal(session.user, null);
  assert.equal(session.subscription, null);
  assert.deepEqual(session.stats, [0, 0, 0]);
  assert.deepEqual(session.notices, []);
  assert.deepEqual(session.userConfig, {});
});

test('partial user responses cannot overwrite valid subscription data', async t => {
  const session = useSession(createPinia());
  session.authData = 'test-only';
  session.subscription = {plan_id: 5};
  for (const [name, value] of Object.entries({
    userInfo: {id: 1}, subscription: null, stat: [], userConfig: {}, notices: {data: []},
  })) t.mock.method(api, name, async () => value);
  for (const malformed of [null, {}, {data: {plan_id: 5}}, {message: 'Temporarily unavailable'}]) {
    api.subscription.mock.mockImplementation(async () => malformed);
    await assert.rejects(session.refresh(), /订阅/);
    assert.equal(session.subscription.plan_id, 5);
  }
  api.subscription.mock.mockImplementation(async () => ({plan_id: null}));
  await session.refresh();
  assert.equal(session.subscription.plan_id, null);
});

test('slow badges and announcements cannot block login or overwrite newer account data', {timeout: 2500}, async t => {
  const session = useSession(createPinia());
  session.authData = 'test-only';
  for (const [name, value] of Object.entries({
    guestConfig: {}, checkLogin: {is_login: true}, userInfo: {id: 1},
    subscription: {plan_id: 7}, userConfig: {},
  })) t.mock.method(api, name, async () => value);
  let resolveNotice, resolveStats, optionalSignal;
  t.mock.method(api, 'stat', () => new Promise(resolve => { resolveStats = resolve; }));
  t.mock.method(api, 'notices', (page, signal) => new Promise(resolve => {
    resolveNotice = resolve;
    optionalSignal = signal;
  }));
  await session.initialize();
  assert.equal(session.ready, true);
  assert.equal(session.subscription.plan_id, 7);
  assert.equal(optionalSignal.aborted, false);
  session.stats[1] = 8;
  resolveStats([3, 4, 5]);
  resolveNotice({data: [null, {id: 11}]});
  await new Promise(resolve => setImmediate(resolve));
  assert.deepEqual(session.stats, [3, 8, 5]);
  assert.deepEqual(session.notices, [{id: 11}]);
  await session.refresh();
  session.logout(false);
  assert.equal(optionalSignal.aborted, true);
  resolveStats([1, 2, 3]);
  resolveNotice({data: [{id: 6}]});
  await new Promise(resolve => setImmediate(resolve));
  assert.deepEqual(session.stats, [0, 0, 0]);
  assert.deepEqual(session.notices, []);
});

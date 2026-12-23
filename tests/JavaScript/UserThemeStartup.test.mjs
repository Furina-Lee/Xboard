import {test} from 'node:test';
import assert from 'node:assert/strict';
import {D as api, y as createPinia} from '../../public/assets/user/xboard/achen-1.4.4/chunks-v2/index-DaX8qLrE.js';
import {u as useSession} from '../../public/assets/user/xboard/achen-1.4.4/chunks-v2/session-B1aGeDh3.js';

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

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {local, language, safeStorage} from '../../public/assets/user/xboard/achen-1.4.4/chunks-v2/BrowserStorage.js';

test('a blocked storage getter leaves a usable tab-local session', () => {
  const storage = safeStorage(() => { throw new Error('SecurityError'); });
  assert.equal(storage.getItem('auth_data'), null);
  storage.setItem('auth_data', 'test-only');
  assert.equal(storage.getItem('auth_data'), 'test-only');
  storage.removeItem('auth_data');
  assert.equal(storage.getItem('auth_data'), null);
});

test('failed writes and removals do not resurrect a stale token', () => {
  const storage = safeStorage(() => ({
    getItem: () => 'stale',
    setItem() { throw new Error('QuotaExceededError'); },
    removeItem() { throw new Error('SecurityError'); }
  }));
  storage.setItem('auth_data', 'new');
  assert.equal(storage.getItem('auth_data'), 'new');
  storage.removeItem('auth_data');
  assert.equal(storage.getItem('auth_data'), null);
});

test('legacy and invalid language values always map to supported labels', () => {
  for (const [value, expected] of [['zh', 'zh-CN'], ['zh-Hans', 'zh-CN'], ['en', 'en-US'], ['en-US', 'en-US'], ['invalid_locale', 'zh-CN']]) {
    local.setItem('lang', value);
    assert.equal(language(), expected);
  }
  local.removeItem('lang');
});

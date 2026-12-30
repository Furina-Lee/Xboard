import {test} from 'node:test';
import assert from 'node:assert/strict';
import {themeModule} from './userTheme.mjs';
const {local, language, safeStorage} = await themeModule('BrowserStorage.js');
const {a: money, b: bytes, f: date, setCurrency} = await themeModule('format-C2VUhkBf.js');

test('user values from SQL strings and invalid timestamps render without crashing', () => {
  assert.equal(bytes('1024'), '1.00 KB');
  assert.equal(bytes('10240'), '10.0 KB');
  assert.equal(bytes(-1), '0 B');
  assert.equal(date('bad'), '—');
  assert.equal(date(1790000000), date('1790000000000'));
  assert.equal(date(null), '长期有效');
  setCurrency('HK$');
  assert.equal(money('203'), 'HK$2.03');
  setCurrency();
  assert.equal(money(203), '¥2.03');
});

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
  for (const [value, expected] of [['zh', 'zh-CN'], ['zh-Hans', 'zh-CN'], ['en', 'en-US'], ['en-US', 'en-US'],
    ['zh-TW', 'zh-TW'], ['zh_Hant_HK', 'zh-TW'], ['invalid_locale', 'zh-CN']]) {
    local.setItem('lang', value);
    assert.equal(language(), expected);
  }
  local.removeItem('lang');
});

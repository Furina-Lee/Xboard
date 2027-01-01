import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = path => readFileSync(join(root, path), 'utf8');
const errors = [
  { status: 'fail', message: '拒绝写入' },
  { status: 'error', message: '拒绝写入' },
  { success: false, message: '拒绝写入' },
  { status: 'success', data: false, message: '操作成功' },
  { status: 'success', data: null },
  { data: { success: false } },
  { data: { ok: false } },
  false, {},
];

function legacyClient() {
  // CI patches the submodule first. Local unit tests can use the same interceptor from the patch.
  const dir = process.env.XBOARD_TEST_LEGACY || join(root, 'public/assets/admin');
  const manifest = join(dir, 'manifest.json');
  const entry = existsSync(manifest) ? JSON.parse(readFileSync(manifest, 'utf8'))['index.html'].file : '';
  const source = entry.includes('index-mc1-') ? readFileSync(join(dir, entry), 'utf8') : read('scripts/patch-admin-mc1.php');
  const interceptor = source.match(/TL\.interceptors\.response\.use\((e=>\{\s+const data = e\?\.data;[\s\S]*?\n\}),e=>\{/);
  assert.ok(interceptor);
  const helpers = source.match(/const xboardReportedFailures = new WeakSet\(\);[\s\S]*?(?=function xboardMc1Random\()/);
  assert.ok(helpers);
  const messages = [], states = [];
  const api = runInNewContext(helpers[0] + '\n({handle: ' + interceptor[1] + ', xboardAfterWrite, XboardWriteSwitch, xboardCouponPayload, xboardCouponError})', {
    Blob, Error, gE: { error: message => messages.push(message) }, lL: { language: 'zh-CN', t: () => '操作失败' },
    H: { useState: value => [value, next => states.push(next)], useRef: current => ({ current }) },
    Q: { jsx: (_, props) => props }, oZt: {},
  });
  return { ...api, messages, states };
}

test('legacy coupon edits preserve the code and do not resubmit a stale remaining quota', () => {
  const { xboardCouponPayload, xboardCouponError } = legacyClient();
  const single = { ...xboardCouponPayload({ code: '  0001  ', generate_count: 1 }) };
  assert.deepEqual(single, { code: '0001', generate_count: null });
  const original = { id: 8, code: '001', limit_use: 6 };
  const edit = { ...xboardCouponPayload({ id: 8, code: '002', limit_use: '6' }, original) };
  assert.deepEqual(edit, { id: 8, code: '002', original_code: '001' });
  assert.equal(xboardCouponPayload({ ...original, limit_use: '3' }, original).limit_use, '3');
  assert.equal(xboardCouponPayload({ code: ' ', generate_count: 3 }).generate_count, 3);
  const config = { url: '/admin/coupon/generate' };
  assert.match(xboardCouponError({ config, response: { status: 502 } }), /核对列表.*HTTP 502/);
  assert.match(xboardCouponError({ config }), /避免重复提交/);
  assert.equal(xboardCouponError({ config, response: { status: 422, data: { errors: { code: ['券码已存在'] } } } }), '券码已存在');
  assert.equal(xboardCouponError({ config: { url: '/admin/plan/save' } }, '保存失败'), '保存失败');
});

test('legacy Axios mutations reject before success handlers run, while boolean reads remain valid', async () => {
  const { handle, messages } = legacyClient();
  const config = { method: 'post', url: '/server/group/save' };
  for (const data of [...errors, '', null, '<html>offline</html>']) {
    await assert.rejects(async () => handle({ data, config }), error => error.code === -1);
    assert.notEqual(messages.at(-1), '操作成功');
  }
  const result = { status: 'success', data: true };
  assert.equal(handle({ data: result, config }), result);
  const off = { data: false };
  assert.equal(handle({ data: off, config: { method: 'get' } }), off);
  assert.equal(handle({ data: off, config: { method: 'post', url: '/coupon/fetch?page=1' } }), off);
});

test('legacy save callbacks consume reported rejections only, and list switches wait for confirmation', async () => {
  const { handle, messages, states, xboardAfterWrite, XboardWriteSwitch } = legacyClient();
  const config = { method: 'post', url: '/plan/update' };
  const rejected = () => handle({ config, data: { status: 'success', data: false } });
  const accepted = () => Promise.resolve(handle({ config, data: { data: true } }));
  let count = 0;
  const refresh = () => { count++; };
  await xboardAfterWrite(rejected(), refresh);
  assert.equal(count, 0);
  await xboardAfterWrite(accepted(), refresh);
  assert.equal(count, 1);
  await assert.rejects(xboardAfterWrite(Promise.reject(new Error('unexpected')), refresh), /unexpected/);
  await assert.rejects(xboardAfterWrite(accepted(), () => { throw new Error('render'); }), /render/);
  count = 0;
  let attempts = 0;
  const toggle = XboardWriteSwitch({ value: '0', refresh, save: () => ++attempts === 1 ? rejected() : accepted() });
  assert.equal(toggle.checked, false);
  await Promise.all([toggle.onCheckedChange(true), toggle.onCheckedChange(true)]);
  assert.equal(count, 0);
  assert.equal(attempts, 1);
  assert.equal(messages.length, 2);
  await toggle.onCheckedChange(true);
  assert.equal(count, 1);
  assert.deepEqual(states, [true, false, true, false]);
});

test('legacy CSV downloads accept coupon text and valid blobs but not failed or empty generations', async () => {
  const { handle } = legacyClient();
  const config = { method: 'post', url: '/coupon/generate' };
  const csv = '\uFEFF名称,类型,券码\n测试,金额,DEMO\n';
  assert.equal(handle({ data: csv, config }), csv);
  for (const data of ['生成失败', '名称,类型,券码\n', '<!DOCTYPE html>']) {
    await assert.rejects(handle({ data, config }));
  }
  const blobConfig = { method: 'post', url: '/user/generate', responseType: 'blob' };
  const download = (text, type = 'text/csv') => handle({ data: new Blob([text], { type }), config: blobConfig });
  for (const source of ['', '<html>error</html>', '{"status":"fail","data":false}\nerror', '账号,密码\n']) {
    await assert.rejects(download(source));
  }
  await assert.rejects(download('{"data":false}', 'application/json'));
  const valid = '账号,创建时间\n测试,2026\n';
  assert.equal(await (await download(valid)).text(), valid);
});

function component(file, name) {
  const components = new Map();
  const customElements = { get: key => components.get(key), define: (key, ctor) => components.set(key, ctor) };
  let payload;
  runInNewContext(read('public/js/' + file), {
    AbortController, clearTimeout, setTimeout, HTMLElement: class {}, customElements,
    document: { getElementById: () => ({ dataset: { endpoint: '/local' } }) },
    window: { customElements, settings: { secure_path: 'test' } },
    localStorage: { getItem: () => JSON.stringify({ value: 'local-only' }) },
    fetch: async () => ({ ok: true, status: 200, json: async () => payload }),
  });
  const page = new (components.get(name))();
  page.controller = page.life = new AbortController();
  return (result, ...args) => {
    payload = result;
    return page.request(...args);
  };
}

test('legacy operations and theme picker require confirmation of the write', async () => {
  const operations = component('admin-operations.js', 'xboard-operations');
  const picker = component('admin-theme-picker.js', 'xboard-admin-theme-page');
  const select = reply => picker(reply, '/select', JSON.stringify({ id: 'minimal' }));
  for (const payload of errors) {
    await assert.rejects(operations(payload, '/vps/save', { id: 5 }));
    await assert.rejects(select(payload));
  }
  assert.equal(await operations({ data: false }, '/vps/fetch'), false);
  assert.equal(await operations({ data: true }, '/vps/save', { id: 5 }), true);
  const themes = ['minimal', 'default'];
  await assert.rejects(select({ themes, selected: 'default' }), /未能确认/);
  assert.equal((await select({ themes, selected: 'minimal' })).selected, 'minimal');
});

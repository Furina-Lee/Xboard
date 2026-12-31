import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve, sep } from 'node:path';

const assets = resolve('../public/assets/user/xboard/achen-1.4.4');
const plan = { id: 1, name: 'Example Plan', sell: true, tags: [], content: '', transfer_enable: 10,
  month_price: 1099, year_price: 9800, reset_price: 99 };
const limit = 10 * 1024 ** 3;
const active = { plan_id: 1, plan, transfer_enable: limit, u: 1, d: limit - 1, expired_at: 1988150400, allow_new_period: true };
const initial = {
  '/guest/comm/config': { app_name: 'Example' }, '/user/checkLogin': { is_login: true },
  '/user/info': { id: 1, email: 'user@example.test', plan_id: 1, balance: 0 },
  '/user/getSubscribe': active, '/user/getStat': [0, 0, 0], '/user/comm/config': { currency: 'CNY', currency_symbol: '¥' },
  '/user/notice/fetch': { data: [], total: 0 }, '/user/server/fetch': { data: [] }, '/user/stat/getTrafficLog': [],
  '/user/plan/fetch': plan, '/user/order/fetch': [], '/user/order/getPaymentMethod': [],
  '/user/knowledge/fetch': {}, '/user/ticket/fetch': [], '/user/gift-card/history': { data: [] },
  '/user/invite/fetch': { codes: [{ code: 'TESTCODE', status: 0 }], stat: [1, 200, 500, 10, 100] },
  '/user/invite/details': { data: [], total: 0 },
  '/user/order/detail': { trade_no: 'demo', status: 0, plan, period: 'month_price', total_amount: 0, created_at: 1790000000 },
  '/user/coupon/check': { type: 1, value: 100 },
};
type Reply = { status?: number; data?: unknown; message?: string };
type Routes = Record<string, () => Reply | Promise<Reply>>;

// Load the committed client without reaching a real site, account or payment channel.
async function open(page: Page, route: string, overrides: Routes = {}, theme = 'Mira', lang = 'zh-CN') {
  const calls: { path: string; method: string; body: string | null }[] = [];
  await page.addInitScript(lang => {
    localStorage.setItem('lang', lang);
    localStorage.setItem('auth_data', 'test-only');
  }, lang);
  await page.route('**/*', async request => {
    const url = new URL(request.request().url());
    if (url.origin !== 'https://panel.test') return request.abort();
    if (url.pathname === '/') {
      const body = readFileSync(resolve(assets, 'index.html'), 'utf8').replace("user_theme: 'Achen'", "user_theme: '" + theme + "'");
      return request.fulfill({ contentType: 'text/html; charset=utf-8', body });
    }
    if (url.pathname.startsWith('/api/v1/')) {
      const path = url.pathname.slice(7);
      calls.push({ path, method: request.request().method(), body: request.request().postData() });
      if (overrides[path]) {
        const { status = 200, data, message } = await overrides[path]();
        if (status === 200 && path === '/user/order/checkout') return request.fulfill({ status, json: data });
        return request.fulfill({ status, json: { status: status === 200 ? 'success' : 'fail', data, message } });
      }
      if (!(path in initial)) return request.fulfill({ status: 404, json: { message: 'Unexpected ' + path } });
      const data = initial[path as keyof typeof initial];
      const raw = ['/user/notice/fetch', '/user/server/fetch', '/user/invite/details', '/user/gift-card/history'].includes(path);
      return request.fulfill({ json: raw ? data : { status: 'success', data } });
    }
    const file = resolve(assets, url.pathname.slice(1));
    if (!file.startsWith(assets + sep)) return request.abort();
    return request.fulfill({ path: file });
  });
  await page.goto('https://panel.test/#' + route);
  await expect(page.locator('#app')).toHaveAttribute('data-v-app', '');
  return calls;
}

for (const theme of ['Mira', 'Achen']) {
  test(theme + ' 开启周期返回 HTTP 200 但业务失败时不提示成功也不刷新套餐 @mobile', async ({ page }) => {
    const calls = await open(page, '/dashboard', {
      '/user/newPeriod': () => ({ data: false, message: '操作成功' }),
    }, theme);
    const action = page.locator('.subscription-card').getByRole('button', { name: '提前开启流量周期' });
    await action.click();
    await page.getByRole('dialog').getByText('确定', { exact: true }).click();
    await expect(page.getByText('未能确认保存结果，请刷新后核对')).toBeVisible();
    await expect(page.getByText('提前开启流量周期成功')).toHaveCount(0);
    await expect(action).toBeEnabled();
    expect(calls.filter(c => c.path === '/user/newPeriod')).toHaveLength(1);
    expect(calls.filter(c => c.path === '/user/getSubscribe')).toHaveLength(1);
  });

  test(theme + ' 用完流量后只允许确认一次，刷新套餐后收起按钮 @mobile', async ({ page }) => {
    let renewed = false;
    let finish!: () => void;
    const waiting = new Promise<void>(done => { finish = done; });
    const calls = await open(page, '/dashboard', {
      '/user/getSubscribe': () => ({ data: renewed ? { ...active, u: 0, d: 0, expired_at: active.expired_at - 3600 } : active }),
      '/user/newPeriod': async () => { await waiting; renewed = true; return { data: true }; },
    }, theme);
    const card = page.locator('.subscription-card');
    const action = card.getByRole('button', { name: '提前开启流量周期' });
    await expect(action).toHaveCount(1);
    await expect(card.locator('a:has-text("续费订阅") + button')).toHaveText('提前开启流量周期');
    await action.click();
    const modal = page.getByRole('dialog', { name: '确定开启下一流量周期？' });
    await expect(modal).toContainText('开启后会扣除当前周期剩余的订阅时间，并重置已使用流量，确定继续吗？');
    await modal.getByText('取消').click();
    await expect(modal).toBeHidden();
    expect(calls.filter(c => c.path === '/user/newPeriod')).toHaveLength(0);
    await action.click();
    await modal.getByText('确定', { exact: true }).click();
    await expect(modal.getByRole('button', { name: '处理中…' })).toBeDisabled();
    await expect(card.locator('a:has-text("续费订阅") + button')).toBeDisabled();
    finish();
    await expect(page.getByText('提前开启流量周期成功')).toBeVisible();
    await expect(action).toHaveCount(0);
    await expect(card.locator('.traffic-balance > strong')).toHaveText('10.0 GB');
    expect(calls.filter(c => c.path === '/user/newPeriod')).toEqual([{ path: '/user/newPeriod', method: 'POST', body: '{}' }]);
    expect(calls.filter(c => c.path === '/user/getSubscribe')).toHaveLength(2);
  });
}

test('样式表中断时自动补载一次，持续失败给出可用的重新加载入口 @mobile', async ({ page }) => {
  await open(page, '/dashboard');
  const panel = page.locator('#theme-startup');
  await expect(panel).toHaveCount(0);
  let requests = 0;
  let failures = 1;
  await page.route('**/app.css?*', (route) => {
    requests++;
    if (failures > 0) {
      failures--;
      if (requests > 2) return route.fulfill({ status: 200, contentType: 'text/css', body: '/* empty CDN response */' });
      return route.abort('failed');
    }
    return route.fallback();
  });
  await page.reload();
  await expect(page.getByText('续费订阅', { exact: true })).toBeVisible();
  await expect(panel).toHaveCount(0);
  expect(requests).toBe(2);
  failures = 2;
  await page.reload();
  await expect(panel.getByRole('button', { name: '重新加载' })).toBeVisible();
  expect(requests).toBe(4);
  await panel.getByRole('button', { name: '重新加载' }).click();
  await expect(panel).toHaveCount(0);
  await expect(page.getByText('续费订阅', { exact: true })).toBeVisible();
  expect(requests).toBe(5);
});

test('用户端样式请求卡住时仍显示加载和重试，迟到的样式可恢复页面 @mobile', async ({ page }) => {
  await page.clock.install();
  await open(page, '/dashboard');
  let release!: () => void;
  const pending = new Promise<void>(resolve => { release = resolve; });
  let requests = 0;
  await page.route('**/app.css?*', async route => {
    requests++;
    await pending;
    await route.fallback();
  });
  await page.reload({ waitUntil: 'commit' });
  const panel = page.locator('#theme-startup');
  await expect(panel).toBeVisible();
  await expect(page.locator('#app')).toHaveAttribute('data-v-app', '');
  await expect(page.locator('#app')).toBeHidden();
  await page.clock.fastForward(16_000);
  await expect(panel.getByRole('button', { name: '重新加载' })).toBeVisible();
  release();
  await expect(panel).toHaveCount(0);
  await expect(page.getByText('续费订阅', { exact: true })).toBeVisible();
  expect(requests).toBe(1);
});

test('登录后切换页面时脚本下载中断，原页仍可用，点击重试继续打开目标页 @mobile', async ({ page }) => {
  const calls = await open(page, '/dashboard', { '/user/plan/fetch': () => ({ data: [plan] }) });
  await page.route('**/ShopPage-*.js*', request => request.abort('failed'));
  await page.locator('a[href="#/shop"]:visible').first().click();
  const alert = page.locator('.route-retry');
  await expect(alert).toContainText('页面加载失败');
  await expect(page.getByText('续费订阅')).toBeVisible();
  await page.unroute('**/ShopPage-*.js*');
  await alert.getByRole('button', { name: '重试' }).click();
  await expect(page.getByText('立即购买')).toBeVisible();
  await expect(alert).toHaveCount(0);
  expect(calls.filter(c => c.path === '/user/checkLogin')).toHaveLength(1);
});

for (const theme of ['Mira', 'Achen']) {
  test(theme + ' 关闭注册后邀请链接仍可登录和找回密码，服务条款使用站点配置 @mobile', async ({ page }) => {
    const calls = await open(page, '/register?code=INVITE01', {
      '/guest/comm/config': () => ({ data: { stop_register: 1, tos_url: 'https://panel.test/terms' } }),
      '/user/checkLogin': () => ({ data: { is_login: false } }),
    }, theme);
    await expect(page.getByText('本站暂时关闭注册，已有账户仍可登录。')).toBeVisible();
    await expect(page.getByRole('button', { name: '注册', exact: true })).toHaveCount(0);
    await expect(page.getByPlaceholder('输入邀请码')).toHaveCount(0);
    await expect(page.locator('.auth-submit')).toHaveText('登录');
    await expect(page.getByRole('link', { name: '查看服务条款' })).toHaveAttribute('href', 'https://panel.test/terms');
    await page.getByRole('button', { name: '忘记密码？' }).click();
    await expect(page.locator('.auth-submit')).toHaveText('重设密码');
    await page.getByRole('button', { name: '返回登录' }).click();
    await expect(page.locator('.auth-submit')).toHaveText('登录');
    expect(calls.some(c => c.path === '/passport/auth/register')).toBe(false);
  });
}

test('邀请链接直接打开注册，带上邀请码并保持当前访问域名 @mobile', async ({ page }) => {
  const calls = await open(page, '/register?code=INVITE01', {
    '/user/checkLogin': () => ({ data: { is_login: false } }),
    '/passport/auth/register': () => ({ data: { auth_data: 'new-user' } }),
  });
  await expect(page.getByPlaceholder('输入邀请码')).toHaveValue('INVITE01');
  await page.getByPlaceholder('name@example.com').fill('member@example.test');
  await page.getByPlaceholder('至少 8 位字符').fill('sample-only');
  await page.getByPlaceholder('再次输入密码').fill('sample-only');
  await page.getByRole('button', { name: '创建账户' }).click();
  await expect(page).toHaveURL('https://panel.test/#/dashboard');
  const signup = calls.filter(c => c.path === '/passport/auth/register');
  expect(signup).toHaveLength(1);
  expect(JSON.parse(signup[0].body!)).toEqual({ email: 'member@example.test', password: 'sample-only', email_code: '', invite_code: 'INVITE01' });
});

for (const [provider, field, key] of [
  ['turnstile', 'turnstile_token', 'turnstile_site_key'],
  ['recaptcha', 'recaptcha_data', 'recaptcha_site_key'],
  ['recaptcha-v3', 'recaptcha_v3_token', 'recaptcha_v3_site_key'],
]) {
  test(provider + ' 注册和发送邮件验证码分别获取验证结果', async ({ page }) => {
    await page.addInitScript(() => {
      // Local widget doubles. No external script or mail request is allowed by the route fixture.
      let count = 0;
      let done: ((token: string) => void) | undefined;
      const widget = {
        ready(fn: () => void) { fn(); },
        render(_: HTMLElement, options: { callback: (token: string) => void }) {
          done = options.callback;
          done('result-' + ++count);
          return 0;
        },
        reset() { done?.('result-' + ++count); },
        remove() { done = undefined; },
        async execute() { return 'result-' + ++count; },
      };
      Object.assign(window, { turnstile: widget, grecaptcha: widget });
    });
    const calls = await open(page, '/login', {
      '/user/checkLogin': () => ({ data: { is_login: false } }),
      '/guest/comm/config': () => ({ data: { is_email_verify: 1, is_captcha: 1, captcha_type: provider, [key]: 'site-test' } }),
      '/passport/comm/sendEmailVerify': () => ({ data: true }),
      '/passport/auth/register': () => ({ data: { auth_data: 'new-user' } }),
    });
    await page.getByRole('button', { name: '注册', exact: true }).click();
    await page.getByPlaceholder('name@example.com').fill('member@example.test');
    await page.getByRole('button', { name: '发送验证码' }).click();
    await expect(page.getByText('验证码已发送')).toBeVisible();
    await page.getByPlaceholder('6 位数字').fill('123456');
    await page.getByPlaceholder('至少 8 位字符').fill('sample-only');
    await page.getByPlaceholder('再次输入密码').fill('sample-only');
    await page.getByRole('button', { name: '创建账户' }).click();
    await expect(page).toHaveURL(/#\/dashboard/);
    const sent = calls.filter(c => c.path.startsWith('/passport/'));
    expect(sent.map(c => JSON.parse(c.body!)[field])).toEqual(['result-1', 'result-2']);
  });
}

test('人机验证不可用时提示重试，不发送邮件或提交注册', async ({ page }) => {
  const calls = await open(page, '/register', {
    '/user/checkLogin': () => ({ data: { is_login: false } }),
    '/guest/comm/config': () => ({ data: { is_email_verify: 1, is_captcha: 1, captcha_type: 'turnstile', turnstile_site_key: 'site-test' } }),
  });
  const failure = page.getByRole('alert');
  await expect(failure).toContainText('人机验证加载失败');
  await page.getByPlaceholder('name@example.com').fill('member@example.test');
  await page.getByRole('button', { name: '发送验证码' }).click();
  await page.getByPlaceholder('6 位数字').fill('123456');
  await page.getByPlaceholder('至少 8 位字符').fill('sample-only');
  await page.getByPlaceholder('再次输入密码').fill('sample-only');
  await page.getByRole('button', { name: '创建账户' }).click();
  await expect(failure.getByRole('button', { name: '重新加载' })).toBeEnabled();
  expect(calls.filter(c => c.path.startsWith('/passport/'))).toHaveLength(0);
});

test('帮助中心文档加载失败时仍可查看工单 @mobile', async ({ page }) => {
  const errors: string[] = [];
  page.on('pageerror', e => errors.push(e.message));
  await open(page, '/help', {
    '/user/knowledge/fetch': () => ({ status: 503, message: '文档维护' }),
    '/user/ticket/fetch': () => ({ data: [{ id: 1, subject: '测试咨询', created_at: 1800000000, updated_at: 1800000000, status: 0, level: 0 }] }),
  });
  await page.getByText('工单支持').click();
  await expect(page.getByText('测试咨询')).toBeVisible();
  expect(errors).toEqual([]);
});

test('多次点击提交只创建一张工单，再次打开时清空已提交内容', async ({ page }) => {
  let finish!: () => void;
  const pending = new Promise<void>(done => { finish = done; });
  const calls = await open(page, '/help', {
    '/user/ticket/save': async () => { await pending; return { data: true }; },
  });
  await page.getByText('工单支持').click();
  await page.getByRole('button', { name: '创建工单' }).click();
  const title = page.getByPlaceholder('请简要描述你遇到的问题');
  await title.fill('测试咨询');
  await page.getByPlaceholder('请提供详细说明，便于我们快速定位问题').fill('怎样续费？');
  await page.getByRole('button', { name: '提交工单' }).dblclick();
  finish();
  await expect(page.getByText('工单已提交')).toBeVisible();
  expect(calls.filter(c => c.path === '/user/ticket/save')).toHaveLength(1);
  await page.getByRole('button', { name: '创建工单' }).click();
  await expect(title).toHaveValue('');
});

test('佣金明细临时失败仍能使用邀请码', async ({ page }) => {
  const errors: string[] = [];
  page.on('pageerror', e => errors.push(e.message));
  await open(page, '/referral', { '/user/invite/details': () => ({ status: 503, message: '明细维护' }) });
  await expect(page.getByText('TESTCODE', { exact: true })).toBeVisible();
  await expect(page.getByText('复制链接')).toBeEnabled();
  expect(errors).toEqual([]);
});

test('提醒设置提交失败时恢复原选项，成功后切页不会回退 @mobile', async ({ page }) => {
  let attempt = 0;
  await open(page, '/profile', {
    '/user/info': () => ({ data: { ...initial['/user/info'], remind_expire: 0, remind_traffic: 0 } }),
    '/user/update': () => ++attempt === 1 ? { status: 400, message: '暂时无法修改提醒' } : { data: attempt > 2 },
  });
  const first = page.locator('input[type="checkbox"]').first();
  await first.evaluate((el: HTMLInputElement) => el.click());
  await expect(page.getByText('暂时无法修改提醒')).toBeVisible();
  await expect(first).not.toBeChecked();
  await first.evaluate((el: HTMLInputElement) => el.click());
  await expect(page.getByText('未能确认保存结果，请刷新后核对')).toBeVisible();
  await expect(page.getByText('通知设置已保存')).toHaveCount(0);
  await expect(first).not.toBeChecked();
  await first.evaluate((el: HTMLInputElement) => el.click());
  await expect(page.getByText('通知设置已保存')).toBeVisible();
  await page.goto('https://panel.test/#/dashboard');
  await expect(page.getByText('续费订阅')).toBeVisible();
  await page.goto('https://panel.test/#/profile');
  await expect(first).toBeChecked();
});

test('礼品卡预览显示实际金额、流量与套餐权益，预览时不发起兑换 @mobile', async ({ page }) => {
  const calls = await open(page, '/profile', {
    '/user/gift-card/check': () => ({ data: { can_redeem: true, reward_preview: {
      balance: 329, transfer_enable: 1024 ** 3, expire_days: 5, device_limit: 2, reset_package: true,
    } } }),
  });
  await page.getByRole('button', { name: '兑换', exact: true }).click();
  await page.getByPlaceholder('输入 8–32 位兑换码').fill('PREVIEWCARD');
  await page.getByRole('dialog').getByRole('button', { name: '预览' }).click();
  await expect(page.locator('.gift-preview strong')).toHaveText('余额 ¥3.29 · 流量 1.00 GB · 延期 5 天 · 增加 2 台设备 · 重置已用流量');
  expect(calls.some(c => c.path === '/user/gift-card/redeem')).toBe(false);
});

test('礼品卡预览返回前修改了兑换码，不误用旧结果兑换新卡 @mobile', async ({ page }) => {
  let finish!: () => void;
  const pending = new Promise<void>(done => { finish = done; });
  const calls = await open(page, '/profile', {
    '/user/gift-card/check': async () => { await pending; return { data: { can_redeem: true, reward_preview: '原卡奖励' } }; },
    '/user/gift-card/redeem': () => ({ data: { message: '兑换成功' } }),
  });
  await page.getByRole('button', { name: '兑换', exact: true }).click();
  const input = page.getByPlaceholder('输入 8–32 位兑换码');
  await input.fill('FIRSTCARD');
  await page.getByRole('dialog').getByRole('button', { name: '兑换', exact: true }).click();
  await expect.poll(() => calls.filter(c => c.path === '/user/gift-card/check').length).toBe(1);
  await input.fill('SECONDCARD');
  const response = page.waitForResponse('**/user/gift-card/check');
  finish();
  await response;
  await expect(page.getByRole('dialog').getByRole('button', { name: '兑换', exact: true })).toBeEnabled();
  await expect(input).toHaveValue('SECONDCARD');
  await expect(page.getByText('原卡奖励')).toHaveCount(0);
  expect(calls.filter(c => c.path === '/user/gift-card/redeem')).toHaveLength(0);
});

test('插件未加载时即使流量用完也不显示，续费入口可用 @mobile', async ({ page }) => {
  const calls = await open(page, '/dashboard', { '/user/getSubscribe': () => ({ data: { ...active, allow_new_period: undefined } }) });
  await expect(page.getByText('续费订阅')).toBeVisible();
  await expect(page.getByText('提前开启流量周期')).toHaveCount(0);
  expect(calls.some(c => c.path === '/user/newPeriod')).toBeFalsy();
});

test('公告响应迟到时直接显示套餐，随后只弹出一次公告 @mobile', async ({ page }) => {
  let send!: (reply: Reply) => void;
  const pending = new Promise<Reply>(resolve => { send = resolve; });
  const calls = await open(page, '/dashboard', { '/user/notice/fetch': () => pending });
  await expect(page.getByText('续费订阅')).toBeVisible();
  const notice = { id: 3, title: '服务时间调整', content: '周一凌晨维护', tags: [], created_at: 1770000000 };
  send({ data: { data: [notice], total: 1 } });
  await expect(page.getByRole('dialog').getByText('服务时间调整')).toBeVisible();
  await expect(page.getByRole('dialog')).toHaveCount(1);
  expect(calls.filter(c => c.path === '/user/notice/fetch')).toHaveLength(1);
});

test('公告或角标接口临时不可用时仍能打开套餐卡片 @mobile', async ({ page }) => {
  const errors: string[] = [];
  page.on('pageerror', e => errors.push(e.message));
  await open(page, '/dashboard', {
    '/user/getStat': () => ({ data: null }),
    '/user/notice/fetch': () => ({ status: 503, message: '维护中' }),
  });
  await expect(page.getByText('续费订阅')).toBeVisible();
  expect(errors).toEqual([]);
});

for (const status of [401, 403]) {
  test('使用期间登录过期 ' + status + ' 时返回登录页，不跳回已失效的仪表盘', async ({ page }) => {
    await open(page, '/dashboard', { '/user/newPeriod': () => ({ status, message: '登录已过期' }) });
    await page.getByText('提前开启流量周期').click();
    await page.getByText('确定', { exact: true }).click();
    await expect(page).toHaveURL(/#\/login/);
    await expect(page.locator('input[type="password"]')).toBeVisible();
    await expect(page.locator('.subscription-card')).toHaveCount(0);
    expect(await page.evaluate(() => localStorage.getItem('auth_data'))).toBeNull();
  });
}

test('用户端可以在页面停留期间自动收起刚到期套餐的弹窗与按钮', async ({ page }) => {
  const now = new Date('2026-11-11T12:15:00Z');
  await page.clock.install({ time: now });
  const calls = await open(page, '/dashboard', {
    '/user/getSubscribe': () => ({ data: { ...active, expired_at: now.getTime() / 1000 + 60 } }),
  });
  await page.getByText('提前开启流量周期').click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.clock.fastForward(61000);
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.getByText('提前开启流量周期')).toHaveCount(0);
  expect(calls.filter(c => c.path === '/user/newPeriod')).toHaveLength(0);
});

test('提前开启失败时展示接口消息并能重试', async ({ page }) => {
  await open(page, '/dashboard', { '/user/newPeriod': () => ({ status: 400, message: '剩余天数不足' }) });
  await page.getByText('提前开启流量周期').click();
  await page.getByText('确定', { exact: true }).click();
  await expect(page.getByText('剩余天数不足')).toBeVisible();
  await expect(page.getByText('确定', { exact: true })).toBeEnabled();
});

test('提前开启成功后若订阅刷新失败，不能再次扣除时间', async ({ page }) => {
  let done = false;
  const calls = await open(page, '/dashboard', {
    '/user/getSubscribe': () => done ? { status: 503, message: '暂时不可用' } : { data: active },
    '/user/newPeriod': () => { done = true; return { data: true }; },
  });
  await page.getByText('提前开启流量周期').click();
  await page.getByText('确定', { exact: true }).click();
  await expect(page.getByText(/订阅刷新失败/)).toBeVisible();
  await expect(page.getByRole('button', { name: '提前开启流量周期' })).toHaveCount(0);
  expect(calls.filter(c => c.path === '/user/newPeriod')).toHaveLength(1);
});

test('繁体语言加载导航、流量按钮与弹窗', async ({ page }) => {
  await open(page, '/dashboard', {}, 'Mira', 'zh-TW');
  await expect(page.locator('html')).toHaveAttribute('lang', 'zh-TW');
  await page.getByText('提前開啟流量週期').click();
  await expect(page.getByRole('dialog', { name: '確定開啟下一流量週期？' })).toBeVisible();
});

for (const theme of ['Mira', 'Achen']) {
  test(theme + ' 停止新购的当前套餐仍可续费，保留流量重置选项 @mobile', async ({ page }) => {
    const renewal = { ...plan, sell: false, show: false, renew: true, capacity_limit: 0 };
    let reads = 0;
    const calls = await open(page, '/dashboard', {
      '/user/getSubscribe': () => ({ data: { ...active, plan: renewal } }),
      '/user/plan/fetch': () => ({ data: ++reads === 1 ? [] : renewal }),
      '/user/order/preview': () => ({ data: { original_amount: 1099, payable_amount: 1099,
        balance_amount: 0, coupon_amount: 0, vip_amount: 0, surplus_amount: 0 } }),
    }, theme);
    await page.locator('.subscription-card').getByText('续费订阅').click();
    await expect(page).toHaveURL(/shop$/);
    const card = page.locator('.plan-card').filter({ hasText: 'Example Plan' });
    await expect(card).toHaveCount(1);
    await card.getByText('续费订阅').click();
    await expect(page).toHaveURL(/checkout\/1$/);
    await expect(page.locator('.period-grid button.active')).toContainText('月付');
    await expect(page.locator('.period-grid')).toContainText('流量重置');
    expect(calls.some(c => c.path === '/user/order/save')).toBe(false);
  });

  test(theme + ' 套餐列表的起价、币种、按量选择与订单保持一致 @mobile', async ({ page }) => {
    const calls = await open(page, '/shop', {
      '/user/comm/config': () => ({ data: { currency: 'USD', currency_symbol: '$' } }),
      '/user/plan/fetch': () => ({ data: [{ ...plan, onetime_price: 899 }] }),
      '/user/order/preview': () => ({ data: { original_amount: 899, payable_amount: 899,
        balance_amount: 0, coupon_amount: 0, vip_amount: 0, surplus_amount: 0 } }),
      '/user/order/save': () => ({ data: 'demo' }),
    }, theme);
    await expect(page.getByText('10.99', { exact: true })).toBeVisible();
    await expect(page.getByText('$', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: '按量付费' }).click();
    await expect(page.getByText('8.99', { exact: true })).toBeVisible();
    await page.getByText('立即购买').click();
    await expect(page).toHaveURL(/checkout\/1\?period=onetime_price$/);
    await expect(page.locator('.period-grid button.active')).toContainText('一次性');
    await expect(page.locator('.summary-total')).toContainText('$8.99');
    await page.getByText('下单并继续').click();
    await expect(page).toHaveURL(/payment\/demo/);
    const saved = calls.filter(c => c.path === '/user/order/save');
    expect(saved).toHaveLength(1);
    expect(JSON.parse(saved[0].body!)).toMatchObject({
      plan_id: 1, period: 'onetime_price',
      ...(theme === 'Mira' ? { expected_amount: 899, expected_balance: 0 } : { expected_subtotal: 899 }),
    });
  });

  test(theme + ' 下单超时后提示核对结果，恢复按钮且不会自动重发 @mobile', async ({ page }) => {
    await page.clock.install();
    const calls = await open(page, '/checkout/1', {
      '/user/order/preview': () => ({ data: { original_amount: 1099, payable_amount: 1099,
        balance_amount: 0, coupon_amount: 0, vip_amount: 0, surplus_amount: 0 } }),
    }, theme);
    let attempts = 0;
    await page.route('**/user/order/save', () => { attempts++; });
    const submit = page.locator('.order-button');
    await expect(submit).toBeEnabled();
    await submit.click();
    await expect.poll(() => attempts).toBe(1);
    await expect(submit).toBeDisabled();
    await page.clock.fastForward(91000);
    await expect(page.getByText('请求超时，请先核对操作结果，避免重复提交。')).toBeVisible();
    await expect(submit).toBeEnabled();
    await page.clock.fastForward(92000);
    await expect(page).toHaveURL(/checkout\/1$/);
    expect(attempts).toBe(1);
    expect(calls.some(c => c.path === '/user/order/checkout')).toBe(false);
  });

  test(theme + ' 价格变化时刷新金额并等待再次确认，不自动提交第二次 @mobile', async ({ page }) => {
    let amount = 1099;
    const calls = await open(page, '/checkout/1', {
      '/user/plan/fetch': () => ({ data: { ...plan, month_price: amount } }),
      '/user/order/preview': () => ({ data: { original_amount: amount, payable_amount: 0,
        balance_amount: amount, coupon_amount: 0, vip_amount: 0, surplus_amount: 0 } }),
      '/user/order/save': () => {
        if (amount === 1099) {
          amount = 1500;
          return { status: 409, message: '订单金额已变化，请重新确认后再下单。' };
        }
        return { data: 'demo' };
      },
    }, theme);
    const submit = page.getByText('下单并继续');
    await expect(submit).toBeEnabled();
    await submit.click();
    await expect(page.getByText('订单金额已变化，请重新确认后再下单。')).toBeVisible();
    await expect(page.locator('.period-grid button.active')).toContainText('15.00');
    await expect(submit).toBeEnabled();
    await expect(page).toHaveURL(/checkout\/1$/);
    const saves = () => calls.filter((c) => c.path === '/user/order/save').map((c) => JSON.parse(c.body!));
    expect(saves()).toHaveLength(1);
    expect(saves()[0]).toMatchObject(theme === 'Mira' ? { expected_amount: 0, expected_balance: 1099 } : { expected_subtotal: 1099 });
    await submit.click();
    await expect(page).toHaveURL(/payment\/demo/);
    expect(saves()).toHaveLength(2);
    expect(saves()[1]).toMatchObject(theme === 'Mira' ? { expected_amount: 0, expected_balance: 1500 } : { expected_subtotal: 1500 });
  });
}

test('商城和订单首次读取失败可重试，关闭续费的隐藏套餐不补入列表 @mobile', async ({ page }) => {
  let catalogue = 0, orders = 0;
  await open(page, '/shop', {
    '/user/getSubscribe': () => ({ data: { ...active, plan: { ...plan, sell: false, renew: false } } }),
    '/user/plan/fetch': () => ++catalogue === 1 ? { status: 503, message: '套餐服务繁忙' } : { data: [] },
    '/user/order/fetch': () => ++orders === 1 ? { status: 503, message: '订单服务繁忙' } : { data: [] },
  });
  await expect(page.getByText('套餐服务繁忙')).toBeVisible();
  await page.getByRole('button', { name: '重新加载套餐' }).click();
  await expect(page.getByText('暂无可选套餐')).toBeVisible();
  await expect(page.getByText('Example Plan')).toHaveCount(0);
  await page.getByRole('button', { name: '订单', exact: true }).click();
  await expect(page.getByText('订单服务繁忙')).toBeVisible();
  await expect(page.getByText('没有找到订单')).toHaveCount(0);
  await page.getByRole('button', { name: '重新加载订单' }).click();
  await expect(page.getByText('没有找到订单')).toBeVisible();
  expect([catalogue, orders]).toEqual([2, 2]);
});

test('经典主题的优惠券按分四舍五入，并明确区分套餐小计和实际应付 @mobile', async ({ page }) => {
  const calls = await open(page, '/checkout/1', {
    '/user/plan/fetch': () => ({ data: { ...plan, month_price: 50 } }),
    '/user/coupon/check': () => ({ data: { type: 2, value: 29 } }),
  }, 'Achen');
  await page.getByPlaceholder('输入优惠券代码').fill('PERCENT');
  await page.getByRole('button', { name: '验证' }).click();
  await expect(page.getByText('已应用优惠券')).toBeVisible();
  await expect(page.locator('.summary-total')).toContainText('0.35');
  await expect(page.locator('.summary-total')).toContainText('套餐小计');
  await expect(page.locator('.secure-note')).toContainText('余额抵扣');
  expect(calls.some(c => c.path === '/user/order/preview' || c.path === '/user/order/save')).toBe(false);
});

test('经典主题修改优惠码时立即清除已应用的折扣', async ({ page }) => {
  await open(page, '/checkout/1', {}, 'Achen');
  const coupon = page.getByPlaceholder('输入优惠券代码');
  await coupon.fill('ONE');
  await page.getByRole('button', { name: '验证' }).click();
  await expect(page.getByText('已应用优惠券')).toBeVisible();
  await coupon.fill('TWO');
  await expect(page.getByText('已应用优惠券')).toHaveCount(0);
});

const dueOrder = { ...initial['/user/order/detail'], total_amount: 1099 };
const channels = [
  { id: 3, name: '测试收银台', handling_fee_percent: '1.5', handling_fee_fixed: 20 },
  { id: 4, name: '测试扫码', handling_fee_percent: '0', handling_fee_fixed: 0 },
];

const percentOnly = { id: 7, name: '百分比通道', handling_fee_percent: '5.00', handling_fee_fixed: 0 };
const withFixed = { ...percentOnly, id: 8, name: '混合费率通道', handling_fee_fixed: 30 };
const legacyInvalid = { ...percentOnly, id: 9, name: '无效通道', handling_fee_percent: '100' };

test('套餐预览仅对抵扣后金额反推手续费，选择的通道和价格保留到支付页 @mobile', async ({ page }) => {
  const calls = await open(page, '/checkout/1', {
    '/user/plan/fetch': () => ({ data: { ...plan, month_price: 4000 } }),
    '/user/order/preview': () => ({ data: { original_amount: 4000, coupon_amount: 500, vip_amount: 100,
      surplus_amount: 1000, balance_amount: 400, payable_amount: 2000 } }),
    '/user/order/getPaymentMethod': () => ({ data: [legacyInvalid, percentOnly, withFixed] }),
    '/user/order/save': () => ({ data: 'demo' }),
    '/user/order/detail': () => ({ data: { ...dueOrder, total_amount: 2000 } }),
  });
  const methods = page.locator('#xb-method');
  await expect(methods.locator('option')).toHaveCount(2);
  await expect(page.locator('.summary-total')).toContainText('¥21.05');
  await expect(page.locator('.summary-list').getByText('¥1.05')).toBeVisible();
  await methods.selectOption('8');
  await expect(page.locator('.summary-total')).toContainText('¥21.37');
  await expect(page.locator('.summary-list').getByText('¥1.37')).toBeVisible();
  await page.getByText('下单并继续').click();
  await expect(page.locator('.method-list button.active')).toContainText('混合费率通道');
  await expect(page.locator('.grand-total')).toContainText('¥21.37');
  expect(JSON.parse(calls.find(c => c.path === '/user/order/save')!.body!)).toMatchObject({
    expected_amount: 2000, expected_balance: 400,
  });
  expect(calls.some(c => c.path === '/user/order/checkout')).toBe(false);
});

for (const theme of ['Mira', 'Achen']) {
  test(theme + ' 费率变化时刷新实付金额，保留选择且不自动重试支付 @mobile', async ({ page }) => {
    let changed = false;
    const calls = await open(page, '/payment/demo', {
      '/user/order/detail': () => ({ data: { ...dueOrder, total_amount: 2000 } }),
      '/user/order/getPaymentMethod': () => ({ data: [legacyInvalid, channels[1], changed ? withFixed : { ...withFixed, handling_fee_fixed: 0 }] }),
      '/user/order/checkout': () => {
        if (!changed) {
          changed = true;
          return { status: 409, message: '支付金额已变化，请核对新的应付总额后再支付。' };
        }
        return { data: { type: 0, data: 'https://pay.example.test/qr' } };
      },
    }, theme);
    await expect(page.getByText('无效通道')).toHaveCount(0);
    await page.getByText('混合费率通道').click();
    await expect(page.locator('.grand-total')).toContainText('¥21.05');
    const pay = page.getByRole('button', { name: '立即支付' });
    await pay.click();
    await expect(page.getByText(/支付金额已变化/)).toBeVisible();
    await expect(page.locator('.grand-total')).toContainText('¥21.37');
    const requests = () => calls.filter(c => c.path === '/user/order/checkout').map(c => JSON.parse(c.body!));
    expect(requests()).toEqual([{ trade_no: 'demo', method: 8, expected_total: 2105 }]);
    await pay.click();
    await expect(page.getByAltText('支付二维码')).toBeVisible();
    expect(requests()[1]).toEqual({ trade_no: 'demo', method: 8, expected_total: 2137 });
  });

  test(theme + ' 浏览器拦截新窗口后可使用已取得的收银台链接，不重复提交支付 @mobile', async ({ page }) => {
    await page.addInitScript(() => { window.open = () => null; });
    const calls = await open(page, '/payment/demo', {
      '/user/order/detail': () => ({ data: dueOrder }),
      '/user/order/getPaymentMethod': () => ({ data: channels }),
      '/user/order/checkout': () => ({ data: { type: 1, data: 'https://pay.example.test/order' } }),
      '/user/order/check': () => ({ data: 0 }),
    }, theme);
    await expect(page.getByText('¥11.36')).toBeVisible();
    await page.getByRole('button', { name: '立即支付' }).click();
    const link = page.getByRole('link', { name: '继续支付' });
    await expect(link).toBeVisible();
    await expect(link).toHaveAttribute('href', 'https://pay.example.test/order');
    await expect(page.getByRole('button', { name: '立即支付' })).toHaveCount(0);
    await page.getByText('测试扫码').click();
    await expect(page.locator('.grand-total')).toContainText('¥10.99');
    await expect(link).toHaveCount(0);
    await expect(page.getByRole('button', { name: '立即支付' })).toBeEnabled();
    expect(calls.filter(c => c.path === '/user/order/checkout')).toHaveLength(1);
  });
}

test('已支付的历史单展示下单时保存的手续费，不用新费率重新计算 @mobile', async ({ page }) => {
  const calls = await open(page, '/payment/demo', {
    '/user/order/detail': () => ({ data: { ...dueOrder, total_amount: 2000, handling_amount: 100, status: 3 } }),
  });
  await expect(page.locator('.grand-total')).toContainText('¥21.00');
  await expect(page.locator('.pay-button')).toBeDisabled();
  expect(calls.some(c => c.path === '/user/order/getPaymentMethod')).toBe(false);
});

test('支付方式读取失败可以重新获取，扫码后短暂查询失败仍能等到成功 @mobile', async ({ page }) => {
  let loads = 0, polls = 0;
  const errors: string[] = [];
  page.on('pageerror', error => errors.push(error.message));
  page.on('console', message => { if (message.type() === 'error' && !message.text().startsWith('Failed to load resource')) errors.push(message.text()); });
  const calls = await open(page, '/payment/demo', {
    '/user/order/detail': () => ({ data: dueOrder }),
    '/user/order/getPaymentMethod': () => ++loads === 1 ? { status: 503 } : { data: channels },
    '/user/order/checkout': () => ({ data: { type: 0, data: 'https://pay.example.test/qr' } }),
    '/user/order/check': () => ++polls === 1 ? { status: 503 } : { data: polls === 2 ? 1 : 3 },
  });
  await expect(page.getByRole('button', { name: '立即支付' })).toBeDisabled();
  await page.getByText('重新加载支付方式').click();
  await page.getByRole('button', { name: '立即支付' }).click();
  await expect(page.getByAltText('支付二维码')).toHaveAttribute('src', /^data:image\/png/);
  await expect.poll(() => ({ polls, errors }), { timeout: 14_000 }).toEqual({ polls: 3, errors: [] });
  await expect(page.getByRole('dialog').getByText('支付成功')).toBeVisible();
  expect(errors).toEqual([]);
  await expect(page.getByAltText('支付二维码')).not.toBeVisible();
  expect(loads).toBe(2);
  expect(polls).toBe(3);
  expect(calls.filter(c => c.path === '/user/order/checkout')).toHaveLength(1);
});

test('取消待付款订单只能提交一次，并同步已退回的余额 @mobile', async ({ page }) => {
  let cancelled = false;
  let finish!: () => void;
  const pending = new Promise<void>(done => { finish = done; });
  const calls = await open(page, '/shop?tab=orders', {
    '/user/info': () => ({ data: { ...initial['/user/info'], balance: cancelled ? 888 : 0 } }),
    '/user/order/fetch': () => ({ data: [{ ...dueOrder, status: cancelled ? '2' : '0' }] }),
    '/user/order/cancel': async () => { await pending; cancelled = true; return { data: true }; },
  });
  const cancel = page.getByTitle('取消订单');
  await cancel.click();
  await expect(cancel).toBeDisabled();
  finish();
  await expect(page.locator('.orders-table').getByText('已取消')).toBeVisible();
  await expect.poll(() => calls.filter(c => c.path === '/user/info').length).toBe(2);
  await page.goto('https://panel.test/#/dashboard');
  await expect(page.getByText('¥8.88', { exact: true }).first()).toBeVisible();
  expect(calls.filter(c => c.path === '/user/order/cancel')).toHaveLength(1);
});

test('支付成功后返回仪表盘看到更新后的流量 @mobile', async ({ page }) => {
  let paid = false;
  const calls = await open(page, '/payment/demo', {
    '/user/order/checkout': () => { paid = true; return { data: { type: -1, data: true } }; },
    '/user/getSubscribe': () => ({ data: paid ? { ...active, u: 0, d: 0 } : active }),
  });
  await page.getByRole('button', { name: '确认开通' }).click();
  await page.getByRole('dialog').getByText('返回仪表盘').click();
  await expect(page.locator('.traffic-balance > strong')).toHaveText('10.0 GB');
  expect(calls.filter(c => c.path === '/user/order/checkout')).toHaveLength(1);
});

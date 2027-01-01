import { expect, test, type Locator, type Page, type Route } from '@playwright/test';
import { vpsFetch } from './vps-fixture';

// 用接口桩把页面跑起来，检查：能渲染、没有脚本错误、关键操作发出的请求参数与旧后台约定一致。


/** 新后台的下拉是 Ark UI 组件：点开触发按钮，再点对应的选项 */
async function pick(trigger: Locator, value: string) {
  await trigger.click();
  await trigger.page().locator(`[data-scope=select][data-part=content][data-state=open] [data-part=item][data-value="${value}"]`).click();
}

const NOW = Math.floor(Date.now() / 1000);

const users = [
  {
    id: 7, email: 'alice@example.com', uuid: 'u-7', token: 't7', invite_user_id: 2, invite_user: { id: 2, email: 'boss@example.com' },
    plan_id: 1, plan: { id: 1, name: '标准套餐' }, group_id: 1, group: { id: 1, name: '基础组' },
    transfer_enable: 100 * 1024 ** 3, u: 3 * 1024 ** 3, d: 7 * 1024 ** 3, speed_limit: null, device_limit: 3, online_count: 1,
    banned: 0, is_admin: 0, is_staff: 0, expired_at: NOW + 30 * 86400, balance: 12.5, commission_balance: 3, commission_type: 0,
    commission_rate: null, discount: null, remarks: '老客户', t: NOW - 60, last_login_at: NOW - 3600, next_reset_at: null, last_reset_at: null,
    subscribe_url: 'https://example.com/s/t7', created_at: NOW - 86400 * 40, updated_at: NOW,
  },
  {
    id: 8, email: 'bob@example.com', uuid: 'u-8', token: 't8', invite_user_id: null, invite_user: null,
    plan_id: null, plan: null, group_id: null, group: null, transfer_enable: 0, u: 0, d: 0, speed_limit: null, device_limit: null, online_count: 0,
    banned: 1, is_admin: 0, is_staff: 0, expired_at: null, balance: 0, commission_balance: 0, commission_type: 0,
    commission_rate: null, discount: null, remarks: null, t: null, last_login_at: null, next_reset_at: null, last_reset_at: null,
    subscribe_url: 'https://example.com/s/t8', created_at: NOW - 86400, updated_at: NOW,
  },
];

const orders = [
  { id: 1, user_id: 7, plan_id: 1, plan: { id: 1, name: '标准套餐' }, trade_no: 'aaaaaaaaaaaaaaaa1111', period: 'month_price', type: 1, status: 0, total_amount: 2500, commission_balance: 0, commission_status: 0, invite_user_id: null, created_at: NOW - 600, updated_at: NOW },
  { id: 2, user_id: 7, plan_id: 1, plan: { id: 1, name: '标准套餐' }, trade_no: 'bbbbbbbbbbbbbbbb2222', period: 'year_price', type: 2, status: 3, total_amount: 20000, commission_balance: 2000, commission_status: 0, invite_user_id: 2, created_at: NOW - 7200, updated_at: NOW },
];

const plans = [
  { id: 1, name: '标准套餐', group_id: 1, group: { id: 1, name: '基础组' }, prices: { monthly: 25, yearly: 200 }, transfer_enable: 100, speed_limit: null, device_limit: 3,
    capacity_limit: null, reset_traffic_method: null, tags: ['热门'], content: '', show: true, sell: true, renew: true, sort: 1, users_count: 5, active_users_count: 4 },
];

const nodes = [
  { id: 11, type: 'vless', name: '香港 01', code: null, host: 'hk1.example.com', port: 443, server_port: 443, group_ids: ['1'], groups: [{ id: 1, name: '基础组' }],
    route_ids: [], parent_id: null, machine_id: 3, tags: ['IPLC'], rate: '1', show: 1, enabled: true, sort: 1, u: 1024 ** 3, d: 2 * 1024 ** 3, transfer_enable: null,
    online: 6, is_online: 1, available_status: 2, last_check_at: NOW - 30, last_push_at: NOW - 30,
    rate_time_enable: false, rate_time_ranges: [], custom_outbounds: [], custom_routes: [], cert_config: null,
    protocol_settings: { tls: 1, network: 'ws', network_settings: { path: '/ws' }, flow: '', fixed_uuid: 'fixed-uuid-1', tls_settings: { server_name: 'hk1.example.com', allow_insecure: false, ech: { enabled: false } } } },
  { id: 12, type: 'trojan', name: '日本 02', code: 'jp2', host: 'jp2.example.com', port: 8443, server_port: 8443, group_ids: ['1'], groups: [{ id: 1, name: '基础组' }],
    route_ids: [], parent_id: 11, machine_id: null, tags: [], rate: '1.5', show: 0, enabled: true, sort: 2, u: 0, d: 0, transfer_enable: 0,
    online: 0, is_online: 0, available_status: 0, last_check_at: null, last_push_at: null },
];

const machines = [
  { id: 3, name: '香港机房 A', notes: 'CN2', is_active: true, last_seen_at: NOW - 20, servers_count: 1, created_at: NOW - 86400,
    load_status: { cpu: 37.5, mem: { total: 8 * 1024 ** 3, used: 6 * 1024 ** 3 }, disk: { total: 100 * 1024 ** 3, used: 20 * 1024 ** 3 }, updated_at: NOW - 20 } },
];

const routes = [{ id: 5, remarks: '屏蔽广告', match: ['geosite:category-ads-all'], action: 'block', action_value: null }];

const tickets = [
  { id: 31, user_id: 7, subject: '节点连不上', level: 2, status: 0, reply_status: 0, user: users[0], created_at: NOW - 7200, updated_at: NOW - 600 },
  { id: 32, user_id: 8, subject: '发票开具', level: 0, status: 1, reply_status: 1, user: users[1], created_at: NOW - 86400, updated_at: NOW - 80000 },
];
const notices = [
  { id: 41, title: '春节活动', content: '**全场八折**', img_url: null, tags: ['活动'], show: true, sort: 1, created_at: NOW - 86400, updated_at: NOW },
  { id: 42, title: '维护通知', content: '今晚维护', img_url: null, tags: [], show: false, sort: 2, created_at: NOW - 3600, updated_at: NOW },
];
const knowledge = [
  { id: 51, title: 'Windows 教程', category: '使用教程', show: true, updated_at: NOW - 3600 },
  { id: 52, title: '常见问题', category: '帮助', show: false, updated_at: NOW - 7200 },
];
const coupons = [
  { id: 61, code: 'NEWYEAR', name: '新年券', type: 2, value: 20, show: true, limit_use: 100, limit_use_with_user: 1, limit_plan_ids: ['1'], limit_period: ['monthly'], started_at: NOW - 86400, ended_at: NOW + 86400 * 6, created_at: NOW - 86400, effect: { orders: 38, paid: 91200, discount: 22800, users: 35, new_orders: 29 } },
  { id: 62, code: 'VIP50', name: '老客回归券', type: 1, value: 500, show: true, limit_use: null, limit_use_with_user: 1, limit_plan_ids: [], limit_period: [], started_at: NOW - 86400 * 10, ended_at: NOW + 86400 * 20, created_at: NOW - 86400 * 10, effect: { orders: 0, paid: 0, discount: 0, users: 0, new_orders: 0 } },
];

const timelineMock = [
  { type: 'admin', at: NOW - 600, title: 'admin@example.com 批量操作', detail: '延长到期 7 天', tone: 'warning', ref: null },
  { type: 'mail', at: NOW - 3600, title: '收到邮件：您的订阅将在 3 天后到期', detail: '', tone: 'neutral', ref: null },
  { type: 'ticket', at: NOW - 86400, title: '提交工单：香港节点晚上很慢', detail: '已回复', tone: 'warning', ref: '12' },
  { type: 'traffic_reset', at: NOW - 3 * 86400, title: '流量清零：按月重置', detail: '清零前已用 182.4 GB', tone: 'info', ref: null },
  { type: 'commission', at: NOW - 5 * 86400, title: '获得邀请佣金 ¥3.00', detail: '被邀请人 #30 下单 ¥30.00', tone: 'success', ref: 'T2' },
  { type: 'order', at: NOW - 12 * 86400, title: '续费 · 标准套餐 · 季付', detail: '¥88.00 · 已付款 · 用了优惠券，优惠 ¥12.00', tone: 'success', ref: '2026120209301158842' },
  { type: 'order', at: NOW - 40 * 86400, title: '新购 · 标准套餐 · 月付', detail: '¥30.00 · 已付款', tone: 'success', ref: '2026110509301158842' },
  { type: 'register', at: NOW - 40 * 86400 - 600, title: '注册账号', detail: '通过邀请注册（邀请人 #2）', tone: 'accent', ref: null },
];

function monthlyMock(year: number, today: { year: number; month: number }) {
  const months = year < today.year ? 12 : year === today.year ? today.month : 0;
  return Array.from({ length: months }, (_, i) => {
    const income = 2_800_000 + i * 180_000 + ((i * 37) % 5) * 90_000;
    const commission = Math.round(income * 0.08);
    return {
      month: `${year}-${String(i + 1).padStart(2, '0')}`, income, new: Math.round(income * 0.42), renew: Math.round(income * 0.46), upgrade: Math.round(income * 0.05), reset: Math.round(income * 0.07),
      orders: 610 + i * 21, paying_users: 540 + i * 18, first_payers: 160 + (i % 4) * 12, registered: 420 + (i % 5) * 30, discount: 120_000 + i * 4000, balance: 60_000 + i * 2500, commission, net: income - commission,
    };
  });
}

const giftTemplates = [
  { id: 71, name: '新人礼包', description: null, type: 1, status: true, conditions: [], rewards: { balance: 1000, transfer_enable: 10 * 1024 ** 3, random_rewards: [] }, limits: [], special_config: [], icon: null, background_image: null, theme_color: '#1890ff', sort: 0, created_at: NOW, updated_at: NOW },
];

function analyticsOverview(startDate: string, endDate: string) {
  const days: Array<{ date: string; new: number; renew: number; upgrade: number; reset: number }> = [];
  const d = new Date(`${startDate}T00:00:00`);
  const end = new Date(`${endDate}T00:00:00`);
  for (let i = 0; d <= end; i++, d.setDate(d.getDate() + 1)) {
    const date = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    days.push({ date, new: 52000 + Math.round(Math.sin(i / 3) * 12000) + i * 600, renew: 38000 + Math.round(Math.cos(i / 4) * 9000) + i * 400, upgrade: 9000 + (i % 5) * 2000, reset: 6000 + (i % 7) * 1200 });
  }
  const summary = (k: number) => ({ income: Math.round(3842000 * k), order_count: Math.round(1530 * k), paying_users: Math.round(1286 * k), arpu: 2988, registered: Math.round(2010 * k), converted: Math.round(436 * k), conversion_rate: 21.7 + (1 - k) * 10, commission: Math.round(312000 * k), commission_rate: 8.1, renewed: Math.round(281 * k), churned: Math.round(131 * k), renewal_rate: 68.2 - (1 - k) * 20 });
  return {
    current: summary(1), previous: summary(0.89), daily: days,
    by_plan: [
      { plan_id: 1, name: '标准套餐', period: 'monthly', amount: 1421000, count: 568 },
      { plan_id: 2, name: '高级套餐', period: 'quarterly', amount: 1006000, count: 201 },
      { plan_id: 3, name: '住宅 IP', period: 'monthly', amount: 693000, count: 231 },
      { plan_id: 1, name: '标准套餐', period: 'yearly', amount: 486000, count: 27 },
      { plan_id: null, name: '流量重置包', period: 'reset_traffic', amount: 236000, count: 236 },
    ],
    by_payment: [
      { payment_id: 1, name: '支付宝', amount: 2728000, count: 1102 },
      { payment_id: 2, name: 'USDT', amount: 845000, count: 301 },
      { payment_id: null, name: '余额或后台开通', amount: 269000, count: 127 },
    ],
  };
}

function analyticsRetention() {
  const days = Array.from({ length: 30 }, (_, i) => {
    const d = new Date();
    d.setDate(d.getDate() + i);
    const date = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    return { date, count: Math.round(6 + Math.abs(Math.sin(i * 1.7)) * 22 + (i % 7 === 0 ? 14 : 0)) };
  });
  const month = (k: number) => { const d = new Date(); d.setDate(1); d.setMonth(d.getMonth() - k); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`; };
  return {
    calendar: { days, within_7: 96, within_7_remind: 81 },
    cohorts: [
      { month: month(5), users: 388, rates: { 1: 74.2, 2: 61.3, 3: 55.9, 6: 41.0 }, eligible: { 1: 388, 2: 388, 3: 388, 6: 120 } },
      { month: month(4), users: 412, rates: { 1: 71.4, 2: 58.0, 3: 49.3, 6: null }, eligible: { 1: 412, 2: 412, 3: 412, 6: 0 } },
      { month: month(3), users: 468, rates: { 1: 69.0, 2: 55.1, 3: 47.8, 6: null }, eligible: { 1: 468, 2: 468, 3: 300, 6: 0 } },
      { month: month(2), users: 503, rates: { 1: 72.6, 2: 57.4, 3: null, 6: null }, eligible: { 1: 503, 2: 260, 3: 0, 6: 0 } },
      { month: month(1), users: 476, rates: { 1: 70.1, 2: null, 3: null, 6: null }, eligible: { 1: 240, 2: 0, 3: 0, 6: 0 } },
      { month: month(0), users: 221, rates: { 1: null, 2: null, 3: null, 6: null }, eligible: { 1: 0, 2: 0, 3: 0, 6: 0 } },
    ],
  };
}

const churnRows = [
  { id: 201, email: 'li***@gmail.com', plan_id: 2, plan_name: '高级套餐', expired_at: NOW - 3 * 86400, total_paid: 35600, paid_count: 4, last_paid_at: NOW - 95 * 86400 },
  { id: 202, email: 'wang@qq.com', plan_id: 1, plan_name: '标准套餐', expired_at: NOW - 5 * 86400, total_paid: 15000, paid_count: 6, last_paid_at: NOW - 35 * 86400 },
  { id: 203, email: 'chen@outlook.com', plan_id: 3, plan_name: '住宅 IP', expired_at: NOW - 9 * 86400, total_paid: 8800, paid_count: 1, last_paid_at: NOW - 39 * 86400 },
  { id: 204, email: 'zhao@163.com', plan_id: null, plan_name: null, expired_at: NOW - 12 * 86400, total_paid: 4500, paid_count: 1, last_paid_at: NOW - 42 * 86400 },
];


function analyticsFunnel(startDate: string, endDate: string) {
  const days = Math.round((Number(new Date(endDate)) - Number(new Date(startDate))) / 86400000) + 1;
  return {
    groups: {
      all: { registered: 486, paid: 172, paid_7d: 131, repeat: 64 },
      invite: { registered: 138, paid: 61, paid_7d: 49, repeat: 27 },
      organic: { registered: 348, paid: 111, paid_7d: 82, repeat: 37 },
    },
    median_days_to_first: 0.4,
    same_day_share: 58.1,
    daily: Array.from({ length: days }, (_, i) => ({ date: startDate, registered: 10 + (i % 7), converted: 3 + (i % 4) })),
  };
}

function serverTrend() {
  const hourStart = NOW - (NOW % 3600) - 23 * 3600;
  const wave = (base: number, amp: number) => Array.from({ length: 24 }, (_, i) => Math.round(base + amp * Math.sin(((i + 6) / 24) * Math.PI * 2) + amp));
  const days = (base: number) => Array.from({ length: 14 }, (_, i) => Math.round((base + ((i * 37) % 11) * base * 0.08) * 1024 ** 3));
  const node = (o: Partial<Record<string, unknown>>) => ({
    type: 'vless', parent_id: null, enabled: true, is_online: 1, last_check_at: NOW - 20, samples_7d: 2016, offline_minutes_7d: 0,
    u: 0, d: 0, transfer_enable: 0, ...o,
  });
  const mk = (id: number, name: string, base: number, onl: number, extra: Record<string, unknown> = {}) => {
    const t14 = days(base);
    return node({ id, name, online: onl, online_24h: wave(onl * 0.6, onl * 0.35), traffic_14d: t14, traffic_today: t14[13], traffic_7d: t14.slice(7).reduce((a, b) => a + b, 0), traffic_month: t14.reduce((a, b) => a + b, 0), ...extra });
  };
  return {
    hour_start: hourStart,
    day_start: NOW - (NOW % 86400) - 13 * 86400,
    nodes: [
      mk(1, '香港 01 · IPLC', 180, 62, { u: 300 * 1024 ** 3, d: 1620 * 1024 ** 3, transfer_enable: 2048 * 1024 ** 3 }),
      mk(2, '日本 东京 02', 120, 41, { offline_minutes_7d: 35 }),
      mk(3, '美国 洛杉矶 住宅', 60, 18, { type: 'trojan', u: 80 * 1024 ** 3, d: 300 * 1024 ** 3, transfer_enable: 1024 * 1024 ** 3 }),
      mk(4, '新加坡 03', 75, 0, { is_online: 0, last_check_at: NOW - 2 * 3600, offline_minutes_7d: 185, online_24h: [...wave(12, 6).slice(0, 22), null, null] }),
      mk(5, '香港 01 · 备用端口', 30, 62, { parent_id: 1, type: 'vmess' }),
    ],
  };
}

const alertsMock = [
  { key: 'server_traffic', level: 'warning', title: '1 个节点流量将用完', detail: '已用流量达到节点流量上限的 90%，用完后节点会被停用。', count: 1, link: '/server-trend', items: ['香港 01 · IPLC 已用 94%'] },
  { key: 'mail_failed', level: 'warning', title: '近 24 小时 3 封邮件发送失败', detail: '共发送 128 封。验证码邮件失败会直接导致用户无法注册。', count: 3, link: '/mail-log', items: [] },
  { key: 'ticket_waiting', level: 'warning', title: '2 个工单超过 24 小时未回复', detail: '', count: 2, link: '/tickets', items: [] },
  { key: 'commission_pending', level: 'info', title: '5 笔佣金待确认', detail: '已关闭佣金自动确认，需要手动确认后才会发放。', count: 5, link: '/commission', items: [] },
];

interface Captured { path: string; body: any }

async function mockApi(page: Page): Promise<Captured[] & { gets: Array<{ path: string; query: Record<string, string> }> }> {
  const captured = [] as unknown as Captured[] & { gets: Array<{ path: string; query: Record<string, string> }> };
  captured.gets = [];
  await page.route('**/admin/plugin-assets/subscription_lifecycle/admin.js', (route) => route.fulfill({
    status: 200,
    contentType: 'application/javascript',
    body: `(() => {
      const script = document.getElementById('subscription-lifecycle-admin-script');
      if (!script) return;
      const CODE = 'subscription_lifecycle';
      const NAME = '订阅生命周期与拉取记录';
      const augment = () => {
        let card = null;
        let config = null;
        const candidates = [...document.querySelectorAll('code,span,p,h1,h2,h3,div')]
          .filter((node) => (node.textContent || '').trim() === CODE || (node.textContent || '').trim() === NAME);
        for (const candidate of candidates) {
          let current = candidate;
          for (let depth = 0; current && depth < 12; depth++, current = current.parentElement) {
            const text = current.textContent || '';
            if (!text.includes(CODE) && !text.includes(NAME)) continue;
            const found = [...current.querySelectorAll('button,[role="button"]')]
              .find((button) => /^(配置|Configure|Config|Settings)$/i.test((button.textContent || '').trim()));
            if (found) { card = current; config = found; break; }
          }
          if (config) break;
        }
        if (!config) return;
        if (!card || card.querySelector('[data-subscription-lifecycle="entry"]')) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.subscriptionLifecycle = 'entry';
        button.className = 'sl-native-entry';
        button.textContent = '管理';
        button.addEventListener('click', async () => {
          const response = await fetch(script.dataset.apiBase + '/ping', { headers: { Accept: 'application/json' } });
          window.__subscriptionLifecycleTestResult = await response.json();
        });
        config.parentElement.append(button);
      };
      new MutationObserver(augment).observe(document.body, { childList: true, subtree: true });
      augment();
    })();`,
  }));
  await page.route('**/admin/plugin-assets/subscription_lifecycle/admin.css', (route) => route.fulfill({
    status: 200,
    contentType: 'text/css',
    body: '[data-subscription-lifecycle="entry"] { border: 1px solid currentColor; }',
  }));
  await page.route('**/api/v2/**', async (route: Route) => {
    const req = route.request();
    const url = new URL(req.url());
    const path = url.pathname.replace('/api/v2', '').replace(/^\/admin/, '');
    let body: any = null;
    try {
      body = req.postData() ? JSON.parse(req.postData()!) : null;
    } catch {
      body = req.postData(); // 上传文件（multipart）
    }
    if (req.method() === 'POST') captured.push({ path, body });
    else captured.gets.push({ path, query: Object.fromEntries(url.searchParams) });
    const json = (data: unknown) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(data) });
    switch (path) {
      case '/passport/auth/login':
        return json({ data: { auth_data: 'Bearer test-token', is_admin: true } });
      case '/user/info':
        return json({ data: { email: 'admin@example.com' } });
      case '/stat/getStats':
        return json({ data: {
          todayIncome: 12300, dayIncomeGrowth: 12.5, currentMonthIncome: 456700, lastMonthIncome: 400000, monthIncomeGrowth: 14, lastMonthIncomeGrowth: 0,
          currentMonthCommissionPayout: 1000, lastMonthCommissionPayout: 800, commissionGrowth: 25, commissionPendingTotal: 2,
          currentMonthNewUsers: 12, totalUsers: 340, activeUsers: 210, userGrowth: -5, onlineUsers: 33, onlineDevices: 51,
          ticketPendingTotal: 1, onlineNodes: 4,
          todayTraffic: { upload: 1, download: 2, total: 3 * 1024 ** 3 }, monthTraffic: { upload: 1, download: 2, total: 80 * 1024 ** 3 }, totalTraffic: { upload: 1, download: 2, total: 900 * 1024 ** 3 },
        } });
      case '/stat/getOrder':
        return json({ data: { list: [
          { date: '2026-12-01', paid_total: 10000, paid_count: 3, commission_total: 500, commission_count: 1 },
          { date: '2026-12-02', paid_total: 25000, paid_count: 6, commission_total: 0, commission_count: 0 },
        ], summary: { paid_total: 35000, paid_count: 9, avg_paid_amount: 3888.89, commission_total: 500, commission_rate: 1.43 } } });
      case '/stat/getTrafficRank':
        return json({ data: [{ id: '1', name: '香港 01', value: 5 * 1024 ** 3, change: 10 }] });
      case '/analytics/overview':
        return json({ data: analyticsOverview(url.searchParams.get('start_date')!, url.searchParams.get('end_date')!) });
      case '/analytics/retention':
        return json({ data: analyticsRetention() });
      case '/analytics/churn':
        if (url.searchParams.get('ids_only')) return json({ data: churnRows.map((r) => r.id) });
        return json({ data: { data: churnRows, total: churnRows.length } });
      case '/analytics/funnel':
        return json({ data: analyticsFunnel(url.searchParams.get('start_date')!, url.searchParams.get('end_date')!) });
      case '/server/trend/overview':
        return json({ data: serverTrend() });
      case '/alert/fetch':
        return json({ data: alertsMock });
      case '/vps/fetch':
        return json({ data: vpsFetch() });
      case '/vps/save':
        return json({ data: { id: body?.id ?? 99 } });
      case '/user/operations':
        return json({ data: {
          items: [users[0], { ...users[1], is_staff: 1 }, { ...users[0], id: 9, email: 'manager@example.com', is_admin: 1 }],
          total: 3, plans, reminders: { available: true, enabled: false, days: 3 },
        } });
      case '/user/reminders':
        return json({ data: body.preview ? { advance: 4, today: 2 } : true });
      case '/user/timeline':
        return json({ data: timelineMock });
      case '/analytics/monthly': {
        // Use the dashboard's clock and time zone, even when the runner is still in the previous year.
        const today = await page.evaluate(() => {
          const date = new Date();
          return { year: date.getFullYear(), month: date.getMonth() + 1 };
        });
        return json({ data: monthlyMock(Number(url.searchParams.get('year')), today) });
      }
      case '/user/batchUpdate':
        return json({ data: body.confirmation ? { matched: 2, updated: 2 } : { matched: 2, confirmation: 'a'.repeat(64) } });
      case '/admin-theme':
        return json({ themes: ['default', 'minimal'], selected: 'minimal' });
      case '/risk/shared':
        return json({ data: [{ id: 7, email: 'alice@example.com', plan_name: '标准套餐', banned: 0, device_limit: 2, threshold: 2, peak: 6, peak_date: '2026-12-14', peak_at: NOW - 3600, over_days: 5, ips: ['1.2.3.4', '5.6.7.8', '9.9.9.9', '10.0.0.1', '36.112.3.4', '120.1.1.1'], subnets: 6, online_count: 4 }] });
      case '/risk/traffic':
        return json({ data: [{ id: 8, email: 'bob@example.com', plan_name: null, banned: 0, speed_limit: null, day_usage: 80 * 1024 ** 3, avg_7d: 2 * 1024 ** 3, ratio: 40, transfer_enable: 200 * 1024 ** 3, used: 120 * 1024 ** 3 }] });
      case '/risk/invite':
        return json({ data: [
          { id: 2, email: 'boss@example.com', banned: 0, invitees: 12, paid_invitees: 0, same_ip_max: 9, same_as_inviter: 3, ip_known: 12, rewards: 0, commission: 0, flags: ['same_ip', 'inviter_ip', 'no_pay'] },
          { id: 7, email: 'alice@example.com', banned: 0, invitees: 4, paid_invitees: 3, same_ip_max: 1, same_as_inviter: 0, ip_known: 4, rewards: 3, commission: 1500, flags: [] },
        ] });
      case '/risk/register-ip':
        return json({ data: [{ ip: '5.5.5.5', count: 9, first_at: NOW - 86400 * 3, last_at: NOW - 3600, paid: 0, invited: 9, inviter_ids: [2], banned: 0, users: [{ id: 30, email: 'a1@mail.com', banned: 0 }, { id: 31, email: 'a2@mail.com', banned: 0 }, { id: 32, email: 'a3@mail.com', banned: 0 }, { id: 33, email: 'a4@mail.com', banned: 0 }] }] });
      case '/system/getQueueStats':
        return json({ data: { status: true, jobsPerMinute: 3, recentJobs: 10, failedJobs: 0, processes: 2, periods: { recentJobs: 60, failedJobs: 10080 } } });
      case '/plan/fetch':
        return json({ data: plans });
      case '/server/group/fetch':
        return json({ data: [{ id: 1, name: '基础组', users_count: 5, server_count: 2 }] });
      case '/server/manage/getNodes':
        return json({ data: nodes });
      case '/server/machine/fetch':
        return json({ data: machines });
      case '/server/machine/save':
        return json({ data: body.id ? true : { id: 4, token: 'tok-new', install_command: 'curl -fsSL x | sudo bash -s -- --token tok-new' } });
      case '/server/machine/nodes':
        return json({ data: [] });
      case '/server/machine/history':
        return json({ data: [] });
      case '/server/route/fetch':
        return json({ data: routes });
      case '/user/fetch': {
        const idFilter = body?.filter?.find((f: any) => f.id === 'id');
        let list = users;
        if (idFilter && typeof idFilter.value === 'string') list = users.filter((u) => `eq:${u.id}` === idFilter.value);
        if (idFilter && Array.isArray(idFilter.value)) list = users.filter((u) => idFilter.value.includes(u.id));
        return json({ data: list, total: list.length });
      }
      case '/order/fetch':
        return json({ data: orders, total: orders.length });
      case '/order/detail':
        return json({ data: { ...orders.find((o) => o.id === body.id), user: { id: 7, email: 'alice@example.com' } } });
      case '/order/assign':
        return json({ data: 'newtradeno' });
      case '/ticket/fetch':
        if (url.searchParams.get('id')) {
          const t = tickets.find((x) => String(x.id) === url.searchParams.get('id'))!;
          return json({ data: { ...t, messages: [
            { id: 1, ticket_id: t.id, user_id: t.user_id, message: '香港节点一直超时', is_from_admin: false, is_from_user: true, created_at: NOW - 7200 },
            { id: 2, ticket_id: t.id, user_id: 1, message: '请问用的是哪个客户端？', is_from_admin: true, is_from_user: false, created_at: NOW - 3600 },
          ] } });
        }
        return json({ data: tickets, total: tickets.length });
      case '/notice/fetch':
        return json({ data: notices });
      case '/knowledge/fetch':
        if (url.searchParams.get('id')) return json({ data: { ...knowledge[0], language: 'zh-CN', body: '# 第一步\n下载客户端' } });
        return json({ data: knowledge });
      case '/coupon/fetch':
        return json({ data: coupons, total: coupons.length });
      case '/coupon/update':
        return json({ status: 'success', data: true });
      case '/gift-card/templates':
        return json({ data: giftTemplates, total: 1, current_page: 1, last_page: 1, per_page: 1000 });
      case '/gift-card/codes':
        return json({ data: [{ id: 81, template_id: 71, template: giftTemplates[0], code: 'GCABC123', batch_id: 'batch-1', status: 0, user_id: null, user: null, used_at: null, expires_at: null, usage_count: 0, max_usage: 1, created_at: NOW }], total: 1, current_page: 1, last_page: 1, per_page: 20 });
      case '/gift-card/generate-codes':
        return json({ data: { batch_id: 'batch-2', count: body.count, message: '生成成功' } });
      case '/traffic-reset/logs':
        return json({ data: [{ id: 91, user_id: 7, user_email: 'alice@example.com', reset_type: 'manual', reset_type_name: '手动重置', reset_time: new Date().toISOString(), old_traffic: { upload: 1024 ** 3, download: 4 * 1024 ** 3, total: 5 * 1024 ** 3, formatted: '5 GB' }, new_traffic: { upload: 0, download: 0, total: 0, formatted: '0 B' }, trigger_source: 'manual', trigger_source_name: '手动触发', metadata: { reason: '用户反馈' } }], pagination: { current_page: 1, last_page: 1, per_page: 20, total: 1 } });
      case '/traffic-reset/stats':
        return json({ data: { total_resets: 3, auto_resets: 1, manual_resets: 1, cron_resets: 1 } });
      case '/config/fetch': {
        const all: Record<string, unknown> = {
          site: { app_name: 'Xboard', app_description: 'best', app_url: 'https://a.example.com', logo: null, force_https: 0, stop_register: 0, subscribe_url: null, tos_url: null, try_out_plan_id: 0, try_out_hour: 1, currency: 'CNY', currency_symbol: '¥', ticket_must_wait_reply: false },
          safe: { email_verify: false, safe_mode_enable: false, secure_path: 'admin', email_whitelist_enable: false, email_whitelist_suffix: ['gmail.com'], email_gmail_limit_enable: false, captcha_enable: true, captcha_type: 'turnstile', recaptcha_key: '', recaptcha_site_key: '', recaptcha_v3_secret_key: '', recaptcha_v3_site_key: '', recaptcha_v3_score_threshold: 0.5, turnstile_secret_key: '****************', turnstile_site_key: 'site-old', register_limit_by_ip_enable: false, register_limit_count: 3, register_limit_expire: 60, password_limit_enable: true, password_limit_count: 5, password_limit_expire: 60, recaptcha_enable: true },
          invite: { invite_force: false, invite_commission: 10, invite_gen_limit: 5, invite_never_expire: false, commission_first_time_enable: true, commission_auto_check_enable: true, commission_withdraw_limit: 100, commission_withdraw_method: ['支付宝', 'USDT'], withdraw_close_enable: false, commission_distribution_enable: false, commission_distribution_l1: null, commission_distribution_l2: null, commission_distribution_l3: null },
          subscribe: { plan_change_enable: true, reset_traffic_method: 0, surplus_enable: true, new_order_event_id: 0, renew_order_event_id: 0, change_order_event_id: 0, show_info_to_server_enable: false, show_protocol_to_server_enable: false, default_remind_expire: true, default_remind_traffic: true, subscribe_path: 's' },
          server: { server_token: '****************', server_pull_interval: 60, server_push_interval: 60, expiry_remove_enable: true, expiry_grace_seconds: 60, device_limit_mode: 0, server_ws_enable: true, server_ws_url: '' },
          email: { email_host: null, email_port: null, email_username: null, email_password: '', email_encryption: null, email_from_address: null, remind_mail_enable: false },
          telegram: { telegram_bot_enable: false, telegram_bot_token: '', telegram_webhook_url: null, telegram_discuss_link: null },
          app: { windows_version: '', windows_download_url: '', macos_version: '', macos_download_url: '', android_version: '', android_download_url: '' },
          subscribe_ua: { rules: 'sample=clashmeta', templates: ['clashmeta', 'loon', 'singbox'] },
          subscribe_template: { subscribe_template_singbox: '{"outbounds":[]}', subscribe_template_clash: 'mixed-port: 7890', subscribe_template_clashmeta: 'a', subscribe_template_stash: 'b', subscribe_template_surge: 'c', subscribe_template_surfboard: 'd', subscribe_template_loon: '[Proxy]\n{{PROXIES}}' },
        };
        const key = url.searchParams.get('key');
        return json({ data: key ? { [key]: all[key] } : all });
      }
      case '/payment/fetch':
        return json({ data: [
          { id: 1, uuid: 'u1', payment: 'EPay', name: '支付宝', icon: null, config: { url: 'https://pay.example.com', pid: '1001', api_version: 'v1', key: '****************' }, notify_domain: null, notify_url: 'https://a.example.com/api/v1/guest/payment/notify/EPay/u1', handling_fee_fixed: 29, handling_fee_percent: '1.50', enable: true, sort: 1 },
          { id: 2, uuid: 'u2', payment: 'EPay', name: '微信支付', icon: null, config: {}, notify_domain: null, notify_url: 'https://a.example.com/api/v1/guest/payment/notify/EPay/u2', handling_fee_fixed: null, handling_fee_percent: null, enable: false, sort: 2 },
        ] });
      case '/payment/getPaymentMethods':
        return json({ data: ['EPay'] });
      case '/payment/getPaymentForm':
        return json({ data: {
          url: { type: 'string', label: '支付网关地址', placeholder: '', description: '', value: body.id ? 'https://pay.example.com' : '', options: [] },
          pid: { type: 'string', label: '商户ID', placeholder: '', description: '', value: body.id ? '1001' : '', options: [] },
          api_version: { type: 'select', label: '认证版本', value: 'v1', options: [{ value: 'v1', label: 'V1' }, { value: 'v2', label: 'V2' }] },
          merchant_private_key: { type: 'text', label: 'V2 商户私钥', value: '' },
          platform_public_key: { type: 'text', label: 'V2 平台公钥', value: '' },
          key: { type: 'string', label: '通信密钥', placeholder: '', description: '', value: body.id ? '****************' : '', options: [] },
        } });
      case '/plugin/getPlugins':
        return json({ data: [
          { code: 'telegram', name: 'Telegram Bot 集成', version: '1.0.1', description: 'Telegram Bot 消息处理', author: 'XBoard Team', type: 'feature', is_installed: true, is_enabled: true, is_protected: true, can_be_deleted: false, config: {}, actions: [{ id: 'test-connection', label: '测试连接', description: '检查当前插件配置', target: '/plugin/telegram/test', method: 'POST', kind: 'request', payload: {} }], readme: '# 说明', need_upgrade: false },
          { code: 'epay', name: 'EPay', version: '1.0.0', description: '易支付', author: 'XBoard', type: 'payment', is_installed: false, is_enabled: false, is_protected: true, can_be_deleted: false, config: {}, readme: '', need_upgrade: false },
          { code: 'subscription_lifecycle', name: '订阅生命周期与拉取记录', version: '1.7.3', description: '订阅生命周期管理', author: 'Furina Cloud', type: 'feature', is_installed: true, is_enabled: true, is_protected: false, can_be_deleted: true, config: {}, admin_assets: { script: '/admin/plugin-assets/subscription_lifecycle/admin.js', style: '/admin/plugin-assets/subscription_lifecycle/admin.css', script_id: 'subscription-lifecycle-admin-script', api_base: '/api/v2/admin/plugin/subscription_lifecycle' }, readme: '', need_upgrade: false },
        ] });
      case '/plugin/config':
        if (req.method() === 'POST') return json({ message: '配置更新成功' });
        return json({ data: {
          enable_ticket_notify: { type: 'boolean', label: '开启工单通知', description: '', value: true, options: [] },
          start_welcome_title: { type: 'string', label: '欢迎标题', description: '', value: '欢迎', options: [] },
        }, actions: [{ id: 'test-connection', label: '测试连接', description: '检查当前插件配置', target: '/plugin/telegram/test', method: 'POST', kind: 'request', payload: {} }] });
      case '/plugin/telegram/test':
        return json({ message: '连接正常' });
      case '/plugin/subscription_lifecycle/ping':
        return json({ message: '管理入口调用成功' });
      case '/plugin/install':
        return json({ message: '插件安装成功' });
      case '/theme/getThemes':
        return json({ data: { active: 'Xboard', themes: { Xboard: { name: 'Xboard', description: '默认主题', version: '1.0.0', images: '', can_delete: false, is_system: true, configs: [{ label: '主题色', field_name: 'theme_color', field_type: 'select', select_options: { default: '默认', blue: '蓝色' }, default_value: 'default' }, { label: '背景', field_name: 'background_url', field_type: 'input' }] } } } });
      case '/theme/getThemeConfig':
        return json({ data: { theme_color: 'default', background_url: '' } });
      case '/mail/template/list':
        return json({ data: [{ name: 'verify', label: '邮箱验证码', customized: false, subject: null, updated_at: null }, { name: 'notify', label: '站点通知', customized: true, subject: '通知', updated_at: NOW }, { name: 'trialUpgrade', label: '体验包升级（流量 80%）', customized: false, subject: null, updated_at: null }] });
      case '/mail/template/get':
        return json({ data: { name: url.searchParams.get('name'), label: '邮箱验证码', required_vars: ['code'], optional_vars: ['name', 'url'], customized: false, subject: 'Xboard - 邮箱验证码', content: '<p>您的验证码是：{{code}}</p>' } });
      case '/system/getSystemStatus':
        return json({ data: { schedule: true, horizon: false, schedule_last_runtime: NOW - 30 } });
      case '/system/getQueueWorkload':
        return json({ data: [{ name: 'default', length: 3, wait: 1, processes: 2 }] });
      case '/system/getQueueMasters':
        return json({ data: [{ name: 'xboard-master', pid: 1234, status: 'running', supervisors: [] }] });
      case '/system/getHorizonFailedJobs':
        return json({ data: [{ id: 'job-1', queue: 'send_email', name: 'App\\Jobs\\SendEmailJob', exception: 'Connection refused\n#0 trace', payload: '{"a":1}', failed_at: String(NOW - 60) }], total: 1, current: 1, page_size: 20 });
      case '/system/getAuditLog':
        return json({ data: [{ id: 1, admin_id: 1, admin: { id: 1, email: 'admin@example.com' }, action: 'payment.save', method: 'POST', uri: '/api/v2/admin/payment/save', request_data: '{"name":"支付宝"}', ip: '127.0.0.1', created_at: NOW }], total: 1 });
      default:
        return json({ data: true });
    }
  });
  return captured;
}

function collectErrors(page: Page): string[] {
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message));
  page.on('console', (m) => {
    if (m.type() === 'error') errors.push(m.text());
  });
  return errors;
}

async function login(page: Page) {
  await page.goto('/assets/admin-next/');
  await page.getByLabel('邮箱').fill('admin@example.com');
  await page.getByLabel('密码', { exact: true }).fill('secret123');
  await page.getByRole('button', { name: '登录' }).click();
  await expect(page.getByRole('heading', { name: '仪表盘' })).toBeVisible();
}

test('登录后仪表盘正常显示 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  expect(captured[0]).toEqual({ path: '/passport/auth/login', body: { email: 'admin@example.com', password: 'secret123' } });
  await expect(page.getByText('¥4567.00')).toBeVisible();
  await expect(page.getByText('香港 01').first()).toBeVisible();
  // 登录态与旧后台共用同一个 localStorage 键
  const stored = await page.evaluate(() => JSON.parse(localStorage.getItem('XBOARD_ACCESS_TOKEN') || '{}'));
  expect(stored.value).toBe('Bearer test-token');
  expect(errors).toEqual([]);
});

test('仪表盘刷新全部卡片，排行失败能重试并保留天数 @mobile', async ({ page }) => {
  await mockApi(page);
  let failOnce = true;
  await page.route('**/stat/getTrafficRank**', async (route) => {
    const params = new URL(route.request().url()).searchParams;
    if (params.get('type') === 'node' && params.get('days') === '1' && failOnce) {
      failOnce = false;
      return route.fulfill({ status: 503, json: { message: '稍后重试' } });
    }
    return route.fallback();
  });
  await login(page);
  const node = page.locator('section.card').filter({ hasText: '节点流量排行' });
  await expect(node.getByText('香港 01')).toBeVisible();
  await node.getByRole('radio', { name: '今天' }).click();
  await expect(node.getByText('流量排行加载失败')).toBeVisible();
  await expect(node.getByText('香港 01')).toHaveCount(0);
  await node.getByRole('button', { name: '重试' }).click();
  await expect(node.getByText('香港 01')).toBeVisible();
  const chart = page.locator('.chart-card');
  await chart.getByRole('radio', { name: '90天' }).click();
  await expect(chart.getByRole('img', { name: '趋势图' })).toBeVisible();
  const requests: URL[] = [];
  page.on('request', (r) => requests.push(new URL(r.url())));
  await page.locator('.page-hero').getByRole('button', { name: '刷新' }).click();
  await expect.poll(() => requests.filter((u) => u.pathname.endsWith('/stat/getOrder')).length).toBe(2);
  for (const path of ['/stat/getStats', '/system/getQueueStats', '/alert/fetch']) {
    await expect.poll(() => requests.some((u) => u.pathname.endsWith(path))).toBe(true);
  }
  await expect.poll(() => requests.filter((u) => u.pathname.endsWith('/stat/getTrafficRank'))
    .map((u) => [u.searchParams.get('type'), u.searchParams.get('days')]).sort())
    .toEqual([['node', '1'], ['user', '7']]);
  await expect(node.getByRole('radio', { name: '今天' })).toBeChecked();
  await expect(chart.getByRole('radio', { name: '90天' })).toBeChecked();
});

for (const blocked of ['读写', '写入']) {
  test(`浏览器限制本地存储${blocked}时可登录、切换风格和退出`, async ({ page }) => {
    await page.addInitScript((mode) => {
      if (mode === '读写') {
        Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('blocked', 'SecurityError'); } });
      } else {
        Storage.prototype.setItem = () => { throw new DOMException('full', 'QuotaExceededError'); };
      }
    }, blocked);
    const errors = collectErrors(page);
    await mockApi(page);
    const stats = page.waitForRequest('**/stat/getStats');
    await login(page);
    expect((await stats).headers().authorization).toBe('Bearer test-token');
    await page.getByRole('button', { name: '切换界面风格' }).click();
    await page.getByRole('menuitem', { name: /暗色科技/ }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await page.getByRole('button', { name: '退出登录' }).click();
    await expect(page.getByLabel('邮箱')).toBeVisible();
    expect(errors).toEqual([]);
  });
}

test('更新优惠券时不能把代理错误页当成成功的空响应', async ({ page }) => {
  await mockApi(page);
  await page.route('**/coupon/update', (route) => route.fulfill({ contentType: 'text/html', body: '<html>系统维护中</html>' }));
  await login(page);
  await page.goto('/assets/admin-next/#/coupons');
  const toggle = page.getByRole('switch', { name: '新年券 启用' });
  await page.locator('label.switch').filter({ has: toggle }).click();
  await expect(page.getByText('服务器返回了无法解析的内容')).toBeVisible();
  await expect(toggle).toBeChecked();
  await expect(page.getByText('已停用')).toHaveCount(0);
});

test('优惠券空响应必须回读核实，未写入时保留原开关 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/coupons');
  const toggle = page.getByRole('switch', { name: '新年券 启用' });
  await expect(toggle).toBeChecked();
  let attempts = 0;
  await page.route('**/coupon/update', (route) => {
    attempts++;
    return route.fulfill({ status: 200, body: '' });
  });
  await page.route('**/coupon/fetch', (route) => {
    const rows = coupons.map(c => c.id === 61 && attempts > 1 ? { ...c, show: false } : c);
    return route.fulfill({ json: { data: rows, total: rows.length } });
  });
  const label = page.locator('label.switch').filter({ has: toggle });
  await label.click();
  await expect(page.getByText('未能确认保存结果，请刷新后核对')).toBeVisible();
  await expect(toggle).toBeChecked();
  await expect(page.getByText('已停用')).toHaveCount(0);
  await label.click();
  await expect(page.getByText('已停用')).toBeVisible();
  await expect(toggle).not.toBeChecked();
  expect(attempts).toBe(2);
});

test('导出用户时不能把错误页保存为 CSV', async ({ page }) => {
  await mockApi(page);
  await page.route('**/user/dumpCSV', (route) => route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><title>系统维护中</title>' }));
  const downloads: string[] = [];
  page.on('download', (d) => downloads.push(d.suggestedFilename()));
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await page.getByText('批量操作', { exact: true }).click();
  await page.getByRole('menuitem', { name: /导出 CSV/ }).click();
  await expect(page.getByText('服务器未返回有效的导出文件')).toBeVisible();
  expect(downloads).toEqual([]);
});

test('填 1 时保留自定义券码，多张冲突和重复码可在原表单修正 @mobile', async ({ page }) => {
  await mockApi(page);
  const writes: unknown[] = [];
  await page.route('**/coupon/generate', (route) => {
    writes.push(route.request().postDataJSON());
    if (writes.length === 1) return route.fulfill({
      status: 422, json: { errors: { code: ['券码已存在，请换一个券码'] } },
    });
    return route.fulfill({ json: { status: 'success', data: true } });
  });
  await login(page);
  await page.goto('/assets/admin-next/#/coupons');
  await page.getByRole('button', { name: '添加优惠券' }).click();
  const drawer = page.locator('.drawer');
  const code = drawer.getByRole('textbox', { name: /自定义券码/ });
  await expect(code).toBeInViewport();
  await drawer.locator('label:has-text("优惠券名称") input').fill('测试单张');
  await drawer.locator('label:has-text("优惠金额") input').fill('2.5');
  const quantity = drawer.locator('label:has-text("批量生成数量") input');
  await quantity.fill('2');
  await code.fill('NEWYEAR');
  await drawer.getByRole('button', { name: '批量生成', exact: true }).click();
  await expect(drawer.getByRole('alert')).toContainText('自定义券码只能生成一张');
  expect(writes).toHaveLength(0);
  await quantity.fill('1');
  await expect(code).toHaveValue('NEWYEAR');
  const create = drawer.getByRole('button', { name: '创建', exact: true });
  await create.click();
  await expect(drawer.getByRole('alert')).toHaveText('券码已存在，请换一个券码');
  await expect(drawer.getByRole('alert')).toBeInViewport();
  await code.fill('  001新春  ');
  await create.click();
  await expect(drawer).toBeHidden();
  expect(writes).toHaveLength(2);
  expect(writes[1]).toMatchObject({ code: '001新春', value: 250 });
  expect(writes[1]).not.toHaveProperty('generate_count');
});

test('可单独修改券码，编辑优惠券也不会重写未改动的剩余次数 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  let current = 'NEWYEAR';
  const updates: unknown[] = [];
  await page.route('**/coupon/fetch', route => route.fulfill({
    json: { data: [{ ...coupons[0], code: current }], total: 1 },
  }));
  await page.route('**/coupon/update', route => {
    updates.push(route.request().postDataJSON());
    current = route.request().postDataJSON().code;
    return route.fulfill({ json: { status: 'success', data: true } });
  });
  await login(page);
  await page.goto('/assets/admin-next/#/coupons');
  await page.getByRole('button', { name: '修改券码 NEWYEAR' }).click();
  const dialog = page.locator('.modal');
  const code = dialog.getByRole('textbox', { name: /自定义券码/ });
  await expect(code).toHaveValue('NEWYEAR');
  await code.fill('  ');
  await dialog.getByRole('button', { name: '保存' }).click();
  await expect(dialog.getByRole('alert')).toHaveText('修改时券码不能为空');
  expect(updates).toHaveLength(0);
  await code.fill('  0001  ');
  await dialog.getByRole('button', { name: '保存' }).click();
  await expect(dialog).toBeHidden();
  await expect(page.getByRole('button', { name: '修改券码 0001' })).toBeVisible();
  expect(updates).toEqual([{ id: 61, code: '0001', original_code: 'NEWYEAR' }]);
  await page.getByText('新年券', { exact: true }).click();
  const drawer = page.locator('.drawer');
  const edit = drawer.getByRole('textbox', { name: /自定义券码/ });
  await expect(edit).toHaveValue('0001');
  await edit.fill('0002');
  await drawer.getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find(r => r.path === '/coupon/generate')?.body)
    .toMatchObject({ id: 61, code: '0002', original_code: '0001' });
  expect(captured.find(r => r.path === '/coupon/generate')?.body).not.toHaveProperty('limit_use');
});

test('创建优惠券后网关丢失响应时刷新列表，保留输入且不重发 @mobile', async ({ page }) => {
  await mockApi(page);
  let saves = 0;
  await page.route('**/coupon/fetch', route => route.fulfill({
    json: { data: saves ? [{ ...coupons[0], code: 'CHECK001' }] : [], total: saves },
  }));
  await page.route('**/coupon/generate', route => {
    saves++;
    return route.fulfill({ status: 502, contentType: 'text/html', body: '<html>Bad Gateway</html>' });
  });
  await login(page);
  await page.goto('/assets/admin-next/#/coupons');
  await page.getByRole('button', { name: '添加优惠券' }).click();
  const drawer = page.locator('.drawer');
  await drawer.locator('label:has-text("优惠券名称") input').fill('新年券');
  await drawer.locator('label:has-text("优惠金额") input').fill('2');
  const code = drawer.getByRole('textbox', { name: /自定义券码/ });
  await code.fill('CHECK001');
  await drawer.getByRole('button', { name: '创建', exact: true }).click();
  await expect(drawer.getByRole('alert')).toContainText('HTTP 502');
  await expect(code).toHaveValue('CHECK001');
  await drawer.getByRole('button', { name: '取消' }).click();
  await expect(page.getByRole('button', { name: '修改券码 CHECK001' })).toBeVisible();
  expect(saves).toBe(1);
});

test('批量生成优惠券时不能把伪装成 CSV 的失败响应当成生成成功 @mobile', async ({ page }) => {
  await mockApi(page);
  const downloads: string[] = [];
  let calls = 0;
  await page.route('**/coupon/generate', route => {
    calls++;
    return route.fulfill({
      contentType: 'text/csv',
      body: calls === 1 ? '{"status":"fail","data":false,"message":"生成失败"}\n错误详情' : '名称,类型,券码\n测试,金额,DEMO\n',
    });
  });
  page.on('download', file => downloads.push(file.suggestedFilename()));
  await login(page);
  await page.goto('/assets/admin-next/#/coupons');
  await page.getByRole('button', { name: '添加优惠券' }).click();
  const drawer = page.locator('.drawer');
  await drawer.locator('label:has-text("优惠券名称") input').fill('测试');
  await drawer.locator('label:has-text("优惠金额") input').fill('1');
  await drawer.locator('label:has-text("批量生成数量") input').fill('1');
  const generate = drawer.getByRole('button', { name: '批量生成', exact: true });
  await generate.click();
  await expect(drawer.getByText('服务器未返回有效的导出文件')).toBeVisible();
  await expect(page.getByText(/张优惠券，CSV 已下载/)).toHaveCount(0);
  expect(downloads).toEqual([]);
  expect(calls).toBe(1);
  const downloaded = page.waitForEvent('download');
  await generate.click();
  expect((await downloaded).suggestedFilename()).toMatch(/^coupons_.*\.csv$/);
  await expect(drawer).toBeHidden();
  expect(calls).toBe(2);
});

test('后台全部菜单在窄屏下能打开，内容不超出页面 @mobile', async ({ page }, info) => {
  test.setTimeout(90_000);
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.setViewportSize({ width: info.project.name === 'mobile' ? 320 : 768, height: 700 });
  await mockApi(page);
  await login(page);
  const links = await page.locator('.sidebar-nav a[href^="#/"]').evaluateAll(items => items.map(it => it.getAttribute('href')!));
  expect(links.length).toBeGreaterThanOrEqual(26);
  for (const hash of links) {
    await test.step(hash, async () => {
      if (hash !== '#/') {
        const previous = await page.locator('main.content').elementHandle();
        await page.goto('/assets/admin-next/' + hash);
        await previous!.waitForElementState('hidden');
      }
      const main = page.locator('main.content');
      await expect(main).toBeVisible();
      await expect(main.locator('.spinner-wrap')).toHaveCount(0);
      await expect(main).not.toHaveText('');
      await expect(main).not.toContainText(/页面不存在|页面加载失败|\bNaN\b|Invalid Date/);
      await page.evaluate(() => document.fonts.ready.then(() => new Promise(resolve => requestAnimationFrame(() => resolve(null)))));
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect.soft(overflow, hash).toBeLessThanOrEqual(1);
    });
  }
  expect(errors).toEqual([]);
});

test('系统状态接口失败不持续转圈，重试只刷新失败项目 @mobile', async ({ page }) => {
  const requests = await mockApi(page);
  await login(page);
  await page.route('**/system/getSystemStatus', r => r.fulfill({ status: 503, json: { message: '状态服务暂停' } }), { times: 1 });
  await page.route('**/system/getQueueWorkload', r => r.fulfill({ json: { data: true } }), { times: 1 });
  await page.goto('/assets/admin-next/#/system');
  await expect(page.getByText('状态服务暂停')).toBeVisible();
  await expect(page.getByText('队列负载加载失败')).toBeVisible();
  await expect(page.getByText('xboard-master')).toBeVisible();
  await expect(page.locator('main .spinner-wrap')).toHaveCount(0);
  const masterRequests = () => requests.filter(r => r.path === '/system/getQueueMasters').length;
  const initial = masterRequests();
  await page.getByRole('alert').filter({ hasText: '状态服务暂停' }).getByText('重新加载').click();
  await expect(page.getByText('定时任务', { exact: true })).toBeVisible();
  await page.getByRole('alert').filter({ hasText: '队列负载加载失败' }).getByText('重新加载').click();
  await expect(page.getByText('default', { exact: true })).toBeVisible();
  expect(masterRequests()).toBe(initial);
  await page.route('**/system/getHorizonFailedJobs*', r => r.fulfill({ status: 503, json: { message: '暂时无法查看任务' } }), { times: 1 });
  await page.getByRole('tab', { name: '失败任务' }).click();
  await expect(page.getByText('暂时无法查看任务')).toBeVisible();
  await page.getByRole('alert').getByText('重新加载').click();
  await expect(page.getByText(/SendEmailJob/).first()).toBeVisible();
});

test('工单和订单读取失败可以就地恢复，不误报记录已删除 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.route('**/ticket/fetch?id=*', r => r.fulfill({ status: 503, json: { message: '工单暂时不可用' } }), { times: 1 });
  await page.goto('/assets/admin-next/#/tickets');
  await page.getByRole('button', { name: /节点连不上/ }).click();
  await expect(page.getByText('工单暂时不可用')).toBeVisible();
  await expect(page.getByText('工单不存在')).toHaveCount(0);
  await page.getByRole('alert').getByText('重新加载').click();
  await expect(page.getByText('请问用的是哪个客户端？')).toBeVisible();
  await page.route('**/order/detail', r => r.fulfill({ status: 503, json: { message: '订单暂时不可用' } }), { times: 1 });
  await page.goto('/assets/admin-next/#/orders');
  await page.locator('main [title="' + orders[0].trade_no + '"]').first().click();
  await expect(page.getByText('订单暂时不可用')).toBeVisible();
  await expect(page.getByText('订单不存在')).toHaveCount(0);
  await page.getByRole('alert').getByText('重新加载').click();
  await expect(page.locator('.drawer')).toContainText(orders[0].trade_no);
});

test('后台样式下载中断时补载一次，持续失败时可切换旧版 @mobile', async ({ page }) => {
  let count = 0;
  await page.route('**/assets/admin-next/assets/*.css*', (route) => {
    count++;
    if (count > 2) return route.fulfill({ status: 200, contentType: 'text/css', body: '/* empty CDN response */' });
    return count === 2 ? route.continue() : route.abort();
  });
  await page.goto('/assets/admin-next/');
  await expect(page.getByLabel('邮箱')).toBeVisible();
  expect(count).toBe(2);
  await expect(page.locator('html')).toHaveCSS('--xboard-admin-style-ready', '1');
  await page.reload();
  const error = page.getByRole('alert');
  await expect(error).toContainText('后台样式加载失败');
  await expect(error.getByRole('link', { name: '返回旧版后台' })).toHaveAttribute('href', '/admin?legacy=1#/');
  await expect(page.getByLabel('邮箱')).toHaveCount(0);
  expect(count).toBe(4);
  await page.unroute('**/assets/admin-next/assets/*.css*');
  await error.getByRole('button', { name: '刷新页面' }).click();
  await expect(page.getByLabel('邮箱')).toBeVisible();
});

test('后台样式请求挂起时仍有旧版入口，迟到的样式可自动恢复 @mobile', async ({ page }) => {
  await page.clock.install();
  const css = '**/assets/admin-next/assets/*.css*';
  let attempts = 0;
  let release!: () => void;
  const pending = new Promise<void>(resolve => { release = resolve; });
  await page.route(css, async route => {
    attempts++;
    await pending;
    await route.continue();
  });
  await page.goto('/assets/admin-next/', { waitUntil: 'domcontentloaded' });
  await expect.poll(() => attempts).toBe(1);
  await page.clock.fastForward(11_000);
  const alert = page.getByRole('alert');
  await expect(alert.getByRole('link', { name: '返回旧版后台' })).toHaveAttribute('href', '/admin?legacy=1#/');
  await expect(alert.getByRole('button', { name: '刷新页面' })).toBeVisible();
  release();
  await expect(page.getByLabel('邮箱')).toBeVisible();
  expect(attempts).toBe(1);
});

test('用户列表请求停滞会超时并可手动恢复 @mobile', async ({ page }) => {
  await page.clock.install();
  await mockApi(page);
  await login(page);
  let attempts = 0;
  await page.route('**/user/fetch', () => { attempts++; }, { times: 1 });
  await page.goto('/assets/admin-next/#/users');
  await expect.poll(() => attempts).toBe(1);
  await page.clock.fastForward(31_000);
  await expect(page.getByRole('alert')).toContainText('请求超时');
  await page.getByRole('button', { name: '重新加载' }).click();
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
});

test('提交优惠券状态后无响应会提示核对，不自动重放请求', async ({ page }) => {
  await page.clock.install();
  await mockApi(page);
  await login(page);
  let attempts = 0;
  await page.route('**/coupon/update', () => { attempts++; });
  await page.goto('/assets/admin-next/#/coupons');
  await page.locator('label.switch').filter({ has: page.getByRole('switch', { name: '新年券 启用' }) }).click();
  await expect.poll(() => attempts).toBe(1);
  await page.clock.fastForward(91_000);
  await expect(page.getByText(/请求超时.*核对/)).toBeVisible();
  expect(attempts).toBe(1);
  await expect(page.getByRole('switch', { name: '新年券 启用' })).toBeChecked();
});

test('用户列表请求失败给出重试入口，重试后恢复数据 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.route('**/user/fetch', (r) => r.fulfill({ status: 503, json: { message: '用户服务维护中' } }), { times: 1 });
  await page.goto('/assets/admin-next/#/users');
  await expect(page.getByText('用户服务维护中')).toBeVisible();
  await expect(page.getByText('暂无数据')).toHaveCount(0);
  await page.getByRole('button', { name: '重新加载' }).click();
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
});

test('用户过期不足一天与数字字符串流量显示正确 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.route('**/user/fetch', (r) => r.fulfill({ json: {
    data: [{ ...users[0], expired_at: NOW - 60, u: '1024', d: '1024', device_limit: 0 }], total: 1,
  } }));
  await page.goto('/assets/admin-next/#/users');
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
  await expect(page.getByText('已过期', { exact: true })).toBeVisible();
  await expect(page.getByText('2.00 KB', { exact: true })).toBeVisible();
  if ((page.viewportSize()?.width || 0) > 1000) await expect(page.getByText('1 / ∞', { exact: true })).toBeVisible();
  await page.getByText('alice@example.com', { exact: true }).click();
  await page.route('**/traffic-reset/user/7/history*', (route) => route.fulfill({ json: { data: {
    user: { reset_count: 2, last_reset_at: NOW - 3600, next_reset_at: null }, history: [],
  } } }));
  await page.route('**/traffic-reset/user/7/history*', (route) => route.fulfill({ json: { data: true } }), { times: 1 });
  await page.getByRole('tab', { name: '流量重置' }).click();
  await expect(page.getByText('重置记录加载失败')).toBeVisible();
  await page.locator('.drawer').getByText('重新加载').click();
  await expect(page.getByText('还没有重置记录')).toBeVisible();
  await expect(page.locator('.drawer').getByText('2.00 KB', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: '立即重置流量' }).click();
  await expect(page.locator('.modal')).toContainText('已用的 2.00 KB');
  await page.locator('.modal').getByText('取消').click();
});

test('编辑套餐月末增加一个月，日期落在下月最后一天', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.route('**/user/fetch', r => r.fulfill({ json: {
    data: [{ ...users[0], expired_at: Date.parse('2032-01-31T22:11:00+08:00') / 1000 }], total: 1,
  } }));
  await page.goto('/assets/admin-next/#/users');
  await page.getByText('alice@example.com', { exact: true }).click();
  await page.getByRole('tab', { name: '编辑资料' }).click();
  const form = page.locator('.drawer');
  await expect(form.getByText('2032-01-31 22:11')).toBeVisible();
  await page.getByRole('button', { name: '+1 个月' }).click();
  await expect(form.getByText('2032-02-29 22:11')).toBeVisible();
  await page.getByRole('button', { name: '+1 年' }).click();
  await expect(form.getByText('2033-02-28 22:11')).toBeVisible();
});

test('用户管理的日期等于条件包含当天全部时间，更新搜索链接后输入框同步', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  const params = new URLSearchParams({ q: 'alice', adv: JSON.stringify([{field: 'expired_at', op: 'eq', value: '2032-02-29'}]) });
  await page.goto('/assets/admin-next/#/users?' + params);
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
  const day = Date.parse('2032-02-29T00:00:00+08:00') / 1000;
  expect(captured.filter(c => c.path === '/user/fetch').at(-1)?.body.filter).toEqual([
    {id: 'email', value: 'alice'}, {id: 'expired_at', value: 'gte:' + day}, {id: 'expired_at', value: 'lt:' + (day + 86400)},
  ]);
  await page.goto('/assets/admin-next/#/users?q=bob');
  await expect(page.getByLabel('搜索邮箱')).toHaveValue('bob');
});

test('不完整的筛选链接不会导致空白页或直接扩大批量操作范围', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users?adv=%7B%7D');
  await expect(page.getByText('筛选条件无效')).toBeVisible();
  await expect(page.getByText('批量操作', {exact:true})).toHaveCount(0);
  expect(captured.filter(c => c.path === '/user/fetch')).toHaveLength(0);
  await page.getByRole('button', { name: '清空筛选' }).click();
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
});

test('用户列表、编辑只提交改动字段并保留邀请人', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
  await expect(page.getByText('bob@example.com')).toBeVisible();

  await page.getByText('alice@example.com', { exact: true }).click();
  await page.getByRole('tab', { name: '编辑资料' }).click();
  await page.locator('.drawer label:has-text("设备限制") input').fill('5');
  await page.getByRole('button', { name: '保存' }).click();
  await expect(page.getByText('保存成功')).toBeVisible();

  const update = captured.find((c) => c.path === '/user/update');
  expect(update?.body).toEqual({ id: 7, device_limit: 5 });
  expect(errors).toEqual([]);
});

test('编辑用户不截断输错的数字，明确清空邀请人才提交空值 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await page.getByText('alice@example.com', { exact: true }).click();
  await page.getByRole('tab', { name: '编辑资料' }).click();
  const drawer = page.locator('.drawer');
  const save = drawer.getByRole('button', { name: '保存', exact: true });
  const rate = drawer.locator('label:has-text("推荐返利比例") input');
  const balance = drawer.locator('label:has-text("佣金余额") input');
  await rate.fill('9.9');
  await save.click();
  await expect(drawer.getByRole('alert')).toContainText('整数');
  await rate.fill('0');
  await balance.fill('10.002');
  await save.click();
  await expect(drawer.getByRole('alert')).toContainText('最多两位小数');
  await balance.fill('0.29');
  const transfer = drawer.locator('label:has-text("总流量") input');
  await transfer.fill('10GB');
  await save.click();
  await expect(drawer.getByRole('alert')).toContainText('总流量');
  expect(captured.filter((c) => c.path === '/user/update')).toHaveLength(0);
  await transfer.fill('1.5');
  await drawer.locator('label:has-text("邀请人邮箱") input').fill('');
  await save.click();
  await expect.poll(() => captured.find((c) => c.path === '/user/update')?.body).toEqual({
    id: 7, invite_user_email: null, commission_rate: 0, commission_balance: 0.29, transfer_enable: 1610612736,
  });
  expect(errors).toEqual([]);
});

test('用户筛选参数与旧后台格式一致', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users?status=banned&plan=1&expire=expired');
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
  const fetches = captured.filter((c) => c.path === '/user/fetch' && c.body.pageSize !== 1);
  const last = fetches[fetches.length - 1].body;
  expect(last.filter).toEqual(expect.arrayContaining([
    { id: 'banned', value: 'eq:1' },
    { id: 'plan_id', value: 'eq:1' },
    expect.objectContaining({ id: 'expired_at', value: expect.stringMatching(/^lt:\d+$/) }),
  ]));
});

test('分配订单可重试读取套餐、清空未定价周期的旧金额且只提交一次 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/orders');
  await page.route('**/plan/fetch*', (r) => r.fulfill({ status: 503, json: { message: '暂时无法读取套餐' } }), { times: 1 });
  let submitted = 0;
  await page.route('**/order/assign*', async (r) => {
    submitted++;
    await new Promise((resolve) => setTimeout(resolve, 250));
    await r.fallback();
  });
  await page.getByRole('button', { name: '分配订单' }).click();
  const dialog = page.getByRole('dialog');
  const create = dialog.getByRole('button', { name: '创建订单' });
  await expect(dialog.getByText('套餐加载失败')).toBeVisible();
  await expect(create).toBeDisabled();
  await dialog.getByRole('button', { name: '重新加载' }).click();
  await dialog.locator('label:has-text("用户邮箱") input').fill('alice@example.com');
  await pick(dialog.locator('label:has-text("套餐") [data-part=trigger]'), '1');
  const periods = dialog.locator('label:has-text("周期") [data-part=trigger]');
  const amount = dialog.locator('label:has-text("支付金额") input');
  await pick(periods, 'year_price');
  await expect(amount).toHaveValue('200');
  await pick(periods, 'quarter_price');
  await expect(amount).toHaveValue('');
  await expect(dialog.getByText('此周期未定价，请手动填写金额')).toBeVisible();
  for (const bad of ['0.001', '-1', '21474836.48']) {
    await amount.fill(bad);
    await create.click();
    await expect(dialog.getByRole('alert')).toContainText('最多两位小数');
  }
  expect(submitted).toBe(0);
  await amount.fill('0.29');
  await create.dblclick();
  await expect(create).toBeDisabled();
  await expect(dialog).toHaveCount(0);
  expect(submitted).toBe(1);
  expect(captured.find((c) => c.path === '/order/assign')?.body).toEqual({ email: 'alice@example.com', plan_id: 1, period: 'quarter_price', total_amount: 29 });
});

test('订单：分配订单金额按分提交、周期用旧版键；标记已支付', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/orders');
  await expect(page.getByText('alice@example.com', { exact: true }).first()).toBeVisible();

  await page.getByRole('button', { name: '分配订单' }).click();
  await page.locator('.modal label:has-text("用户邮箱") input').fill('alice@example.com');
  await pick(page.locator('.modal label:has-text("套餐") [data-part=trigger]'), '1');
  await pick(page.locator('.modal label:has-text("周期") [data-part=trigger]'), 'year_price');
  await expect(page.locator('.modal label:has-text("支付金额") input')).toHaveValue('200');
  await page.getByRole('button', { name: '创建订单' }).click();
  expect(captured.find((c) => c.path === '/order/assign')?.body).toEqual({ email: 'alice@example.com', plan_id: 1, period: 'year_price', total_amount: 20000 });

  await page.getByRole('button', { name: '处理订单' }).first().click();
  await page.getByRole('menuitem', { name: '标记为已支付' }).click();
  await page.getByRole('dialog').getByRole('button', { name: '标记已支付' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/order/paid')?.body).toEqual({ trade_no: 'aaaaaaaaaaaaaaaa1111' });

  await page.getByRole('button', { name: '处理佣金' }).click();
  await page.getByRole('menuitem', { name: '确认发放' }).click();
  await page.getByRole('dialog').getByRole('button', { name: '确认发放' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/order/update')?.body).toEqual({ trade_no: 'bbbbbbbbbbbbbbbb2222', commission_status: 1 });
  expect(errors).toEqual([]);
});

test('手机上能打开菜单和用户详情 @mobile', async ({ page, isMobile }) => {
  test.skip(!isMobile, '仅手机');
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await page.getByRole('button', { name: '打开菜单' }).click();
  await expect(page.getByRole('link', { name: '订单管理' })).toBeVisible();
  await page.getByRole('link', { name: '用户管理' }).click();
  await page.getByText('alice@example.com', { exact: true }).click();
  await expect(page.getByRole('tab', { name: '编辑资料' })).toBeVisible();
});

test('关闭抽屉后立即切换页面，延迟的返回不能把礼品卡页切回优惠券 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/orders');
  await page.goto('/assets/admin-next/#/coupons');
  await page.getByRole('button', { name: '添加优惠券' }).click();
  // 模拟异步 history.go 排在用户下一次页面跳转之后才执行。
  await page.evaluate(() => {
    const go = history.go.bind(history);
    history.go = (delta) => {
      window.addEventListener('resume-back', () => go(delta), { once: true });
    };
    window.addEventListener('resume-back', () => { history.go = go; }, { once: true });
  });
  await page.getByRole('dialog').getByRole('button', { name: '取消' }).click();
  await page.getByRole('heading', { name: '优惠券', exact: true }).waitFor();
  await page.goto('/assets/admin-next/#/gift-cards');
  await page.getByRole('heading', { name: '礼品卡', exact: true }).waitFor();
  await page.evaluate(() => {
    window.dispatchEvent(new Event('resume-back'));
  });
  await page.getByRole('button', { name: '生成兑换码', exact: true }).first().click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.goBack();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page).toHaveURL(/#\/gift-cards$/);
  await page.goBack();
  await expect(page).toHaveURL(/#\/coupons$/);
  await page.goBack();
  await expect(page).toHaveURL(/#\/orders$/);
  expect(errors).toEqual([]);
});

test('关掉弹窗后立即再打开，上一次的延迟返回不能误关新弹窗 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/orders');
  await page.goto('/assets/admin-next/#/gift-cards');
  const generate = page.getByRole('button', { name: '生成兑换码', exact: true }).first();
  await generate.click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  const historyLength = await page.evaluate(() => history.length);
  for (let i = 0; i < 3; ++i) {
    await dialog.getByRole('button', { name: '取消' }).click();
    await generate.click();
    await expect(dialog).toBeVisible();
    expect(await page.evaluate(() => history.length)).toBe(historyLength);
  }
  await page.goBack();
  await expect(dialog).toHaveCount(0);
  await expect(page).toHaveURL(/#\/gift-cards$/);
  await page.goBack();
  await expect(page).toHaveURL(/#\/orders$/);
  expect(errors).toEqual([]);
});

test('手动取消确认框后按返回只关详情，前进途中过滤已关闭的弹窗 @mobile', async ({ page, isMobile }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/orders');
  await page.goto('/assets/admin-next/#/users');
  const details = page.getByText('alice@example.com', { exact: true }).first();
  await details.click();
  const dialogs = page.getByRole('dialog');
  await dialogs.getByRole('button', { name: '删除用户' }).click();
  await expect(dialogs).toHaveCount(2);
  await page.locator('.modal').getByRole('button', { name: '关闭' }).click();
  await expect(dialogs).toHaveCount(1);
  await page.goBack();
  await expect(dialogs).toHaveCount(0);
  await expect(page).toHaveURL(/#\/users$/);
  await details.click();
  await dialogs.getByRole('button', { name: '关闭' }).click();
  await expect(dialogs).toHaveCount(0);
  if (isMobile) await page.locator('.tabbar a[href="#/tickets"]').click();
  else await page.getByRole('link', { name: '工单管理' }).click();
  await expect(page).toHaveURL(/#\/tickets$/);
  await page.goBack();
  await expect(page).toHaveURL(/#\/users$/);
  await page.goBack();
  await expect(page).toHaveURL(/#\/orders$/);
  await page.goForward();
  await expect(page).toHaveURL(/#\/users$/);
  await page.goForward();
  await expect(page).toHaveURL(/#\/tickets$/);
  await expect(dialogs).toHaveCount(0);
  expect(errors).toEqual([]);
});

test('手机上返回键先关浮层，不离开当前页面 @mobile', async ({ page, isMobile }) => {
  test.skip(!isMobile, '仅手机');
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/orders');
  await page.goto('/assets/admin-next/#/users');
  // 详情抽屉
  await page.getByText('alice@example.com', { exact: true }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.goBack();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page).toHaveURL(/#\/users$/);
  // 抽屉上再叠确认框：返回只关最上面的一层
  await page.getByText('alice@example.com', { exact: true }).click();
  await page.getByRole('dialog').getByRole('button', { name: '删除用户' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(2);
  await page.goBack();
  await expect(page.getByRole('dialog')).toHaveCount(1);
  // 用关闭按钮关掉后，历史里不留空记录：再按一次返回就回到上一页
  await page.getByRole('dialog').getByRole('button', { name: '关闭' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await page.waitForTimeout(100);
  // 侧边菜单
  await page.getByRole('button', { name: '打开菜单' }).click();
  await expect(page.locator('.sidebar.is-open')).toHaveCount(1);
  await page.goBack();
  await expect(page.locator('.sidebar.is-open')).toHaveCount(0);
  await expect(page).toHaveURL(/#\/users$/);
  await page.goBack();
  await expect(page).toHaveURL(/#\/orders$/);
  expect(errors).toEqual([]);
});

test('手机上：列表可全选、可排序，「更多操作」是底部动作面板，返回键能关 @mobile', async ({ page, isMobile }) => {
  test.skip(!isMobile, '仅手机');
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
  // 排序：卡片视图没有表头，用下拉框
  await pick(page.getByRole('combobox', { name: '排序' }), 'expired_at:asc');
  await expect.poll(() => captured.filter((c) => c.path === '/user/fetch').at(-1)?.body.sort).toEqual([{ id: 'expired_at', desc: false }]);
  // 全选本页后批量操作作用于已选
  await page.getByText('全选本页').click();
  await expect(page.getByText('已选 2 项')).toBeVisible();
  await page.getByRole('button', { name: '批量操作' }).click();
  await expect(page.locator('.action-sheet')).toBeVisible();
  await expect(page.locator('.action-sheet').getByRole('menuitem').first()).toContainText('已选 2 个');
  await page.locator('.action-sheet').getByRole('button', { name: '取消' }).click();
  await expect(page.locator('.action-sheet')).toHaveCount(0);
  // 行内「…」：底部动作面板，返回键关闭且不离开页面
  await page.getByRole('button', { name: '更多操作' }).first().click();
  await expect(page.locator('.action-sheet')).toBeVisible();
  await page.goBack();
  await expect(page.locator('.action-sheet')).toHaveCount(0);
  await expect(page).toHaveURL(/#\/users/);
  // 动作面板里的操作照常执行
  await page.getByRole('button', { name: '更多操作' }).first().click();
  await page.locator('.action-sheet').getByRole('menuitem', { name: '查看详情' }).click();
  await expect(page.getByRole('tab', { name: '编辑资料' })).toBeVisible();
  expect(errors).toEqual([]);
});

test('手机上分配订单选择套餐不会关闭弹窗或跳页 @mobile', async ({ page, isMobile }) => {
  test.skip(!isMobile, '仅手机');
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();

  await page.getByRole('button', { name: '更多操作' }).first().click();
  await page.locator('.action-sheet').getByRole('menuitem', { name: '分配订单' }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  await pick(dialog.getByRole('combobox', { name: '套餐' }), '1');

  // 选择套餐只更新表单，分配订单弹窗和当前用户页都必须保持不变。
  await expect(dialog).toBeVisible();
  await expect(page).toHaveURL(/#\/users$/);
  await expect(dialog.getByRole('combobox', { name: '套餐' })).toContainText('标准套餐');
  expect(errors).toEqual([]);
});

test('手机底部导航：常用页面直达、待回复工单数、「更多」打开菜单，返回列表时恢复滚动位置 @mobile', async ({ page, isMobile }) => {
  test.skip(!isMobile, '仅手机');
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  const tabbar = page.getByRole('navigation', { name: '常用页面' });
  await expect(tabbar).toBeVisible();
  await expect(tabbar.locator('.tabbar-badge')).toHaveText('2');
  await tabbar.getByRole('link', { name: '用户' }).click();
  await expect(page).toHaveURL(/#\/users$/);
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
  // 滚到下面，去别的页面再返回，回到原来的位置
  await page.setViewportSize({ width: 412, height: 420 });
  await page.evaluate(() => window.scrollTo(0, 300));
  await page.waitForTimeout(100);
  await tabbar.getByRole('link', { name: '订单' }).click();
  await expect(page).toHaveURL(/#\/orders$/);
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(0);
  await page.goBack();
  await expect(page).toHaveURL(/#\/users$/);
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(300);
  await tabbar.getByRole('button', { name: '更多页面' }).click();
  await expect(page.locator('.sidebar.is-open')).toHaveCount(1);
  await page.goBack();
  // 正在输入时收起底部导航
  await page.getByRole('textbox', { name: '搜索邮箱' }).focus();
  await expect(tabbar).toHaveCSS('opacity', '0');
  await page.getByRole('textbox', { name: '搜索邮箱' }).blur();
  await expect(tabbar).toHaveCSS('opacity', '1');
  // 页面里再宽的内容也不能把整页撑宽（iOS 会因此把整页缩小、右侧露出空白）
  const widths = await page.evaluate(() => {
    const d = document.createElement('div');
    d.style.width = '900px';
    d.style.height = '2px';
    document.querySelector('.content')!.appendChild(d);
    return [document.documentElement.scrollWidth, document.documentElement.clientWidth];
  });
  expect(widths[0]).toBe(widths[1]);
  expect(errors).toEqual([]);
});

test('调整顺序：按住把手拖动排序', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/notices');
  await page.getByRole('button', { name: '调整顺序' }).click();
  const grip = page.locator('.sort-grip').first();
  const box = (await grip.boundingBox())!;
  const rowH = (await page.locator('.sort-list li').first().boundingBox())!.height;
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await page.mouse.down();
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2 + rowH * 0.5, { steps: 4 });
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2 + rowH * 1.1, { steps: 4 });
  await page.mouse.up();
  await page.getByRole('button', { name: '保存排序' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/notice/sort')?.body).toEqual({ ids: [42, 41] });
});

test('手机上输入框字号不小于 16px（iOS 不会自动放大），弹窗不自动弹出键盘 @mobile', async ({ page, isMobile }) => {
  test.skip(!isMobile, '仅手机');
  await mockApi(page);
  await login(page);
  for (const path of ['/users', '/orders', '/settings/site', '/tickets']) {
    await page.goto('/assets/admin-next/#' + path);
    await expect(page.locator('.input').first()).toBeVisible();
    const sizes = await page.locator('input:visible, textarea:visible, select:visible').evaluateAll((els) =>
      els.filter((e) => !['checkbox', 'radio', 'color', 'file'].includes((e as HTMLInputElement).type)).map((e) => parseFloat(getComputedStyle(e).fontSize)),
    );
    expect(Math.min(...sizes), path).toBeGreaterThanOrEqual(16);
  }
  await page.goto('/assets/admin-next/#/users');
  await page.getByRole('button', { name: '创建用户' }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  expect(await page.evaluate(() => document.activeElement?.tagName)).not.toBe('INPUT');
});

test('界面风格可切换并记住；快速跳转能按邮箱搜用户', async ({ page }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  // 默认是「活泼柔和」
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'soft');
  await page.getByRole('button', { name: '切换界面风格' }).click();
  await page.getByRole('menuitem', { name: /暗色科技/ }).click();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

  await page.keyboard.press('Control+k');
  await page.getByRole('dialog', { name: '快速跳转' }).getByLabel('搜索').fill('alice');
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/#\/users\?q=alice/);
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
  expect(errors).toEqual([]);
});

test('套餐价格保留明确的零元周期，拒绝分以下及超出上限的金额 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.route('**/plan/fetch*', (r) => r.fulfill({ json: { data: [
    { ...plans[0], prices: { monthly: 0, quarterly: null } },
  ] } }));
  await page.goto('/assets/admin-next/#/plans');
  await expect(page.locator('.price-tag').filter({ hasText: '月付' }).first()).toContainText('¥0');
  await page.getByText('标准套餐', { exact: true }).click();
  const quarterly = page.locator('.drawer label:has-text("季付") input');
  const save = page.locator('.drawer').getByRole('button', { name: '保存', exact: true });
  for (const bad of ['0.001', '21474836.48', '1e5']) {
    await quarterly.fill(bad);
    await save.click();
    await expect(page.locator('.drawer [role=alert]')).toContainText('最多两位小数');
  }
  expect(captured.filter((c) => c.path === '/plan/save')).toHaveLength(0);
  await quarterly.fill('0.29');
  await save.click();
  await expect.poll(() => captured.find((c) => c.path === '/plan/save')?.body).toMatchObject({
    prices: { monthly: 0, quarterly: 0.29, yearly: null },
  });
});

test('切换套餐新购后搜索再清除，不能还原成旧开关 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/plans');
  const sell = page.getByRole('switch', { name: '标准套餐 新购' });
  await expect(sell).toBeChecked();
  await page.locator('label.switch').filter({ has: sell }).click();
  await expect.poll(() => captured.filter(c => c.path === '/plan/update')).toHaveLength(1);
  await expect(sell).not.toBeChecked();
  await expect(sell).toBeEnabled();
  const query = page.getByPlaceholder('搜索套餐名称');
  await query.fill('不存在的套餐');
  await expect(sell).toHaveCount(0);
  await query.clear();
  await expect(sell).toBeVisible();
  await expect(sell).not.toBeChecked();
  expect(captured.filter(c => c.path === '/plan/update')).toHaveLength(1);
});

test('套餐：编辑提交与旧后台一致的字段；开关只改单个字段', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/plans');
  await expect(page.getByText('标准套餐', { exact: true })).toBeVisible();

  await page.locator('label.switch').filter({ has: page.getByRole('switch', { name: '标准套餐 新购' }) }).click();
  await expect.poll(() => captured.find((c) => c.path === '/plan/update')?.body).toEqual({ id: 1, sell: false });

  await page.getByText('标准套餐', { exact: true }).click();
  await page.locator('.drawer label:has-text("月付") input').fill('30');
  await page.getByRole('button', { name: '按月付价自动计算' }).click();
  await expect(page.locator('.drawer label:has-text("季付") input')).toHaveValue('85.5');
  await page.getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/plan/save')?.body).toEqual({
    id: 1, name: '标准套餐', group_id: 1, tags: ['热门'], content: '', transfer_enable: 100,
    prices: { monthly: 30, quarterly: 85.5, half_yearly: 162, yearly: 306, two_yearly: 576, three_yearly: 810, onetime: null, reset_traffic: null },
    speed_limit: null, capacity_limit: null, device_limit: 3, reset_traffic_method: null, force_update: false,
  });
  expect(errors).toEqual([]);
});

test('套餐容量为零或达到上限时清楚标为售罄 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.route('**/plan/fetch*', (r) => r.fulfill({ json: { data: [
    { ...plans[0], capacity_limit: 0 },
    { ...plans[0], id: 2, name: '满员套餐', capacity_limit: 4 },
  ] } }));
  await page.goto('/assets/admin-next/#/plans');
  await expect(page.getByText('已售罄 · 上限 0')).toBeVisible();
  await expect(page.getByText('已售罄 · 上限 4')).toBeVisible();
  await page.getByText('标准套餐', { exact: true }).click();
  await expect(page.getByText('留空不限制，填 0 时视为售罄')).toBeVisible();
});

test('节点绑定必须明确选择，服务器列表请求失败时不能误解绑 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.route('**/server/machine/fetch*', (r) => r.fulfill({ status: 503, json: { message: '暂不可用' } }), { times: 1 });
  await page.goto('/assets/admin-next/#/nodes');
  const open = async () => {
    await page.getByRole('button', { name: '更多操作' }).first().click();
    await page.getByRole('menuitem', { name: '绑定到服务器' }).click();
  };
  await open();
  const dialog = page.getByRole('dialog');
  const save = dialog.getByRole('button', { name: '确定' });
  await expect(save).toBeDisabled();
  await dialog.getByRole('button', { name: '重新加载服务器' }).click();
  await expect(dialog.getByRole('combobox')).toBeEnabled();
  await expect(save).toBeDisabled();
  const updates = () => captured.filter((c) => c.path === '/server/manage/batchUpdate').map((c) => c.body);
  expect(updates()).toHaveLength(0);
  await pick(dialog.getByRole('combobox'), '3');
  await save.click();
  await expect(dialog).toHaveCount(0);
  expect(updates()).toEqual([{ ids: [11], machine_id: 3 }]);
  await open();
  await pick(dialog.getByRole('combobox'), 'none');
  await dialog.getByRole('button', { name: '解除绑定', exact: true }).click();
  await expect(dialog).toHaveCount(0);
  expect(updates()).toEqual([{ ids: [11], machine_id: 3 }, { ids: [11], machine_id: null }]);
});

test('编辑节点可重试加载权限组、路由和服务器，保留表单与原绑定 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  for (const part of ['machine', 'group', 'route']) {
    await page.route('**/server/' + part + '/fetch*', (r) => r.fulfill({ status: 503, json: { message: '暂不可用' } }), { times: 1 });
  }
  await page.goto('/assets/admin-next/#/nodes');
  await page.getByText('香港 01', { exact: true }).click();
  const drawer = page.locator('.drawer');
  await drawer.locator('label:has-text("节点名称") input').fill('节点改名');
  await expect(drawer.getByText('还没有权限组')).toHaveCount(0);
  const machine = drawer.locator('label:has-text("绑定服务器") [data-part=trigger]');
  await expect(machine).toContainText('服务器 #3');
  await drawer.getByRole('button', { name: '重新加载权限组' }).click();
  await drawer.getByRole('button', { name: '重新加载服务器' }).click();
  await expect(machine).toContainText('香港机房 A');
  await drawer.getByRole('tab', { name: '高级' }).click();
  await expect(drawer.getByText('还没有路由规则')).toHaveCount(0);
  await drawer.getByRole('button', { name: '重新加载路由规则' }).click();
  await expect(drawer.getByText(routes[0].remarks)).toBeVisible();
  await drawer.getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/manage/save')?.body).toMatchObject({
    id: 11, name: '节点改名', machine_id: 3, group_ids: ['1'],
  });
});

test('节点：开关、批量操作和排序的请求格式', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/nodes');
  await expect(page.getByText('hk1.example.com:443')).toBeVisible();
  await expect(page.getByText('ID 11 → 12 · jp2')).toBeVisible();

  await page.locator('label.switch').filter({ has: page.getByRole('switch', { name: '日本 02 显示' }) }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/manage/update')?.body).toEqual({ id: 12, show: 1 });

  await page.locator('thead .pk-box').click();
  await page.locator('.bulk-bar').getByRole('button', { name: '停用' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/manage/batchUpdate')?.body).toEqual({ ids: [11, 12], enabled: false });

  await page.getByRole('button', { name: '调整顺序' }).click();
  await page.getByRole('button', { name: '下移' }).first().click();
  await page.getByRole('button', { name: '保存排序' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/manage/sort')?.body).toEqual([{ id: 12, order: 1 }, { id: 11, order: 2 }]);
  expect(errors).toEqual([]);
});

test('服务器负载保留 CPU 小数并独立显示节点数 @mobile', async ({ page, isMobile }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  const machine = machines[0];
  const samples = [0.23, 0.04, 0, 100, null, undefined];
  await page.route('**/server/machine/fetch*', (route) => route.fulfill({ json: {
    data: samples.map((cpu, i) => ({
      ...machine, id: i + 1, name: `测试机房 ${i + 1}`, servers_count: i === 0 ? 123 : 0,
      load_status: cpu === undefined ? null : { ...machine.load_status, cpu },
    })),
  } }));
  await page.route('**/server/machine/history*', (route) => route.fulfill({ json: {
    data: [0.23, 0.04].map((cpu, i) => ({
      cpu, mem_used: 50, mem_total: 100, disk_used: 30, disk_total: 100, recorded_at: NOW - 60 + i * 60,
    })),
  } }));
  await login(page);
  await page.goto('/assets/admin-next/#/machines');
  const rows = page.locator('.machine-list tbody tr');
  const first = rows.first();
  await expect(rows.locator('.load-bar:first-child .load-bar-value')).toHaveText(['0.23%', '0.04%', '0%', '100%', '—']);
  await expect(rows.last().getByText('暂无数据')).toBeVisible();
  await expect(first.getByRole('progressbar').first()).toHaveAttribute('aria-valuenow', '0.23');
  await expect(rows.nth(2).locator('.progress-bar').first()).toHaveCSS('width', '0px');

  for (const width of isMobile ? [320, 375, 390, 430, 640] : [641, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 844 });
    const count = first.locator(isMobile ? '.machine-node-count' : 'td[data-label="节点"] .num');
    await expect(count).toBeVisible();
    await expect(count).toHaveText(isMobile ? '123 个节点' : '123');
    const nodes = (await count.boundingBox())!;
    const cpu = (await first.locator('.load-bar-value').first().boundingBox())!;
    if (isMobile) expect(nodes.y + nodes.height).toBeLessThanOrEqual(cpu.y);
    else expect(cpu.x + cpu.width).toBeLessThanOrEqual(nodes.x);
    expect(cpu.x + cpu.width).toBeLessThanOrEqual(width);
    expect(await first.locator('.load-bars').evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
  }

  await first.locator('.cell-main').click();
  const detail = page.getByRole('dialog');
  await expect(detail.getByText('CPU 占用')).toBeVisible();
  await expect(detail.getByText('0.23%', { exact: true })).toBeVisible();
  await expect(detail.getByText('负载上报时间')).toBeVisible();
  await detail.locator('.chart').hover({ position: { x: 55, y: 30 } });
  await expect(detail.locator('.chart-tip-row').first()).toContainText('0.23%');
  expect(errors).toEqual([]);
});

test('权限组保存返回 HTTP 200 但业务失败时保留输入并允许重试 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/server-groups');
  await page.getByText('基础组', { exact: true }).first().click();
  const modal = page.getByRole('dialog');
  const name = modal.getByPlaceholder('例如：基础组');
  const save = modal.getByRole('button', { name: '保存' });
  const replies = [
    { status: 'success', message: '操作成功', data: false },
    { status: 'error', message: '分组未写入' },
    { success: false, message: '服务拒绝保存' },
    false,
    {},
    { status: 'success', data: null },
    { data: { success: false } },
    { message: '不明确的消息' },
  ];
  await page.route('**/server/group/save', (route) => replies.length ? route.fulfill({ json: replies.shift() }) : route.fallback());
  await name.fill('临时分组');
  const errors = ['未能确认保存结果', '分组未写入', '服务拒绝保存'];
  for (let remaining = replies.length, i = 0; remaining > 0; remaining--, i++) {
    await save.click();
    await expect.poll(() => replies.length).toBe(remaining - 1);
    await expect(save).toBeEnabled();
    await expect(modal.getByRole('alert')).toContainText(errors[i] ?? '未能确认保存结果');
    await expect(name).toHaveValue('临时分组');
    await expect(page.getByText('操作成功', { exact: true })).toHaveCount(0);
  }
  await save.click();
  await expect(modal).toHaveCount(0);
});

test('权限组保存较慢时连续回车只提交一次，失败后保留输入并允许重试 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/server-groups');
  await page.getByText('基础组', { exact: true }).first().click();
  const modal = page.getByRole('dialog');
  const name = modal.getByPlaceholder('例如：基础组');
  let attempts = 0;
  let release!: () => void;
  const waiting = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/server/group/save', async route => {
    attempts++;
    if (attempts > 1) return route.fallback();
    await waiting;
    await route.fulfill({ status: 503, json: { message: '暂未保存' } });
  });
  await name.fill('临时分组');
  await name.press('Enter');
  await expect.poll(() => attempts).toBe(1);
  await page.keyboard.press('Enter');
  await page.keyboard.press('Enter');
  expect(attempts).toBe(1);
  await expect(modal.getByRole('button', { name: '保存' })).toBeDisabled();
  await page.keyboard.press('Escape');
  await expect(modal).toBeVisible();
  expect(attempts).toBe(1);
  release();
  await expect(modal.getByRole('alert')).toContainText('暂未保存');
  await expect(name).toHaveValue('临时分组');
  await modal.getByRole('button', { name: '保存' }).click();
  await expect(modal).toHaveCount(0);
  expect(attempts).toBe(2);
});

test('服务器、路由、权限组：保存请求格式', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);

  await page.goto('/assets/admin-next/#/machines');
  await expect(page.getByText('香港机房 A')).toBeVisible();
  await page.getByRole('button', { name: '添加服务器' }).click();
  await page.locator('.modal label:has-text("名称") input').fill('东京 01');
  await page.locator('.modal').getByRole('button', { name: '添加' }).click();
  await expect(page.getByText('curl -fsSL x | sudo bash -s -- --token tok-new')).toBeVisible();
  expect(captured.find((c) => c.path === '/server/machine/save')?.body).toEqual({ name: '东京 01', notes: null, is_active: true });
  await page.getByRole('button', { name: '完成' }).click();

  await page.goto('/assets/admin-next/#/routes');
  await expect(page.getByText('屏蔽广告')).toBeVisible();
  await page.getByRole('button', { name: '添加路由' }).click();
  await page.locator('.modal label:has-text("备注") input').fill('走代理');
  await page.locator('.modal label:has-text("匹配规则") textarea').fill('google.com\n\n  youtube.com ');
  await page.locator('.modal').getByRole('radio', { name: '转发', exact: true }).click();
  await page.locator('.modal label:has-text("转发标签") input').fill('proxy-hk');
  await page.locator('.modal').getByRole('button', { name: '添加' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/route/save')?.body).toEqual({
    remarks: '走代理', match: ['google.com', 'youtube.com'], action: 'proxy', action_value: 'proxy-hk',
  });

  await page.goto('/assets/admin-next/#/server-groups');
  await page.getByText('基础组').first().click();
  await page.locator('.modal label:has-text("组名") input').fill('基础组 A');
  await page.locator('.modal').getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/group/save')?.body).toEqual({ id: 1, name: '基础组 A' });
  expect(errors).toEqual([]);
});

test('节点表单：新建 Reality 节点、编辑时保留原有协议配置', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/nodes');
  await expect(page.getByText('hk1.example.com:443')).toBeVisible();

  // 编辑：只改名称，其余字段和 protocol_settings 原样带回
  await page.getByText('香港 01', { exact: true }).click();
  await page.locator('.drawer label:has-text("节点名称") input').fill('香港 01 改');
  await page.getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/manage/save')?.body).toMatchObject({
    id: 11, type: 'vless', name: '香港 01 改', host: 'hk1.example.com', port: '443', server_port: '443', rate: '1',
    group_ids: ['1'], tags: ['IPLC'], parent_id: null, machine_id: 3, show: true, enabled: true, transfer_enable: 0,
    protocol_settings: { tls: 1, network: 'ws', network_settings: { path: '/ws' }, fixed_uuid: 'fixed-uuid-1', tls_settings: { server_name: 'hk1.example.com' } },
  });

  // 新建：VLESS + Reality，传输配置写错 JSON 时不能提交
  captured.length = 0;
  await page.getByRole('button', { name: '添加节点' }).click();
  await page.locator('.drawer label:has-text("节点名称") input').fill('新加坡 R');
  await page.locator('.drawer label:has-text("节点地址") input').fill('sg.example.com');
  await page.locator('.drawer label:has-text("连接端口") input').fill('443');
  await page.locator('.drawer label:has-text("服务端口") input').fill('8443');
  await page.locator('.drawer .check-item', { hasText: '基础组' }).click();
  await page.getByRole('tab', { name: 'VLESS 配置' }).click();
  await pick(page.locator('.drawer label:has-text("安全性") [data-part=trigger]'), '2');
  await page.locator('.drawer label:has-text("伪装站点（dest）") input').fill('www.microsoft.com');
  await page.locator('.drawer label:has-text("私钥") input').fill('priv');
  await page.locator('.drawer label:has-text("公钥") input').fill('pub');
  await pick(page.locator('.drawer label:has-text("流控") [data-part=trigger]'), 'xtls-rprx-vision');
  await page.getByRole('textbox', { name: '传输配置（network_settings）' }).fill('{bad');
  await page.getByRole('button', { name: '添加', exact: true }).click();
  await expect(page.locator('.overlay-foot .form-error')).toContainText('JSON');
  expect(captured.find((c) => c.path === '/server/manage/save')).toBeUndefined();
  await page.getByRole('textbox', { name: '传输配置（network_settings）' }).fill('');
  await page.getByRole('button', { name: '添加', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/manage/save')?.body).toMatchObject({
    type: 'vless', name: '新加坡 R', host: 'sg.example.com', port: '443', server_port: '8443', group_ids: ['1'], parent_id: null, machine_id: null,
    show: false, enabled: true, rate: '1', transfer_enable: 0,
    protocol_settings: { tls: 2, flow: 'xtls-rprx-vision', network: 'tcp', network_settings: {}, reality_settings: { server_name: 'www.microsoft.com', server_port: 443, private_key: 'priv', public_key: 'pub' } },
  });
  expect(captured.find((c) => c.path === '/server/manage/save')?.body).not.toHaveProperty('id');
  expect(errors).toEqual([]);
});

test('工单：默认看待回复、回车发送回复（手机上回车换行、点按钮发送）、关闭工单 @mobile', async ({ page, isMobile }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/tickets');
  await expect(page.getByText('节点连不上', { exact: true })).toBeVisible();
  expect(captured.find((c) => c.path === '/ticket/fetch' && c.body.pageSize === 20)?.body).toEqual({ pageSize: 20, current: 1, filter: [{ id: 'status', value: [0] }, { id: 'reply_status', value: [0] }], sort: [] });
  await page.getByRole('button', { name: /节点连不上/ }).click();
  await expect(page.getByText('请问用的是哪个客户端？')).toBeVisible();
  const box = page.getByRole('textbox', { name: '回复内容' });
  await box.fill('请换成 443 端口再试');
  if (isMobile) {
    // 手机键盘没有 Shift，回车只换行，不能误发
    await box.press('Enter');
    await expect(box).toHaveValue('请换成 443 端口再试\n');
    expect(captured.find((c) => c.path === '/ticket/reply')).toBeUndefined();
    await box.fill('请换成 443 端口再试');
    await page.getByRole('button', { name: '发送' }).click();
  } else {
    await box.press('Enter');
  }
  await expect.poll(() => captured.find((c) => c.path === '/ticket/reply')?.body).toEqual({ id: 31, message: '请换成 443 端口再试' });
  await page.getByRole('button', { name: '关闭工单' }).click();
  await page.locator('.modal').getByRole('button', { name: '关闭工单' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/ticket/close')?.body).toEqual({ id: 31 });
  expect(errors).toEqual([]);
});

test('列表写入期间不重复切换或基于旧数据排序，保存完成才解锁 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  const sort = page.getByRole('button', { name: '调整顺序' });
  for (const [section, name, endpoint] of [
    ['knowledge', '常见问题 显示', 'knowledge/show'],
    ['nodes', '日本 02 显示', 'server/manage/update'],
    ['notices', '维护通知 显示', 'notice/show'],
  ]) {
    await page.goto('/assets/admin-next/#/' + section);
    let release!: () => void;
    const wait = new Promise<void>(resolve => { release = resolve; });
    await page.route('**/' + endpoint, async route => { await wait; await route.fallback(); }, { times: 1 });
    const toggle = page.getByRole('switch', { name });
    await page.locator('label.switch').filter({ has: toggle }).click();
    await expect(toggle).toBeDisabled();
    await expect(sort).toBeDisabled();
    release();
    await expect(toggle).toBeEnabled();
    await expect(sort).toBeEnabled();
  }
  await sort.click();
  await expect(page.getByRole('button', { name: '添加公告' })).toBeDisabled();
  const down = page.getByRole('button', { name: '下移' }).first();
  await down.click();
  let finish!: () => void;
  const saving = new Promise<void>(resolve => { finish = resolve; });
  await page.route('**/notice/sort', async route => { await saving; await route.fallback(); });
  const save = page.getByRole('button', { name: '保存排序' });
  await save.click();
  await expect(down).toBeDisabled();
  await expect(page.getByRole('button', { name: '取消', exact: true })).toBeDisabled();
  finish();
  await expect(save).toHaveCount(0);
  await expect(sort).toBeEnabled();
});

test('公告与知识库：保存、显示开关和排序的请求格式', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/notices');
  await expect(page.getByText('春节活动', { exact: true })).toBeVisible();
  await page.locator('label.switch').filter({ has: page.getByRole('switch', { name: '维护通知 显示' }) }).click();
  await expect.poll(() => captured.find((c) => c.path === '/notice/show')?.body).toEqual({ id: 42 });
  await page.getByRole('button', { name: '添加公告' }).click();
  await page.locator('.drawer label:has-text("标题") input').fill('新节点上线');
  await page.getByRole('textbox', { name: '公告内容' }).fill('新加坡节点已上线');
  await page.locator('.drawer .tag-input input').fill('上新');
  await page.locator('.drawer .tag-input input').press('Enter');
  await page.getByRole('button', { name: '发布' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/notice/save')?.body).toEqual({ title: '新节点上线', content: '新加坡节点已上线', img_url: null, tags: ['上新'], show: true });
  await expect(page.locator('.drawer')).toHaveCount(0);
  await expect.poll(() => captured.gets.filter(g => g.path === '/notice/fetch').length).toBeGreaterThanOrEqual(3);
  await page.getByRole('button', { name: '调整顺序' }).click();
  await page.getByRole('button', { name: '下移' }).first().click();
  await page.getByRole('button', { name: '保存排序' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/notice/sort')?.body).toEqual({ ids: [42, 41] });

  await page.goto('/assets/admin-next/#/knowledge');
  await page.getByText('Windows 教程', { exact: true }).click();
  await expect(page.getByRole('textbox', { name: '内容' })).toHaveValue('# 第一步\n下载客户端');
  expect(captured.gets.find((g) => g.path === '/knowledge/fetch' && g.query.id)?.query).toEqual({ id: '51' });
  await page.locator('.drawer label:has-text("标题") input').fill('Windows 使用教程');
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/knowledge/save')?.body).toEqual({ id: 51, title: 'Windows 使用教程', category: '使用教程', language: 'zh-CN', body: '# 第一步\n下载客户端', show: true });
  expect(errors).toEqual([]);
});

test('套餐接口中断不把优惠券关联项标为已删除，重试后保留勾选 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  let offline = true;
  await page.route('**/plan/fetch*', (r) => offline
    ? r.fulfill({ status: 503, json: { message: '套餐暂不可用' } })
    : r.fallback());
  await page.goto('/assets/admin-next/#/coupons');
  await page.getByText('新年券', { exact: true }).click();
  const drawer = page.locator('.drawer');
  await expect(drawer.getByText('套餐加载失败')).toBeVisible();
  await expect(drawer.getByText(/已删除/)).toHaveCount(0);
  offline = false;
  await drawer.getByRole('button', { name: '重新加载套餐' }).click();
  await expect(drawer.locator('.check-item', { hasText: '标准套餐' }).getByRole('checkbox')).toBeChecked();
});

test('优惠券：金额按分提交、启用开关走 coupon/update', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/coupons');
  await expect(page.getByText('新年券', { exact: true })).toBeVisible();
  await page.locator('label.switch').filter({ has: page.getByRole('switch', { name: '新年券 启用' }) }).click();
  await expect.poll(() => captured.find((c) => c.path === '/coupon/update')?.body).toEqual({ id: 61, show: false });
  await expect(page.getByText('已停用')).toBeVisible();
  await page.getByRole('button', { name: '添加优惠券' }).click();
  await page.locator('.drawer label:has-text("优惠券名称") input').fill('立减 5 元');
  await page.locator('.drawer label:has-text("优惠金额") input').fill('5.5');
  await page.locator('.drawer label:has-text("最大使用次数") input').fill('50');
  await page.locator('.drawer .check-item', { hasText: '标准套餐' }).click();
  await page.locator('.drawer .check-item').filter({ hasText: /^年付$/ }).click();
  await page.getByRole('button', { name: '创建', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/coupon/generate')?.body).toMatchObject({
    name: '立减 5 元', type: 1, value: 550, limit_use: 50, limit_use_with_user: null, limit_plan_ids: [1], limit_period: ['yearly'], code: null,
  });
  expect(errors).toEqual([]);
});

test('优惠券和礼品卡不能将零或小数批量数量悄悄改成单张 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/coupons');
  await page.getByRole('button', { name: '添加优惠券' }).click();
  const drawer = page.locator('.drawer');
  await drawer.locator('label:has-text("优惠券名称") input').fill('批量测试');
  const amount = drawer.locator('label:has-text("优惠金额") input');
  await amount.fill('0.001');
  await drawer.getByRole('button', { name: '创建', exact: true }).click();
  await expect(drawer.getByText('优惠金额最多保留两位小数')).toBeVisible();
  await amount.fill('0.29');
  for (const count of ['0', '1.7']) {
    await drawer.locator('label:has-text("批量生成数量") input').fill(count);
    await drawer.getByRole('button', { name: '批量生成', exact: true }).click();
    await expect(drawer.getByText('批量生成数量须为 1–500 的整数')).toBeVisible();
  }
  expect(captured.some((c) => c.path === '/coupon/generate')).toBe(false);
  await drawer.getByRole('button', { name: '取消' }).click();
  await page.goto('/assets/admin-next/#/gift-cards');
  await page.getByRole('button', { name: '生成兑换码' }).first().click();
  const modal = page.locator('.modal');
  const count = modal.locator('label:has-text("生成数量") input');
  await count.fill('1.5');
  await modal.getByRole('button', { name: '生成', exact: true }).click();
  await expect(modal.getByText('生成数量须为 1–10000 的整数')).toBeVisible();
  await count.fill('3');
  await modal.locator('label:has-text("有效期") input').fill('0');
  await modal.getByRole('button', { name: '生成', exact: true }).click();
  await expect(modal.getByText('有效期须为正整数小时，留空长期有效')).toBeVisible();
  expect(captured.some((c) => c.path === '/gift-card/generate-codes')).toBe(false);
});

test('礼品卡兑换图表显示日期，选择单日仍能看到数据点 @mobile', async ({ page }) => {
  await page.clock.setFixedTime(new Date('2026-04-24T03:00:00Z'));
  await mockApi(page);
  await page.route('**/gift-card/statistics', (route) => route.fulfill({ json: { data: {
    total_stats: { templates_count: 1, active_templates_count: 1, codes_count: 2, used_codes_count: 2, usages_count: 2 },
    daily_usages: [{ date: '2026-04-24', count: 2 }], type_stats: [],
  } } }));
  await login(page);
  await page.goto('/assets/admin-next/#/gift-cards?tab=stats');
  const chart = page.getByRole('img', { name: '趋势图' });
  await expect(chart.locator('text').filter({ hasText: '04-24' })).toBeVisible();
  await page.getByRole('button', { name: '开始日期' }).click();
  const pop = page.locator('[data-scope=date-picker][data-part=content][data-state=open]');
  await pop.getByRole('button', { name: '今天', exact: true }).click();
  await expect(chart.locator('circle[r="4"]')).toHaveCount(1);
  await chart.click();
  await expect(page.locator('.chart-tip-date')).toHaveText('2026-04-24');
  await expect(page.locator('.chart-tip b')).toHaveText('2');
});

test('礼品卡：模板奖励按分和字节提交、生成兑换码', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/gift-cards');
  await page.getByText('新人礼包', { exact: true }).click();
  await expect(page.locator('.drawer label:has-text("奖励余额") input')).toHaveValue('10');
  await expect(page.locator('.drawer label:has-text("奖励流量") input')).toHaveValue('10');
  await page.locator('.drawer label:has-text("增加设备数") input').fill('1');
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/gift-card/update-template')?.body).toMatchObject({
    id: 71, name: '新人礼包', type: 1, status: true, rewards: { balance: 1000, transfer_enable: 10 * 1024 ** 3, device_limit: 1, random_rewards: [] },
    conditions: { new_user_only: false, paid_user_only: false, require_invite: false }, limits: {}, special_config: {},
  });
  await page.getByRole('button', { name: '生成兑换码' }).first().click();
  await page.locator('.modal label:has-text("生成数量") input').fill('5');
  await page.locator('.modal').getByRole('button', { name: '生成', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/gift-card/generate-codes')?.body).toEqual({ template_id: 71, count: 5, prefix: 'GC', max_usage: 1 });
  await expect(page.getByText('GCABC123')).toBeVisible();
  expect(captured.filter((c) => c.path === '/gift-card/codes').pop()?.body).toEqual({ page: 1, per_page: 20, batch_id: 'batch-2' });
  expect(errors).toEqual([]);
});

test('没有批次号的礼品卡仍能查看，部分使用的分享码可暂停并恢复 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  let status = 1;
  await page.route('**/gift-card/codes', route => route.fulfill({ json: {
    data: [{ id: 81, template_id: 71, code: 'GCSHARE123', batch_id: null, status,
      usage_count: 1, max_usage: 2, expires_at: null, created_at: NOW }],
    total: 1, current_page: 1, last_page: 1, per_page: 20,
  } }));
  await page.route('**/gift-card/toggle-code', route => {
    status = route.request().postDataJSON().action === 'disable' ? 3 : 1;
    return route.fulfill({ json: { data: true } });
  });
  await login(page);
  await page.goto('/assets/admin-next/#/gift-cards?tab=codes');
  await expect(page.getByText('GCSHARE123', { exact: true })).toBeVisible();
  const menu = page.getByRole('button', { name: '更多操作' }).first();
  await menu.click();
  await expect(page.getByRole('menuitem', { name: '导出该批次' })).toHaveCount(0);
  await page.getByRole('menuitem', { name: '禁用' }).click();
  await expect(page.locator('.badge').filter({ hasText: /^已禁用$/ }).first()).toBeVisible();
  await menu.click();
  await page.getByRole('menuitem', { name: '启用' }).click();
  await expect(page.getByText('部分使用')).toBeVisible();
  expect(errors).toEqual([]);
});

test('从旧批次生成礼品卡 CSV 后自动清除旧批次筛选 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/gift-cards?tab=codes');
  await page.getByRole('button', { name: '生成兑换码' }).first().click();
  await page.locator('.modal').getByRole('button', { name: '生成', exact: true }).click();
  const lastQuery = () => captured.filter(c => c.path === '/gift-card/codes').pop()?.body;
  await expect.poll(lastQuery).toMatchObject({ batch_id: 'batch-2' });
  await page.route('**/gift-card/generate-codes', route => route.fulfill({ contentType: 'text/csv', body: 'code\nGCNEW123\n' }));
  await page.getByRole('button', { name: '生成兑换码' }).first().click();
  const modal = page.locator('.modal');
  await modal.getByText('生成后下载 CSV').click();
  const downloaded = page.waitForEvent('download');
  await modal.getByRole('button', { name: '生成', exact: true }).click();
  expect((await downloaded).suggestedFilename()).toBe('gift_codes.csv');
  await expect.poll(lastQuery).toEqual({ page: 1, per_page: 20 });
});

test('礼品卡切换为盲盒时清除旧奖励，并阻止空奖池和无效权重 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/gift-cards');
  await page.getByText('新人礼包', { exact: true }).click();
  const drawer = page.locator('.drawer');
  const submit = drawer.getByRole('button', { name: '保存', exact: true });
  const alert = drawer.getByRole('alert');
  await drawer.getByRole('radio', { name: '盲盒礼品卡' }).click();
  await submit.click();
  await expect(alert).toHaveText('请至少添加一项随机奖励');
  await expect(alert).toBeInViewport();
  await drawer.getByText('添加奖励项').click();
  await submit.click();
  await expect(alert).toHaveText('每个随机奖励项都需要有效的奖励内容');
  const weight = drawer.locator('label:has-text("权重") input');
  await weight.fill('0.5');
  await submit.click();
  await expect(alert).toHaveText('随机奖励的权重必须是正整数');
  await weight.fill('1');
  await drawer.locator('.random-item label:has-text("余额") input').fill('2.56');
  const rate = drawer.locator('label:has-text("邀请人奖励比例") input');
  await rate.fill('1.5');
  await submit.click();
  await expect(alert).toHaveText('邀请人奖励比例需在 0 到 1 之间');
  expect(captured.some((c) => c.path === '/gift-card/update-template')).toBe(false);
  await rate.fill('0.25');
  await submit.click();
  await expect.poll(() => captured.find((c) => c.path === '/gift-card/update-template')?.body?.rewards).toEqual({
    random_rewards: [{ weight: 1, balance: 256 }], invite_reward_rate: 0.25,
  });
});

test('流量重置记录筛选参数', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/traffic-reset-logs');
  await expect(page.getByText('用户反馈', { exact: true })).toBeVisible();
  await pick(page.getByRole('combobox', { name: '触发方式' }), 'cron');
  await expect.poll(() => captured.gets.filter((g) => g.path === '/traffic-reset/logs').pop()?.query).toEqual({ trigger_source: 'cron', page: '1', per_page: '20' });
  expect(errors).toEqual([]);
});

test('节点通信：到期通知可设为零宽限或关闭，不提交其它配置 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/settings/server');
  const grace = page.locator('label:has-text("到期通知宽限时间") input');
  await expect(grace).toHaveValue('60');
  await grace.fill('0');
  await page.getByRole('button', { name: '保存', exact: true }).click();
  const saves = () => captured.filter((c) => c.path === '/config/save').map((c) => c.body);
  await expect.poll(saves).toEqual([{ expiry_grace_seconds: 0 }]);
  await page.locator('.setting-switch').filter({ hasText: '到期用户移除通知' }).locator('label.switch').click();
  await expect(grace).toBeHidden();
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(saves).toEqual([{ expiry_grace_seconds: 0 }, { expiry_remove_enable: false }]);
});

test('注册试用套餐重试保留原编号和未保存的站点名称 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.route('**/config/fetch*', (r) => r.fulfill({ json: { data: {
    site: { app_name: 'Xboard', try_out_plan_id: 1, try_out_hour: 2 },
  } } }));
  await page.route('**/plan/fetch*', (r) => r.fulfill({ status: 503, json: { message: '套餐暂不可用' } }), { times: 1 });
  await page.goto('/assets/admin-next/#/settings/site');
  await expect(page.getByText('套餐加载失败')).toBeVisible();
  const plan = page.locator('label:has-text("注册试用") [data-part=trigger]');
  await expect(plan).toContainText('套餐 #1');
  await expect(plan).toBeDisabled();
  const name = page.locator('label:has-text("站点名称") input');
  await name.fill('测试站点');
  await page.getByRole('button', { name: '重新加载套餐' }).click();
  await expect(plan).toContainText('标准套餐');
  await expect(name).toHaveValue('测试站点');
  expect(captured.filter((c) => c.path === '/config/save')).toHaveLength(0);
});

test('三级分销保存校验比例合计和小数位，错误输入不会变成空值 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/settings/invite');
  await page.locator('.setting-switch').filter({ hasText: '三级分销' }).locator('label.switch').click();
  await page.locator('label:has-text("一级邀请人比例") input').fill('60.5');
  await page.locator('label:has-text("二级邀请人比例") input').fill('30');
  const last = page.locator('label:has-text("三级邀请人比例") input');
  const save = page.getByRole('button', { name: '保存', exact: true });
  for (const [value, message] of [['oops', '非负数字'], ['9.009', '两位小数'], ['9.51', '合计不能超过']]) {
    await last.fill(value);
    await save.click();
    await expect(page.locator('.settings-form [role=alert]')).toContainText(message);
  }
  expect(captured.filter((c) => c.path === '/config/save')).toHaveLength(0);
  await last.fill('9.5');
  await save.click();
  await expect.poll(() => captured.find((c) => c.path === '/config/save')?.body).toEqual({
    commission_distribution_enable: true, commission_distribution_l1: 60.5,
    commission_distribution_l2: 30, commission_distribution_l3: 9.5,
  });
  expect(errors).toEqual([]);
});

test('系统配置：只提交改动字段，敏感字段不改不提交，0/1 开关保持数字', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/settings/site');
  await page.locator('label:has-text("站点名称") input').fill('星屿加速');
  await expect(page.getByText('实验性功能')).toHaveCount(0);
  await page.locator('.setting-switch').filter({ hasText: '停止新用户注册' }).locator('label.switch').click();
  await expect(page.getByText('有 2 项修改尚未保存')).toBeVisible();
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/config/save')?.body).toEqual({ app_name: '星屿加速', stop_register: 1 });

  captured.length = 0;
  await page.getByRole('tab', { name: '安全设置' }).click();
  await expect(page.getByText('已设置', { exact: true })).toBeVisible();
  await page.locator('label:has-text("Turnstile 站点密钥") input').fill('site-new');
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/config/save')?.body).toEqual({ turnstile_site_key: 'site-new' });

  captured.length = 0;
  await page.getByRole('textbox', { name: 'Turnstile 密钥' }).fill('new-secret');
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/config/save')?.body).toEqual({ turnstile_secret_key: 'new-secret' });

  // 未保存时切换分组要确认
  await page.getByRole('tab', { name: '邀请与佣金' }).click();
  await page.getByRole("textbox", { name: "提现方式" }).fill('支付宝,USDT,微信');
  await page.getByRole('tab', { name: '节点通信' }).click();
  await expect(page.getByText('放弃未保存的修改？')).toBeVisible();
  await page.locator('.modal').getByRole('button', { name: '取消' }).click();
  captured.length = 0;
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/config/save')?.body).toEqual({ commission_withdraw_method: ['支付宝', 'USDT', '微信'] });
  expect(errors).toEqual([]);
});

test('支付手续费超出精度时保留表单，修正后才提交 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/payments');
  await page.locator('.pay-card').filter({ hasText: '支付宝' }).getByRole('button', { name: '编辑' }).click();
  const drawer = page.locator('.drawer');
  await expect(drawer.locator('.secret-set')).toBeVisible();
  const save = drawer.getByRole('button', { name: '保存' });
  const fixed = drawer.locator('label:has-text("固定手续费") input');
  const percent = drawer.locator('label:has-text("百分比手续费") input');
  await fixed.fill('0.001');
  await save.click();
  await expect(drawer.getByText('固定手续费须为 0 至 21474836.47 元，最多两位小数')).toBeVisible();
  await fixed.fill('0.29');
  await percent.fill('1.005');
  await save.click();
  await expect(drawer.getByText('百分比手续费须为 0 至 99.99，最多两位小数')).toBeVisible();
  await percent.fill('100');
  await save.click();
  await expect(drawer.getByText('百分比手续费须为 0 至 99.99，最多两位小数')).toBeVisible();
  await expect(drawer.getByText(/用户实付 =（抵扣后应付金额/)).toBeVisible();
  expect(captured.some(c => c.path === '/payment/save')).toBe(false);
  await percent.fill('1.50');
  await save.click();
  await expect.poll(() => captured.find(c => c.path === '/payment/save')?.body).toMatchObject({
    handling_fee_fixed: 29, handling_fee_percent: 1.5,
  });
  await expect(drawer).toHaveCount(0);
});

test('支付：固定手续费元转分，编辑时密钥掩码原样发回', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/payments');
  await expect(page.getByText('1.5% + ¥0.29')).toBeVisible();
  await page.getByRole('button', { name: '添加支付方式' }).click();
  await page.locator('.drawer label:has-text("显示名称") input').fill('USDT');
  await pick(page.locator('.drawer label:has-text("支付接口") [data-part=trigger]'), 'EPay');
  await page.locator('.drawer label:has-text("支付网关地址") input').fill('https://p.example.com');
  await page.locator('.drawer label:has-text("商户ID") input').fill('9');
  await page.locator('.drawer input[aria-label="通信密钥"]').fill('k-123');
  await page.locator('.drawer label:has-text("固定手续费") input').fill('0.29');
  await page.locator('.drawer label:has-text("百分比手续费") input').fill('2');
  await page.locator('.drawer').getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/payment/save')?.body).toEqual({
    name: 'USDT', icon: null, payment: 'EPay', config: { url: 'https://p.example.com', pid: '9', api_version: 'v1', key: 'k-123' }, notify_domain: null, handling_fee_fixed: 29, handling_fee_percent: 2,
  });

  captured.length = 0;
  await page.locator('.pay-card').filter({ hasText: '支付宝' }).getByRole('button', { name: '编辑' }).click();
  await expect(page.locator('.drawer .secret-set')).toBeVisible();
  await page.locator('.drawer').getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/payment/save')?.body).toEqual({
    id: 1, name: '支付宝', icon: null, payment: 'EPay', config: { url: 'https://pay.example.com', pid: '1001', api_version: 'v1', key: '****************' }, notify_domain: null, handling_fee_fixed: 29, handling_fee_percent: 1.5,
  });
  await page.locator('label.switch').filter({ has: page.getByRole('switch', { name: '微信支付 启用' }) }).click();
  await expect.poll(() => captured.find((c) => c.path === '/payment/show')?.body).toEqual({ id: 2 });
});

test('订阅编辑器阻止覆盖无效模板并支持单独保存 Loon @mobile', async ({ page }) => {
  const requests = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/settings/subscribe_template');
  const saves = () => requests.filter(r => r.path === '/config/save');
  const select = (name: string) => page.getByRole('tab', { name, exact: true }).click();
  const save = page.getByRole('button', { name: '保存', exact: true });
  await select('Sing-box');
  const editor = page.getByRole('textbox', { name: 'Sing-box 订阅模板' });
  await editor.fill('{"outbounds":');
  await select('Clash');
  await save.click();
  await expect(editor).toBeVisible();
  await expect(page.getByText(/JSON 格式有误/)).toBeVisible();
  await editor.fill('{"outbounds":[]}');
  await select('Loon');
  const loon = page.getByRole('textbox', { name: 'Loon 订阅模板' });
  await expect(loon).toHaveValue('[Proxy]\n{{PROXIES}}');
  await loon.fill('[Proxy]');
  await save.click();
  await expect(page.getByRole('alert')).toContainText('PROXIES');
  expect(saves()).toHaveLength(0);
  const config = '[Proxy]\n{{PROXIES}}\n[Rule]\nFINAL,DIRECT';
  await loon.fill(config);
  await save.click();
  await expect.poll(() => saves().map(r => r.body)).toEqual([{ subscribe_template_loon: config }]);
  await expect(save).toBeDisabled();
});

test('订阅设置读取既有客户端规则，只提交实际变更 @mobile', async ({ page }) => {
  const requests = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/settings/subscribe');
  const rules = page.getByRole('textbox', { name: '客户端识别规则' });
  await expect(rules).toHaveValue('sample=clashmeta');
  await expect(page.getByText(/clashmeta、loon、singbox/)).toBeVisible();
  await page.locator('.setting-switch').filter({ hasText: '新用户默认开启流量提醒' }).locator('label.switch').click();
  await page.locator('.setting-switch').filter({ hasText: 'Loon 默认下发完整配置' }).locator('label.switch').click();
  await expect(page.getByRole('switch', { name: '新用户默认开启流量提醒' })).not.toBeChecked();
  await expect(page.getByRole('switch', { name: 'Loon 默认下发完整配置' })).toBeChecked();
  await rules.fill('sample=clashmeta\nextra=singbox');
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(() => requests.filter(r => r.path === '/config/save').map(r => r.body)).toEqual([{
    default_remind_traffic: false, loon_full_config_enable: true, subscribe_ua_rules: 'sample=clashmeta\nextra=singbox',
  }]);
  await expect(page.getByRole('button', { name: '保存', exact: true })).toBeDisabled();
});

test('服务器安装、负载与绑定节点暂时无法读取时，分别提示并支持重试 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.route('**/server/machine/getToken*', r => r.fulfill({ json: { data: { token: 'mock-machine' } } }));
  await page.route('**/server/machine/installCommand*', r => r.fulfill({ json: { data: { command: 'local install preview' } } }));
  for (const endpoint of ['installCommand', 'nodes', 'history']) {
    await page.route('**/server/machine/' + endpoint + '*', r => r.fulfill({
      status: 503, json: { message: endpoint + ' 暂不可用' },
    }), { times: 1 });
  }
  await page.goto('/assets/admin-next/#/machines');
  await page.getByRole('button', { name: '更多操作' }).first().click();
  await page.getByRole('menuitem', { name: '安装命令' }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog.getByText('安装命令加载失败')).toBeVisible();
  await dialog.getByRole('button', { name: '重新加载' }).click();
  await expect(dialog.getByText('local install preview')).toBeVisible();
  await dialog.getByRole('button', { name: '完成' }).click();
  await page.getByText('香港机房 A').click();
  for (const label of ['绑定节点加载失败', '负载趋势加载失败']) {
    await dialog.getByRole('alert').filter({ hasText: label }).getByRole('button', { name: '重新加载' }).click();
  }
  await expect(dialog.getByText('暂无负载记录')).toBeVisible();
  await expect(dialog.getByText('还没有节点')).toBeVisible();
});

test('公告、礼品卡、VPS、异常用户和时间线区分加载失败和空结果 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  const cases = [
    ['notices', 'notice/fetch', '春节活动'],
    ['gift-cards?tab=old', 'gift-card/templates', '新人礼包'],
    ['gift-cards?tab=codes', 'gift-card/codes', 'GCABC123'],
    ['vps', 'vps/fetch', 'VPS 资产'],
    ['risk', 'risk/shared', 'alice@example.com'],
    ['user/operations?id=7', 'user/timeline', '续费 · 标准套餐 · 季付'],
  ];
  for (const [route, endpoint, label] of cases) {
    const msg = endpoint + ' 暂停服务';
    await page.route('**/' + endpoint + '*', r => r.fulfill({ status: 503, json: { message: msg } }), { times: 1 });
    await page.goto('/assets/admin-next/#/' + route);
    await page.getByRole('alert').filter({ hasText: msg }).getByRole('button', { name: '重新加载' }).click();
    await expect(page.getByText(msg)).toHaveCount(0);
    await expect(page.getByText(label, { exact: true }).first()).toBeVisible();
  }
});

test('主题和邮件模板读取失败时可恢复，不能直接保存默认设置 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  for (const endpoint of ['theme/getThemes', 'theme/getThemeConfig', 'mail/template/list', 'mail/template/get']) {
    await page.route('**/' + endpoint + '*', r => r.fulfill({
      status: 503, json: { message: endpoint + ' 暂不可用' },
    }), { times: 1 });
  }
  await page.goto('/assets/admin-next/#/themes');
  await expect(page.getByText('用户端主题加载失败')).toBeVisible();
  await page.getByRole('button', { name: '重新加载' }).click();
  await page.getByRole('button', { name: '主题设置' }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog.getByText('主题设置加载失败')).toBeVisible();
  const save = dialog.getByRole('button', { name: '保存' });
  await expect(save).toBeDisabled();
  expect(captured.filter((c) => c.path === '/theme/saveThemeConfig')).toHaveLength(0);
  await dialog.getByRole('button', { name: '重新加载' }).click();
  await expect(dialog.getByText('主题色')).toBeVisible();
  await expect(save).toBeEnabled();
  await dialog.getByRole('button', { name: '取消' }).click();
  await page.goto('/assets/admin-next/#/mail-templates');
  for (const label of ['模板列表加载失败', '模板加载失败']) {
    await page.getByRole('alert').filter({ hasText: label }).getByRole('button', { name: '重新加载' }).click();
  }
  await expect(page.getByRole('textbox', { name: '模板内容' })).toBeVisible();
  await expect(page.getByRole('alert')).toHaveCount(0);
});

test('支付配置读取失败不误报空列表，表单重试前不可保存 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  for (const endpoint of ['fetch', 'getPaymentMethods', 'getPaymentForm']) {
    await page.route('**/payment/' + endpoint + '*', r => r.fulfill({
      status: 503, json: { message: endpoint + ' 暂不可用' },
    }), { times: 1 });
  }
  await page.goto('/assets/admin-next/#/payments');
  await expect(page.getByText('支付方式加载失败')).toBeVisible();
  await expect(page.getByText('还没有支付方式')).toHaveCount(0);
  await page.getByRole('button', { name: '重新加载' }).click();
  await page.locator('.pay-card').filter({ hasText: '支付宝' }).getByRole('button', { name: '编辑' }).click();
  const dialog = page.getByRole('dialog');
  for (const label of ['支付接口列表加载失败', '支付方式表单加载失败']) {
    await expect(dialog.getByRole('button', { name: '保存' })).toBeDisabled();
    await dialog.getByRole('alert').filter({ hasText: label }).getByRole('button', { name: '重新加载' }).click();
  }
  await expect(dialog.locator('.secret-set')).toBeVisible();
  await expect(dialog.getByRole('button', { name: '保存' })).toBeEnabled();
  expect(captured.filter((c) => c.path === '/payment/save')).toHaveLength(0);
});

test('主题切换和插件保存必须得到有效确认，插件报错保留编辑内容 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.route('**/admin-theme/select', r => r.fulfill({ json: { themes: ['default', 'minimal'], selected: 'minimal' } }));
  await page.goto('/assets/admin-next/#/themes');
  const selector = page.getByText('旧版后台主题', { exact: true }).locator('..').locator('[data-part=trigger]').first();
  await pick(selector, 'default');
  await expect(page.getByText('未能确认保存结果，请刷新后核对')).toBeVisible();
  await expect(page.getByText('旧版后台主题已生效')).toHaveCount(0);
  await expect(selector).toContainText('minimal');

  await page.goto('/assets/admin-next/#/plugins');
  await page.locator('.plugin-list > li').filter({ hasText: 'Telegram' }).getByRole('button', { name: '配置' }).click();
  const drawer = page.locator('.drawer');
  const field = drawer.locator('label:has-text("欢迎标题") input');
  await field.fill('待确认');
  await page.route('**/plugin/config', r => r.fulfill({ json: { status: 'success', data: false } }), { times: 1 });
  const save = drawer.getByRole('button', { name: '保存' });
  await save.click();
  await expect(drawer.getByText('未能确认保存结果，请刷新后核对')).toBeVisible();
  await expect(field).toHaveValue('待确认');
  await expect(page.getByText('插件配置已保存')).toHaveCount(0);
  await save.click();
  await expect(page.getByText('插件配置已保存')).toBeVisible();
});

test('测试邮件和 Webhook 不得把缺少确认的响应当作成功 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/settings/email');
  await page.route('**/config/testSendMail', r => r.fulfill({ json: { data: { email: 'admin@example.test' } } }));
  await page.getByRole('button', { name: '发送测试' }).click();
  await expect(page.getByText('邮件服务未确认发送，请检查发送日志')).toBeVisible();
  await expect(page.getByText('测试邮件已发送到当前管理员邮箱')).toHaveCount(0);
  await page.goto('/assets/admin-next/#/settings/telegram');
  await page.route('**/config/setTelegramWebhook', r => r.fulfill({ json: { data: { success: false } } }));
  await page.getByRole('button', { name: '一键设置' }).click();
  await expect(page.getByText('未能确认保存结果，请刷新后核对')).toBeVisible();
  await expect(page.getByText('Webhook 设置成功')).toHaveCount(0);
});

test('插件、主题、邮件模板：请求格式', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/plugins');
  await page.locator('.plugin-list > li').filter({ hasText: 'EPay' }).getByRole('button', { name: '安装' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/plugin/install')?.body).toEqual({ code: 'epay' });
  await page.locator('.plugin-list > li').filter({ hasText: 'Telegram' }).getByRole('button', { name: '配置' }).click();
  await expect(page.locator('.plugin-config-actions')).toContainText('快捷操作');
  await page.locator('.plugin-config-actions').getByRole('button', { name: '测试连接' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/plugin/telegram/test')?.body).toEqual({});
  await page.locator('.drawer label:has-text("欢迎标题") input').fill('你好');
  await page.locator('.drawer').getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/plugin/config')?.body).toEqual({ code: 'telegram', config: { enable_ticket_notify: true, start_welcome_title: '你好' } });

  await page.goto('/assets/admin-next/#/themes');
  await page.getByRole('button', { name: '主题设置' }).click();
  await pick(page.locator('.drawer label:has-text("主题色") [data-part=trigger]'), 'blue');
  await page.locator('.drawer').getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/theme/saveThemeConfig')?.body).toEqual({ name: 'Xboard', config: { theme_color: 'blue', background_url: '' } });

  await page.goto('/assets/admin-next/#/mail-templates');
  const ta = page.getByRole('textbox', { name: '模板内容' });
  await ta.fill('<p>验证码</p>');
  await page.getByRole('button', { name: '保存' }).click();
  await expect(page.getByText('模板缺少必须的占位符')).toBeVisible();
  await ta.click();
  await page.getByRole('button', { name: /\{\{code\}\}/ }).click();
  await page.getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/mail/template/save')?.body).toEqual({ name: 'verify', subject: 'Xboard - 邮箱验证码', content: '<p>验证码</p>{{code}}' });

  expect(errors).toEqual([]);
});

test('插件自定义管理资源：新版后台显示入口并保留插件调用链 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/plugins');

  const card = page.locator('.plugin-list > li').filter({ hasText: 'subscription_lifecycle' });
  const manage = card.getByRole('button', { name: '管理', exact: true });
  await expect(manage).toBeVisible();
  const dimensions = await card.locator('.plugin-actions').evaluate((container) => {
    const buttons = Array.from(container.querySelectorAll('button'));
    return ['管理', '配置'].map((text) => {
      const style = getComputedStyle(buttons.find((button) => button.textContent?.trim() === text)!);
      return [style.height, style.borderRadius, style.fontSize, style.backgroundColor];
    });
  });
  expect(dimensions[0]).toEqual(dimensions[1]);
  await manage.click();
  await expect.poll(() => page.evaluate(() => (window as any).__subscriptionLifecycleTestResult?.message)).toBe('管理入口调用成功');
  expect(errors).toEqual([]);
});

test('插件资源下载失败可重试，重新筛选后入口仍然唯一 @mobile', async ({ page }) => {
  await mockApi(page);
  let js = 0;
  let css = 0;
  await page.route('**/plugin-assets/subscription_lifecycle/admin.js', (route) => ++js <= 2 ? route.abort() : route.fallback());
  await page.route('**/plugin-assets/subscription_lifecycle/admin.css', (route) => ++css === 1 ? route.abort() : route.fallback());
  await login(page);
  await page.goto('/assets/admin-next/#/plugins');
  const card = page.locator('.plugin-list > li').filter({ hasText: 'subscription_lifecycle' });
  await expect(card.getByRole('alert')).toContainText('管理资源加载失败');
  expect(js).toBe(2);
  await card.getByRole('button', { name: '重新加载' }).click();
  await expect(card.getByRole('button', { name: '管理', exact: true })).toBeVisible();
  await expect(card.getByRole('alert')).toHaveCount(0);
  const search = page.getByPlaceholder('搜索名称、代码或作者');
  await search.fill('Telegram');
  await expect(card).toHaveCount(0);
  await search.clear();
  await expect(card.getByRole('button', { name: '管理', exact: true })).toHaveCount(1);
  await expect(page.locator('script[data-xboard-plugin="subscription_lifecycle"]')).toHaveCount(1);
  await expect(page.locator('link[data-xboard-plugin-style="subscription_lifecycle"]')).toHaveCount(1);
  expect(js).toBe(3);
  expect(css).toBe(2);
});

test('插件列表和配置加载失败时可重试，配置加载前不能保存 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  let list = 0;
  let config = 0;
  await page.route('**/plugin/getPlugins', (route) => ++list === 1 ? route.abort() : route.fallback());
  await page.route('**/plugin/config?**', (route) => ++config === 1 ? route.abort() : route.fallback());
  await login(page);
  await page.goto('/assets/admin-next/#/plugins');
  await expect(page.getByText('插件列表加载失败')).toBeVisible();
  await page.getByRole('button', { name: '重试' }).click();
  await page.locator('.plugin-list > li').filter({ hasText: 'Telegram' }).getByRole('button', { name: '配置' }).click();
  const drawer = page.locator('.drawer');
  await expect(drawer.getByText('插件配置加载失败')).toBeVisible();
  await expect(drawer.getByRole('button', { name: '保存' })).toBeDisabled();
  await drawer.getByRole('button', { name: '重试' }).click();
  await drawer.getByRole('button', { name: '测试连接' }).click();
  await expect.poll(() => captured.filter((c) => c.path === '/plugin/telegram/test').length).toBe(1);
  expect(captured.filter((c) => c.path === '/plugin/config')).toHaveLength(0);
});

test('系统状态：运行状态、失败任务、操作日志 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/system');
  await expect(page.getByText('运行中').first()).toBeVisible();
  await expect(page.getByText('没有检测到运行中的 Horizon')).toBeVisible();
  await expect(page.getByText('xboard-master')).toBeVisible();
  await page.getByRole('tab', { name: '失败任务' }).click();
  await page.getByText('send_email').click();
  await expect(page.locator('.job-detail')).toContainText('Connection refused');
  await page.getByRole('tab', { name: '操作日志' }).click();
  await page.locator('.link-btn').filter({ hasText: 'payment.save' }).click();
  await expect.poll(() => captured.gets.filter((g) => g.path === '/system/getAuditLog').pop()?.query).toEqual({ current: '1', page_size: '20', action: 'payment.save' });
  expect(errors).toEqual([]);
});

test('旧版后台的页面地址会跳到新版对应页面', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/config/system/email');
  await expect(page).toHaveURL(/#\/settings\/email$/);
  await expect(page.getByRole('heading', { name: '系统配置' })).toBeVisible();
  await page.goto('/assets/admin-next/#/user/manage');
  await expect(page).toHaveURL(/#\/users$/);
});

test('经营分析：时间段参数、KPI 对比、到期未续召回邮件发给名单里的人 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/analytics');
  await expect(page.getByRole('heading', { name: '经营分析' })).toBeVisible();
  await expect(page.getByText('¥38420.00')).toBeVisible();
  await expect(page.getByText('68.2%')).toBeVisible();
  const last = () => captured.gets.filter((g) => g.path === '/analytics/overview').at(-1)?.query;
  expect(Number(new Date(last()!.end_date)) - Number(new Date(last()!.start_date))).toBe(29 * 86400000);

  await page.getByRole('radio', { name: '7 天' }).click();
  await expect.poll(() => Number(new Date(last()!.end_date)) - Number(new Date(last()!.start_date))).toBe(6 * 86400000);

  await expect(page.getByText('wang@qq.com')).toBeVisible();
  await page.getByRole('button', { name: '给全部发召回邮件' }).click();
  await expect(page.getByText('收件人：近 30 天到期未续的 4 人')).toBeVisible();
  await page.getByRole('button', { name: '发送', exact: true }).click();
  await page.getByRole('button', { name: '发送', exact: true }).last().click();
  await expect.poll(() => captured.find((c) => c.path === '/user/sendMail')?.body).toMatchObject({ scope: 'selected', user_ids: [201, 202, 203, 204] });
  expect(errors).toEqual([]);
});

test('经营分析刷新全部卡片，报表失败时禁用旧数据操作并支持单独重试 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/analytics');
  await expect(page.getByText('¥38420.00')).toBeVisible();
  await expect(page.getByText('wang@qq.com')).toBeVisible();
  const download = page.getByRole('button', { name: '导出 CSV' });
  const recall = page.getByRole('button', { name: '给全部发召回邮件' });
  await expect(download).toBeEnabled();
  await expect(page.locator('.cohort')).toBeVisible();
  await expect(page.locator('.funnel')).toBeVisible();
  for (const method of ['overview', 'churn', 'retention', 'funnel', 'monthly']) {
    await page.route('**/analytics/' + method + '*', r => r.fulfill({
      status: 503, json: { message: method + ' 服务暂不可用' },
    }), { times: 1 });
  }
  await page.getByRole('button', { name: '刷新', exact: true }).click();
  await expect(page.getByText('到期与留存数据加载失败')).toHaveCount(2);
  await expect(page.getByText('churn 服务暂不可用')).toBeVisible();
  await expect(page.getByText('统计数据加载失败')).toBeVisible();
  await expect(page.getByText('漏斗数据加载失败')).toBeVisible();
  await expect(page.getByText('报表加载失败')).toBeVisible();
  await expect(download).toBeDisabled();
  await expect(recall).toBeDisabled();
  await expect(page.getByText('wang@qq.com')).toHaveCount(0);
  await expect(page.getByText('¥38420.00')).toHaveCount(0);
  for (const method of ['monthly', 'retention', 'churn', 'funnel', 'overview']) {
    await page.getByRole('alert').filter({ hasText: method + ' 服务暂不可用' }).first()
      .getByRole('button', { name: '重新加载' }).click();
  }
  await expect(download).toBeEnabled();
  await expect(recall).toBeEnabled();
  await expect(page.getByText('¥38420.00')).toBeVisible();
  await expect(page.getByText('wang@qq.com')).toBeVisible();
  await expect(page.locator('.cohort')).toBeVisible();
  await expect(page.getByRole('alert')).toHaveCount(0);
  // Chrome also logs the five deliberately simulated HTTP failures.
  expect(errors.filter((message) => !/^Failed to load resource:.*\b503\b/.test(message))).toEqual([]);
});

test('创建用户和批量更换套餐在套餐列表失败时可重试，保留表单 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  let offline = true;
  await page.route('**/plan/fetch*', r => offline
    ? r.fulfill({ status: 503, json: { message: '临时中断' } }) : r.fallback());
  await page.goto('/assets/admin-next/#/users');
  await page.getByRole('button', { name: '创建用户' }).click();
  const dialog = page.getByRole('dialog');
  const input = dialog.getByPlaceholder('账号', { exact: true });
  const retry = dialog.getByRole('button', { name: '重新加载套餐' });
  await input.fill('new-user');
  await expect(dialog.getByText('继续创建将不分配套餐')).toBeVisible();
  await retry.click();
  await expect(retry).toBeVisible();
  await expect(input).toHaveValue('new-user');
  await dialog.getByRole('button', { name: '取消', exact: true }).click();
  await page.getByRole('button', { name: '批量操作' }).click();
  await page.getByRole('menuitem', { name: /更换套餐：全部用户/ }).click();
  const preview = dialog.getByRole('button', { name: '预览影响人数' });
  await expect(preview).toBeDisabled();
  offline = false;
  await retry.click();
  await expect(preview).toBeEnabled();
  await pick(dialog.getByRole('combobox').last(), '1');
  await expect(dialog.getByText('标准套餐', { exact: true }).first()).toBeVisible();
  expect(captured.filter(c => ['/user/generate', '/user/batchUpdate'].includes(c.path))).toHaveLength(0);
});

test('输入搜索条件后到新结果返回前不允许按旧范围批量操作 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  const menu = page.getByRole('button', { name: '批量操作' });
  await expect(menu).toBeEnabled();
  let release!: () => void;
  let requested = false;
  const gate = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/user/fetch', async route => {
    requested = true;
    await gate;
    await route.fallback();
  });
  await page.getByRole('textbox', { name: '搜索邮箱' }).fill('alice');
  await expect(menu).toBeDisabled();
  await expect.poll(() => requested).toBe(true);
  await expect(menu).toBeDisabled();
  release();
  await expect(menu).toBeEnabled();
  await menu.click();
  await expect(page.getByRole('menuitem', { name: /发送邮件：筛选结果/ })).toBeVisible();
  await expect(page.getByRole('menuitem', { name: /全部用户/ })).toHaveCount(0);
  expect(captured.filter(c => c.path === '/user/fetch').at(-1)?.body.filter).toEqual([{ id: 'email', value: 'alice' }]);
});

test('高级筛选中未填的条件不能被静默丢弃 @mobile', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await page.getByRole('button', { name: '高级筛选' }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByRole('textbox').first().fill('alice');
  await dialog.getByRole('button', { name: '添加条件' }).click();
  await dialog.getByRole('button', { name: '应用筛选' }).click();
  await expect(dialog.getByRole('alert')).toContainText('请补全筛选条件');
  await expect(page).not.toHaveURL(/adv=/);
  await dialog.getByRole('button', { name: '删除条件' }).last().click();
  await dialog.getByRole('button', { name: '应用筛选' }).click();
  await expect(dialog).toHaveCount(0);
  await expect.poll(() => captured.filter(c => c.path === '/user/fetch').at(-1)?.body.filter)
    .toEqual([{ id: 'email', value: 'alice' }]);
});

test('用户批量操作：延长到期、更换套餐的请求格式', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await expect(page.getByText('alice@example.com', { exact: true })).toBeVisible();
  await page.locator('tbody .pk-box').first().click();
  await page.getByRole('button', { name: '批量操作' }).click();
  await page.getByRole('menuitem', { name: /延长到期：已选 1 个/ }).click();
  await page.getByRole('button', { name: '7 天' }).click();
  await page.getByRole('button', { name: '预览影响人数' }).click();
  await page.getByRole('button', { name: '确认执行' }).click();
  await expect.poll(() => captured.filter((c) => c.path === '/user/batchUpdate').at(1)?.body.confirmation).toBe('a'.repeat(64));
  await expect.poll(() => captured.find((c) => c.path === '/user/batchUpdate')?.body).toEqual({ scope: 'selected', user_ids: [7], action: 'extend', days: 7, include_expired: false });

  await page.getByRole('button', { name: '批量操作' }).click();
  await page.getByRole('menuitem', { name: /更换套餐：全部用户/ }).click();
  await pick(page.getByRole('combobox').last(), '1');
  await page.getByRole('button', { name: '预览影响人数' }).click();
  await expect(page.getByRole('button', { name: '确认执行' })).toBeDisabled();
  await page.getByRole('textbox').last().fill('全部用户');
  await page.getByRole('button', { name: '确认执行' }).click();
  await expect.poll(() => captured.filter((c) => c.path === '/user/batchUpdate').at(-1)?.body).toEqual({ scope: 'all', action: 'set_plan', plan_id: 1, confirmation: 'a'.repeat(64) });
  expect(errors).toEqual([]);
});

test('异常用户：四类列表、仅封禁指定邀请人、按注册 IP 跳到用户筛选 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/risk');
  await expect(page.getByRole('heading', { name: '异常用户' })).toBeVisible();
  await expect(page.getByText('alice@example.com')).toBeVisible();
  await expect(page.getByText('限 2 台')).toBeVisible();

  await page.getByRole('button', { name: /流量突增/ }).click();
  await expect(page.getByText('40 倍')).toBeVisible();
  await page.getByRole('radio', { name: '昨天' }).click();
  await expect.poll(() => captured.gets.filter((g) => g.path === '/risk/traffic').length).toBeGreaterThan(1);

  await page.getByRole('button', { name: /邀请异常/ }).click();
  await expect(page.getByText('被邀请人同 IP 注册', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: '更多操作' }).first().click();
  await page.getByRole('menuitem', { name: '封禁邀请人' }).click();
  await page.getByRole('button', { name: '确认封禁' }).click();
  await expect.poll(() => captured.filter((c) => c.path === '/user/ban').map((c) => c.body)).toEqual([
    { scope: 'selected', user_ids: [2] },
  ]);

  await page.getByRole('button', { name: /同 IP 批量注册/ }).click();
  await page.getByRole('button', { name: '更多操作' }).first().click();
  await page.getByRole('menuitem', { name: '在用户管理中查看' }).click();
  await expect(page.getByText('注册 IP 等于 5.5.5.5')).toBeVisible();
  await expect.poll(() => captured.filter((c) => c.path === '/user/fetch').at(-1)?.body?.filter).toContainEqual({ id: 'register_ip', value: 'eq:5.5.5.5' });
  expect(errors).toEqual([]);
});

test('经营分析：注册转化漏斗按来源切换 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/analytics');
  await expect(page.getByText('注册转化漏斗')).toBeVisible();
  await expect(page.getByText('35.4%', { exact: true })).toBeVisible();
  await expect(page.getByText('58.1% 的人注册当天就付了款')).toBeVisible();
  await page.getByRole('radio', { name: '邀请', exact: true }).click();
  await expect(page.getByText('44.2%').first()).toBeVisible();
  await page.getByRole('radio', { name: '7 天' }).click();
  await expect.poll(() => captured.gets.filter((g) => g.path === '/analytics/funnel').length).toBeGreaterThan(1);
  expect(errors).toEqual([]);
});

test('节点趋势、告警中心与仪表盘告警横幅 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await expect(page.getByText('3 项需要处理')).toBeVisible();
  await page.getByText('3 项需要处理').click();
  await expect(page.getByRole('heading', { name: '告警中心' })).toBeVisible();
  await expect(page.getByText('香港 01 · IPLC 已用 94%')).toBeVisible();
  await expect(page.getByText(/节点掉线|节点离线/)).toHaveCount(0);
  await page.getByRole('button', { name: /去处理/ }).first().click();

  await expect(page.getByRole('heading', { name: '节点趋势' })).toBeVisible();
  await expect(page.getByText('3 小时 5 分')).toBeVisible();
  await expect(page.getByText('同主节点')).toBeVisible();

  expect(errors).toEqual([]);
});

test('节点趋势刷新失败时提示重试，不继续用旧数据冒充刷新结果 @mobile', async ({ page }) => {
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/server-trend');
  const online = page.locator('.kpi-mini').filter({ hasText: '当前在线' });
  await expect(online).toBeVisible();
  await page.route('**/server/trend/overview*', (r) => r.fulfill({ status: 503, json: { message: '请稍后重试' } }), { times: 1 });
  await page.getByRole('button', { name: '刷新', exact: true }).click();
  await expect(page.getByText('节点趋势加载失败')).toBeVisible();
  await expect(online).toHaveCount(0);
  await page.getByRole('button', { name: '重新加载', exact: true }).click();
  await expect(online).toBeVisible();
});

test('节点趋势兼容字符串计数和缺失的采样数组 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  const trend = serverTrend();
  await page.route('**/server/trend/overview*', (r) => r.fulfill({ json: { data: { ...trend, nodes: [
    { ...trend.nodes[0], online: '12', u: '512', d: '512', transfer_enable: '2048', online_24h: ['12'], traffic_14d: null },
    { ...trend.nodes[1], online: '6', online_24h: null, is_online: '0', traffic_14d: null },
  ] } } }));
  await page.goto('/assets/admin-next/#/server-trend');
  await expect(page.locator('.kpi-mini').filter({ hasText: '当前在线' }).locator('b')).toHaveText('18');
  await expect(page.locator('.kpi-mini').filter({ hasText: '正在掉线' }).locator('b')).toHaveText('1');
  await expect(page.locator('.limit-cell').first()).toContainText('1.0 KB / 2 KB · 50%');
  expect(errors).toEqual([]);
});

test('月度报表导出 CSV @mobile', async ({ page }) => {
  // 2027-01-01 00:05 in the configured Asia/Shanghai browser, still 2026 in UTC.
  await page.clock.setFixedTime(new Date('2026-12-31T16:05:00Z'));
  const year = 2027;
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/analytics');
  await expect(page.getByText('月度报表')).toBeVisible();
  await expect(page.getByText(`${year}-01`, { exact: true })).toBeVisible();
  await expect(page.getByText(`${year}-02`, { exact: true })).toHaveCount(0);
  const download = page.waitForEvent('download');
  await page.getByRole('button', { name: '导出 CSV' }).click();
  const file = await download;
  expect(file.suggestedFilename()).toBe(`monthly-report-${year}.csv`);
  await page.getByRole('radio', { name: String(year - 1) }).click();
  await expect.poll(() => captured.gets.filter((g) => g.path === '/analytics/monthly').at(-1)?.query.year).toBe(String(year - 1));
  await expect(page.getByText(`${year - 1}-12`, { exact: true })).toBeVisible();
  expect(errors).toEqual([]);
});

test('用户时间线、选中用户即时发送', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/users');
  await page.getByText('alice@example.com', { exact: true }).click();
  await page.getByRole('tab', { name: '时间线' }).click();
  await expect(page.getByText('续费 · 标准套餐 · 季付')).toBeVisible();
  await expect.poll(() => captured.gets.find((g) => g.path === '/user/timeline')?.query.id).toBe('7');
  await page.getByRole('radio', { name: '后台操作' }).click();
  await expect(page.getByText('延长到期 7 天')).toBeVisible();
  await expect(page.getByText('续费 · 标准套餐 · 季付')).toHaveCount(0);
  await page.keyboard.press('Escape');

  await page.locator('tbody .pk-box').first().click();
  await page.getByRole('button', { name: '批量操作' }).click();
  await page.getByRole('menuitem', { name: /发送邮件：已选 1 个/ }).click();
  await page.getByLabel('主题').fill('活动');
  await page.locator('.modal textarea').fill('你好');
  await expect(page.getByText('定时发送')).toHaveCount(0);
  await page.getByRole('button', { name: '发送', exact: true }).last().click();
  await page.getByRole('button', { name: '发送', exact: true }).last().click();
  await expect.poll(() => captured.find((c) => c.path === '/user/sendMail')?.body).toEqual({
    scope: 'selected', user_ids: [7], subject: '活动', content: '你好',
  });
  expect(errors).toEqual([]);
});

test('VPS 资产：卡片、到期颜色、筛选、编辑提交和删除二次确认 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/vps');
  await expect(page.getByRole('heading', { name: 'VPS 资产' })).toBeVisible();
  // 已退订不计入总数；30 天内到期 4 台
  await expect(page.locator('.vps-kpi').first()).toContainText('7');
  await expect(page.locator('.vps-kpi').nth(2)).toContainText('4');

  const card = (name: string) => page.locator('.vps-card', { has: page.getByText(name, { exact: true }) });
  await expect(card('日本住宅出口').locator('.vps-expiry')).toHaveClass(/is-danger/);
  await expect(card('香港入口机').locator('.vps-expiry')).toHaveClass(/is-warn/);
  await expect(card('美西住宅出口').locator('.vps-expiry')).toHaveClass(/is-expired/);
  await expect(card('美西住宅出口')).toContainText('已过期 3 天');
  await expect(card('商城主站')).toContainText('自动续费');
  await expect(card('洛杉矶中转')).toContainText('约 $3.83/月');

  await pick(page.getByLabel('按商家筛选'), 'vps.cat');
  await expect(page.locator('.vps-card')).toHaveCount(2);
  await pick(page.getByLabel('按商家筛选'), '');
  await page.getByRole('radio', { name: /备用/ }).click();
  await expect(page.locator('.vps-card')).toHaveCount(1);
  await page.getByRole('radio', { name: /全部/ }).click();

  await card('香港入口机').getByRole('button', { name: '香港入口机 的操作' }).click();
  await page.getByRole('menuitem', { name: '编辑' }).click();
  await page.locator('.modal label:has-text("本月已用") input').fill('950');
  await page.getByRole('button', { name: '保存', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/vps/save')?.body).toMatchObject({
    id: 1, name: '香港入口机', provider: 'RakSmart', traffic_used_gb: '950', machine_id: '3', status: 'active', auto_renew: false,
    expires_at: vpsFetch().items[0].expires_at, // 没改日期时保留原时间戳
  });

  // 菜单遇到滚动会自动关闭：先把卡片滚到视口中间再打开
  // 弹窗关闭后焦点会回到原来的菜单按钮（页面会滚回去），等弹窗完全关掉再操作
  await expect(page.locator('.modal')).toHaveCount(0);
  await expect(page.getByText('已保存')).toBeVisible();
  // 「已保存」提示会盖住手机底部的动作面板，等它消失
  await expect(page.getByText('已保存')).toBeHidden({ timeout: 10_000 });
  // 滚动事件在下一帧才派发，等两帧再点，免得刚打开的菜单被滚动关掉
  await card('新加坡灾备').evaluate((el) => new Promise<void>((resolve) => {
    el.scrollIntoView({ block: 'center', behavior: 'instant' });
    requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
  }));
  await card('新加坡灾备').getByRole('button', { name: '新加坡灾备 的操作' }).click();
  await page.getByRole('menuitem', { name: '删除' }).click();
  await expect(page.getByRole('heading', { name: '删除「新加坡灾备」？' })).toBeVisible();
  expect(captured.find((c) => c.path === '/vps/drop')).toBeUndefined();
  expect(errors).toEqual([]);
});

test('表单控件：下拉开着时 Esc / 返回键只关下拉，数字框加减按钮，日期选择 @mobile', async ({ page, isMobile }) => {
  const errors = collectErrors(page);
  await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/vps');
  await page.locator('.vps-card').first().getByRole('button', { name: /的操作/ }).click({ force: true });
  await page.getByRole('menuitem', { name: '编辑' }).click();
  const modal = page.locator('.modal');
  await expect(modal).toBeVisible();

  const cycle = modal.locator('label:has-text("计费周期") [data-part=trigger]');
  await cycle.click();
  await expect(page.locator('[data-scope=select][data-part=content][data-state=open]')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('[data-scope=select][data-part=content][data-state=open]')).toHaveCount(0);
  await expect(modal).toBeVisible();
  if (isMobile) {
    // 手机上下拉是底部抽屉，返回键先关它
    await cycle.click();
    await page.goBack();
    await expect(page.locator('[data-scope=select][data-part=content][data-state=open]')).toHaveCount(0);
    await expect(modal).toBeVisible();
  }
  await pick(cycle, 'yearly');
  await expect(cycle).toContainText('年付');

  // 数字框：加减按钮按 step 变化，不低于 min
  const port = modal.locator('label:has-text("SSH 端口")');
  const portInput = port.locator('input');
  await portInput.fill('1');
  await port.getByRole('button', { name: '减少' }).click({ force: true });
  await expect(portInput).toHaveValue('1');
  await port.getByRole('button', { name: '增加' }).click();
  await expect(portInput).toHaveValue('2');
  await portInput.press('ArrowUp');
  await expect(portInput).toHaveValue('3');

  // 日期：点日历里的日子，触发框显示新日期
  const buy = modal.locator('label:has-text("购买日") [data-part=trigger]');
  await buy.click();
  const pop = page.locator('[data-scope=date-picker][data-part=content][data-state=open]');
  await pop.locator('[data-part=table-cell-trigger]:not([data-outside-range])').first().click();
  await expect(buy).toContainText(/\d{4}-\d{2}-01/);
  expect(errors).toEqual([]);
});


test('MX 传输模板、SNI 和自定义参数可往返 @mobile', async ({ page }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/nodes');
  await page.getByRole('button', { name: '添加节点' }).click();
  await page.getByRole('radio', { name: 'MX', exact: true }).click();
  await page.locator('.drawer label:has-text("节点名称") input').fill('测试 MX');
  await page.locator('.drawer label:has-text("节点地址") input').fill('node.example');
  await page.locator('.drawer label:has-text("连接端口") input').fill('443');
  await page.locator('.drawer label:has-text("服务端口") input').fill('8443');
  await page.locator('.drawer .check-item', { hasText: '基础组' }).click();
  await page.getByRole('tab', { name: 'MX 配置' }).click();
  const transport = page.locator('.drawer label:has-text("传输协议") [data-part=trigger]');
  const editor = page.getByRole('textbox', { name: '传输配置（network_settings）' });
  const settings = async () => JSON.parse(await editor.inputValue());
  await pick(transport, 'mc1');
  const generated = await settings();
  expect(generated.host).toMatch(/^mx-[a-f0-9]{12}\.example$/);
  expect(generated.path).toMatch(/^\/[a-f0-9]{16}$/);
  await page.getByRole('button', { name: '随机生成 SNI' }).click();
  await expect.poll(async () => (await settings()).host).not.toEqual(generated.host);
  await expect(page.locator('.drawer label:has-text("服务器名称指示") input')).toHaveValue((await settings()).host);
  const custom = { host: 'cdn.example', path: '/alpha', mode: 'auto', cidrSegments: ['192.0.2.0/24'] };
  await editor.fill(JSON.stringify(custom));
  await page.getByRole('button', { name: '随机生成 SNI' }).click();
  await pick(transport, 'mundordp');
  expect((await settings()).username).toMatch(/^user[a-f0-9]{12}$/);
  await pick(transport, 'mc1');
  expect(await settings()).toEqual(custom);
  await page.getByRole('button', { name: '添加', exact: true }).click();
  await expect.poll(() => captured.find((c) => c.path === '/server/manage/save')?.body).toMatchObject({
    type: 'mx', protocol_settings: { network: 'mc1', network_settings: custom },
  });
  expect(errors).toEqual([]);
});

test('易支付 V2 保留多行密钥并排除 V1 密钥', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/payments');
  await page.locator('.pay-card').filter({ hasText: '支付宝' }).getByRole('button', { name: '编辑' }).click();
  await pick(page.locator('.drawer label:has-text("认证版本") [data-part=trigger]'), 'v2');
  await expect(page.locator('.drawer input[aria-label="通信密钥"]')).toHaveCount(0);
  await page.locator('.drawer label:has-text("V2 商户私钥") textarea').fill('mock\nmerchant');
  await page.locator('.drawer label:has-text("V2 平台公钥") textarea').fill('mock\nplatform');
  await page.locator('.drawer').getByRole('button', { name: '保存' }).click();
  await expect.poll(() => captured.find((c) => c.path === '/payment/save')?.body.config).toEqual({
    api_version: 'v2', pid: '1001', url: 'https://pay.example.com',
    merchant_private_key: 'mock\nmerchant', platform_public_key: 'mock\nplatform',
  });
});

test('新版时间线、按筛选批量处理和到期提醒 @mobile', async ({ page, isMobile }) => {
  const errors = collectErrors(page);
  const captured = await mockApi(page);
  await login(page);
  if (isMobile) await page.getByRole('button', { name: '打开菜单' }).click();
  await page.getByRole('link', { name: '用户时间线与批量管理' }).click();
  await expect(page).toHaveURL(/#\/user\/operations$/);
  await expect(page.getByRole('heading', { name: '用户时间线与批量管理' })).toBeVisible();
  await page.getByRole('button', { name: '时间线', exact: true }).first().click();
  await expect(page.getByText('续费 · 标准套餐 · 季付')).toBeVisible();
  await page.getByRole('dialog').getByRole('button', { name: '关闭' }).click();
  await page.locator('.table-mobile-check .pk-box:visible, thead .pk-box:visible').first().click();
  await page.getByRole('button', { name: '批量管理', exact: true }).click();
  await expect(page.getByText(/选中的 1 个用户/)).toBeVisible();
  await page.getByRole('button', { name: '取消', exact: true }).click();
  await page.getByLabel('邮箱或用户 ID').fill('alice');
  await expect(page.getByRole('button', { name: '批量管理', exact: true })).toBeDisabled();
  await page.getByRole('button', { name: '筛选', exact: true }).click();
  await expect.poll(() => captured.gets.filter((g) => g.path === '/user/operations').at(-1)?.query.q).toBe('alice');
  await pick(page.getByRole('combobox', { name: '操作范围' }), 'filtered');
  await page.getByRole('button', { name: '批量管理', exact: true }).click();
  await pick(page.getByRole('dialog').getByRole('combobox'), 'add_traffic');
  await page.getByRole('button', { name: '预览影响人数' }).click();
  await expect(page.getByRole('button', { name: '确认执行' })).toBeVisible();
  const batch = () => captured.filter(c => c.path === '/user/batchUpdate');
  expect(batch()).toHaveLength(1);
  expect(batch()[0].body).toEqual({ scope: 'filtered', q: 'alice', action: 'add_traffic', traffic_gb: 10 });
  await page.getByRole('button', { name: '确认执行' }).click();
  await expect.poll(() => batch()[1]?.body.confirmation).toBe('a'.repeat(64));
  await page.getByRole('button', { name: '到期提醒' }).click();
  await page.getByRole('button', { name: '预览人数' }).click();
  await expect(page.getByText(/最后 24 小时 2 人/)).toBeVisible();
  expect(captured.filter(c => c.path === '/user/reminders').map(c => c.body)).toEqual([{ days: 3, enabled: false, preview: true }]);
  await page.getByText('启用 Telegram 到期提醒', { exact: true }).click();
  await expect(page.getByRole('switch', { name: '启用 Telegram 到期提醒' })).toBeChecked();
  await page.getByRole('button', { name: '保存设置' }).click();
  await expect.poll(() => captured.filter(c => c.path === '/user/reminders').at(-1)?.body).toEqual({ days: 3, enabled: true, preview: false });
  expect(errors).toEqual([]);
});

test('旧用户时间线书签保留 ID 并打开新版抽屉', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/user/operations?id=7');
  await expect(page.getByRole('dialog').getByText('续费 · 标准套餐 · 季付')).toBeVisible();
  expect(captured.gets.find(g => g.path === '/user/timeline')?.query.id).toBe('7');
  await page.getByText('续费 · 标准套餐 · 季付').click();
  await expect(page).toHaveURL(/#\/orders\?trade_no=/);
});

test('经营分析到期日历直达新版的到期用户列表', async ({ page }) => {
  const captured = await mockApi(page);
  await login(page);
  await page.goto('/assets/admin-next/#/analytics');
  const day = page.locator('a.cal-cell').first();
  await expect(day).toBeVisible();
  const date = (await day.getAttribute('href'))?.split('expires=')[1];
  expect(date).toMatch(/^\d{4}-\d{2}-\d{2}$/);
  await day.click();
  await expect.poll(() => captured.gets.find(g => g.path === '/user/operations')?.query.expires).toBe(date);
  await expect(page.getByRole('heading', { name: '用户时间线与批量管理' })).toBeVisible();
});

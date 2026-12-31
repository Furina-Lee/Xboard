// 后台接口请求封装。
// 约定与旧后台（public/assets/admin，上游预编译产物）保持一致：
// - 管理接口前缀：/api/v2/{secure_path}/...；通用接口（登录、user/info）前缀：/api/v2/...
// - token 存在 localStorage['XBOARD_ACCESS_TOKEN']，值为 JSON {value, time, expire}，
//   value 是登录接口返回的 auth_data（形如 "Bearer xxx"），直接作为 Authorization 头。
//   两个后台共用这一份登录态，可以来回切换。
// - 响应：成功时 HTTP 200，body 为 {data, ...}；失败时 HTTP 4xx/5xx，body 带 message。

export const TOKEN_KEY = 'XBOARD_ACCESS_TOKEN';
const TOKEN_TTL_SECONDS = 259200; // 与旧后台一致：3 天

export interface AppSettings {
  title: string;
  secure_path: string;
  version?: string;
  logo?: string;
}

export function getSettings(): AppSettings {
  const s = (window as any).settings ?? {};
  return {
    title: s.title || 'Xboard',
    secure_path: s.secure_path || '',
    version: s.version,
    logo: s.logo,
  };
}

// 拒绝存储或磁盘已满时只在当前页面保留登录态，正常情况下仍与旧后台共享。
let pageToken: string | null | undefined;

export function getToken(): string | null {
  try {
    const raw = pageToken === undefined ? localStorage.getItem(TOKEN_KEY) : pageToken;
    if (!raw) return null;
    const parsed = JSON.parse(raw) as { value?: string; expire?: number | null };
    if (typeof parsed?.value !== 'string' || !parsed.value || (parsed.expire != null && parsed.expire <= Date.now())) {
      clearToken();
      return null;
    }
    return parsed.value;
  } catch {
    clearToken();
    return null;
  }
}

export function setToken(authData: string): void {
  const time = Date.now();
  const raw = JSON.stringify({ value: authData, time, expire: time + TOKEN_TTL_SECONDS * 1000 });
  try {
    localStorage.setItem(TOKEN_KEY, raw);
    pageToken = undefined;
  } catch {
    clearToken();
    pageToken = raw;
  }
}

export function clearToken(): void {
  try {
    localStorage.removeItem(TOKEN_KEY);
    pageToken = undefined;
  } catch {
    pageToken = null;
  }
}

export class ApiError extends Error {
  status: number;
  body: any;
  constructor(message: string, status: number, body: any) {
    super(message);
    this.status = status;
    this.body = body;
  }
}

type Listener = () => void;
const unauthorizedListeners = new Set<Listener>();
export function onUnauthorized(fn: Listener): () => void {
  unauthorizedListeners.add(fn);
  return () => unauthorizedListeners.delete(fn);
}

const STATUS_MESSAGES: Record<number, string> = {
  401: '登录已过期，请重新登录',
  403: '没有权限，请用管理员账号登录',
  404: '接口不存在',
  422: '提交的数据有误',
  429: '请求太频繁，请稍后再试',
  500: '服务器出错了',
};

function firstValidationError(body: any): string | null {
  const errors = body?.errors;
  if (errors && typeof errors === 'object') {
    for (const v of Object.values(errors)) {
      if (Array.isArray(v) && v.length) return String(v[0]);
    }
  }
  return null;
}

export interface RequestOptions {
  /** 不加 secure_path 前缀（登录、user/info 等通用接口） */
  raw?: boolean;
  params?: Record<string, unknown>;
  /** 期望拿到文件下载（CSV 导出） */
  blob?: boolean;
  /** 部分旧接口返回空响应，必须通过只读查询确认结果，不能重发写请求。 */
  confirmEmpty?: (signal?: AbortSignal) => Promise<boolean>;
  /** 插件可将有副作用的按钮配置为 GET。 */
  action?: boolean;
  signal?: AbortSignal;
}

function buildQuery(params?: Record<string, unknown>): string {
  if (!params) return '';
  const qs = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) {
    if (v === undefined || v === null || v === '') continue;
    qs.append(k, String(v));
  }
  const s = qs.toString();
  return s ? `?${s}` : '';
}

export function apiUrl(path: string, raw = false): string {
  const prefix = raw ? '/api/v2' : `/api/v2/${getSettings().secure_path}`;
  return prefix + path;
}

const postQueries = new Set([
  '/gift-card/codes', '/gift-card/statistics', '/gift-card/templates', '/gift-card/usages',
  '/order/detail', '/payment/getPaymentForm', '/stat/getStatUser', '/theme/getThemeConfig',
]);

async function request<T>(method: 'GET' | 'POST', path: string, body?: unknown, opts: RequestOptions = {}): Promise<T> {
  // Keep the deadline active through response body reads. A hanging proxy can
  // send headers and then stop. Never replay a mutation after a timeout.
  const read = !opts.action && (method === 'GET' || path.endsWith('/fetch') || postQueries.has(path));
  const timeout = opts.blob || body instanceof FormData ? 300_000 : read ? 30_000 : 90_000;
  const ctrl = new AbortController();
  const cancel = () => ctrl.abort();
  if (opts.signal?.aborted) cancel();
  else opts.signal?.addEventListener('abort', cancel, { once: true });
  let timedOut = false;
  const timer = window.setTimeout(() => {
    timedOut = true;
    cancel();
  }, timeout);
  try {
    return await send<T>(method, path, body, { ...opts, signal: ctrl.signal }, !read);
  } catch (e) {
    if (timedOut && !opts.signal?.aborted) {
      throw new ApiError(read ? '请求超时，请稍后重试' : '请求超时，请先刷新并核对执行结果，避免重复提交', 0, null);
    }
    throw e;
  } finally {
    window.clearTimeout(timer);
    opts.signal?.removeEventListener('abort', cancel);
  }
}

async function send<T>(method: 'GET' | 'POST', path: string, body: unknown, opts: RequestOptions, write: boolean): Promise<T> {
  const isForm = body instanceof FormData;
  const headers: Record<string, string> = { 'Content-Language': 'zh-CN', Accept: 'application/json' };
  // 上传文件时让浏览器自己带 multipart 边界
  if (!isForm) headers['Content-Type'] = 'application/json';
  else headers.Accept = 'application/json'; // 校验失败时让 Laravel 返回 JSON 而不是重定向
  const token = getToken();
  if (token) headers.Authorization = token;

  const res = await fetch(apiUrl(path, opts.raw) + buildQuery(opts.params), {
    method,
    headers,
    body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
    signal: opts.signal,
  });

  if (opts.blob && res.ok) {
    const type = res.headers.get('Content-Type')?.toLowerCase() || '';
    if (!type.includes('json')) {
      // 旧版批量优惠券接口直接输出 CSV，可能沿用 text/html。只读开头以免复制整个文件。
      const file = await res.blob();
      const start = (await file.slice(0, 512).text()).trimStart();
      const [header, firstRow] = start.split(/\r?\n/, 2);
      const invalidCsv = method === 'POST' && (
        (!header.includes(',') && !/^"?code"?$/i.test(header)) ||
        (path !== '/user/dumpCSV' && !firstRow?.trim())
      );
      if (!start || ['<', '{', '['].includes(start[0]) || invalidCsv) {
        throw new ApiError('服务器未返回有效的导出文件', res.status, null);
      }
      return file as T;
    }
  }

  const text = await res.text();
  if (res.ok && opts.confirmEmpty && !text.trim()) {
    if (await opts.confirmEmpty(opts.signal)) return { data: true } as T;
    throw new ApiError('未能确认保存结果，请刷新后核对', res.status, null);
  }
  let json: any = null;
  try {
    json = JSON.parse(text);
  } catch {
    json = null;
  }

  if (!res.ok) {
    if ((res.status === 401 || res.status === 403) && token === getToken()) {
      if (res.status === 401) clearToken();
      unauthorizedListeners.forEach((fn) => fn());
    }
    const msg = firstValidationError(json) || json?.message || STATUS_MESSAGES[res.status] || `请求失败（${res.status}）`;
    throw new ApiError(msg, res.status, json);
  }
  if (json === null) throw new ApiError('服务器返回了无法解析的内容', res.status, null);
  // ApiResponse::fail 的部分错误码（如 200002）会以 HTTP 200 返回，靠 status 字段区分
  if (['fail', 'failed', 'error', false].includes(json.status) || json.success === false || json.ok === false) {
    throw new ApiError(firstValidationError(json) || json.message || '操作失败', res.status, json);
  }
  // 读取开关时 false 是正常值。写入时不能把矛盾的成功文案或空对象当作确认。
  if (write && json !== true) {
    const rejected = json.data === false || json.data === null || json.data?.success === false || json.data?.ok === false;
    // 旧插件可仅返回 message，后台配色接口直接返回主题列表。
    const acknowledged = json.status === 'success' || json.success === true || json.ok === true || json.data != null
      || ((opts.action || path.startsWith('/plugin/')) && typeof json.message === 'string' && json.message.trim())
      || (path.startsWith('/admin-theme/') && Array.isArray(json.themes));
    if (rejected || !acknowledged) {
      throw new ApiError('未能确认保存结果，请刷新后核对', res.status, json);
    }
  }
  if (opts.blob) throw new ApiError(json.message || '服务器未返回有效的导出文件', res.status, json);
  return json as T;
}

export const api = {
  get: <T = any>(path: string, opts?: RequestOptions) => request<T>('GET', path, undefined, opts),
  post: <T = any>(path: string, body?: unknown, opts?: RequestOptions) => request<T>('POST', path, body ?? {}, opts),
  /** 上传单个文件（主题包、插件包），字段名与旧后台一致为 file */
  upload: <T = any>(path: string, file: File, opts?: RequestOptions) => {
    const form = new FormData();
    form.append('file', file);
    return request<T>('POST', path, form, opts);
  },
};

/** 分页接口的返回：{ data: [...], total } */
export interface Paged<T> {
  data: T[];
  total: number;
}

/** 普通接口的返回：{ data } */
export interface Wrapped<T> {
  data: T;
}

export function downloadBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

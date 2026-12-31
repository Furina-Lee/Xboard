import {language} from './BrowserStorage.js?v=0b1ce07d9dd2';

export let symbol = '¥';
export function setCurrency(value) {
  symbol = typeof value === 'string' && value.trim() ? value.trim() : '¥';
}

function money(value = 0, unit = symbol) {
  const cents = Number(value);
  return Number.isFinite(cents) ? unit + (cents / 100).toFixed(2) : '—';
}

function bytes(value = 0) {
  const amount = Number(value);
  if (!Number.isFinite(amount) || amount <= 0) return '0 B';
  const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
  const index = Math.max(0, Math.min(Math.floor(Math.log2(amount) / 10), units.length - 1));
  const size = amount / 1024 ** index;
  return size.toFixed(size >= 100 ? 0 : size >= 10 ? 1 : 2) + ' ' + units[index];
}

function date(value, time = false) {
  if (value == null || value === '' || Number(value) === 0) return '长期有效';
  const stamp = Number(value);
  const d = new Date(stamp >= 1e12 ? stamp : stamp * 1000);
  if (!Number.isFinite(d.getTime())) return '—';
  const opts = {year: 'numeric', month: '2-digit', day: '2-digit'};
  if (time) Object.assign(opts, {hour: '2-digit', minute: '2-digit'});
  return new Intl.DateTimeFormat(language(), opts).format(d);
}

async function copy(value) {
  if (!value) throw Error('没有可复制的内容');
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(value);
      return;
    }
  } catch { /* Use legacy selection in restricted browsers. */ }
  const input = document.createElement('textarea');
  const previous = document.activeElement;
  input.value = value;
  input.readOnly = true;
  input.style.cssText = 'position:fixed;top:0;left:-9999px;opacity:0';
  document.body.append(input);
  try {
    input.select();
    input.setSelectionRange(0, input.value.length);
    if (document.execCommand?.('copy')) return;
  } catch { /* Show the same manual fallback below. */ }
  finally {
    input.remove();
    previous?.focus?.({preventScroll:true});
  }
  throw Error('无法自动复制，请手动复制。');
}

export {money as a, bytes as b, copy as c, date as f};

// Accessing window.localStorage itself may throw in a restricted WebKit context.
// Keep an in-page fallback only for keys whose reads or writes are denied.
export function safeStorage(getStorage) {
  const fallback = new Map();
  return {
    getItem(key) {
      if (fallback.has(key)) return fallback.get(key);
      try { return getStorage().getItem(key); } catch { return null; }
    },
    setItem(key, value) {
      try {
        getStorage().setItem(key, value);
        fallback.delete(key);
      } catch { fallback.set(key, String(value)); }
    },
    removeItem(key) {
      try {
        getStorage().removeItem(key);
        fallback.delete(key);
      } catch { fallback.set(key, null); }
    }
  };
}

export const local = safeStorage(() => window.localStorage);
export const session = safeStorage(() => window.sessionStorage);

// Preserve legacy locale IDs without allowing an unknown key to break navigation.
export function language() {
  const value = local.getItem('lang') || '';
  if (/^en(?:$|[-_])/i.test(value)) return 'en-US';
  return /^zh[-_](?:TW|HK|Hant)(?:$|[-_])/i.test(value) ? 'zh-TW' : 'zh-CN';
}

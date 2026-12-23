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

// Old theme versions stored other language IDs; only these two have navigation labels.
export function language() {
  return /^en(?:$|[-_])/i.test(local.getItem('lang') || '') ? 'en-US' : 'zh-CN';
}

import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react';
import { api, clearToken, getToken, onUnauthorized, setToken } from './api';

export interface AdminProfile {
  email: string;
  avatar_url?: string;
}

interface AuthState {
  token: string | null;
  profile: AdminProfile | null;
  login: (email: string, password: string) => Promise<void>;
  logout: () => void;
}

const AuthContext = createContext<AuthState | null>(null);

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth 必须在 AuthProvider 内使用');
  return ctx;
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [token, setTokenState] = useState<string | null>(() => getToken());
  const [profile, setProfile] = useState<AdminProfile | null>(null);

  useEffect(() => onUnauthorized(() => setTokenState(getToken())), []);

  useEffect(() => {
    if (!token) {
      setProfile(null);
      return;
    }
    let alive = true;
    api
      .get<{ data: AdminProfile }>('/user/info', { raw: true })
      .then((r) => alive && setProfile(r.data))
      .catch(() => undefined);
    return () => {
      alive = false;
    };
  }, [token]);

  const login = useCallback(async (email: string, password: string) => {
    const r = await api.post<{ data: { auth_data: string; is_admin: number | boolean } }>(
      '/passport/auth/login',
      { email, password },
      { raw: true },
    );
    if (!r.data?.is_admin) {
      throw new Error('该账号不是管理员，无法登录后台');
    }
    setToken(r.data.auth_data);
    setTokenState(r.data.auth_data);
  }, []);

  const logout = useCallback(() => {
    clearToken();
    setTokenState(null);
  }, []);

  return <AuthContext.Provider value={{ token, profile, login, logout }}>{children}</AuthContext.Provider>;
}

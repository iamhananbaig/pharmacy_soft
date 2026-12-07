import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import api, { refreshAccessToken, setAccessToken, setActiveBranchHeader, setSessionExpiredHandler } from '@/services/api';
import type { BranchRef, Me } from '@/types/auth';

const BRANCH_KEY = 'pharmacy.branchId';

interface AuthContextType {
  user: Me | null;
  loading: boolean;
  login: (email: string, password: string) => Promise<Me>;
  logout: () => Promise<void>;
  /** Re-reads `/auth/me` (after role or branch changes). */
  reload: () => Promise<void>;
  hasPermission: (permission: string) => boolean;
  branch: BranchRef | null;
  setBranch: (id: number) => void;
}

const AuthContext = createContext<AuthContextType | null>(null);

/** Keeps the stored branch if the user still has it, otherwise the first one. */
function pickBranch(user: Me): BranchRef | null {
  const stored = Number(localStorage.getItem(BRANCH_KEY));
  return user.branches.find((b) => b.id === stored) ?? user.branches[0] ?? null;
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<Me | null>(null);
  const [branch, setBranchState] = useState<BranchRef | null>(null);
  const [loading, setLoading] = useState(true);

  const applyUser = useCallback((me: Me | null) => {
    setUser(me);
    const b = me ? pickBranch(me) : null;
    setBranchState(b);
    setActiveBranchHeader(b?.id ?? null);
  }, []);

  const clear = useCallback(() => {
    setAccessToken(null);
    applyUser(null);
  }, [applyUser]);

  // On load: the access token is gone (memory only), so restore the session from the refresh cookie.
  useEffect(() => {
    setSessionExpiredHandler(() => {
      clear();
      if (!window.location.pathname.startsWith('/login')) window.location.href = '/login';
    });
    (async () => {
      if (await refreshAccessToken()) {
        try {
          applyUser((await api.get<Me>('/auth/me')).data);
        } catch {
          clear();
        }
      }
      setLoading(false);
    })();
  }, [applyUser, clear]);

  const login = useCallback(async (email: string, password: string) => {
    const res = await api.post<{ access_token: string; user: Me }>('/auth/login', { email, password });
    setAccessToken(res.data.access_token);
    applyUser(res.data.user);
    return res.data.user;
  }, [applyUser]);

  const logout = useCallback(async () => {
    try {
      await api.post('/auth/logout');
    } catch {
      // already signed out
    }
    clear();
  }, [clear]);

  const reload = useCallback(async () => {
    applyUser((await api.get<Me>('/auth/me')).data);
  }, [applyUser]);

  const setBranch = useCallback((id: number) => {
    const b = user?.branches.find((x) => x.id === id);
    if (!b) return;
    localStorage.setItem(BRANCH_KEY, String(id));
    setBranchState(b);
    setActiveBranchHeader(id);
  }, [user]);

  const value = useMemo<AuthContextType>(() => ({
    user,
    loading,
    login,
    logout,
    reload,
    hasPermission: (p: string) => !!user && (user.roles.includes('super-admin') || user.permissions.includes(p)),
    branch,
    setBranch,
  }), [user, loading, login, logout, reload, branch, setBranch]);

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

// eslint-disable-next-line react/only-export-components
export function useAuth() {
  const context = useContext(AuthContext);
  if (!context) throw new Error('useAuth must be used within an AuthProvider');
  return context;
}

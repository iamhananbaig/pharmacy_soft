import axios, { AxiosError, type InternalAxiosRequestConfig } from 'axios';

/**
 * API client.
 *
 * - The **access token** (15 min JWT) lives only in memory — never in localStorage.
 * - The **refresh token** is an HttpOnly cookie the browser sends to `/api/v1/auth/*`;
 *   JavaScript can't read it.
 * - On a 401 the client refreshes once and retries. Refreshes are serialised across
 *   tabs with the Web Locks API: two tabs refreshing with the same cookie at once would
 *   look like token theft to the server, which then signs the session out.
 * - Every request carries the active branch in `X-Branch-Id`.
 */
const api = axios.create({
  baseURL: import.meta.env.VITE_API_URL || '/api/v1',
  withCredentials: true,
});

let accessToken: string | null = null;
let branchId: number | null = null;
let onSessionExpired: (() => void) | null = null;

export const setAccessToken = (token: string | null) => { accessToken = token; };
export const setActiveBranchHeader = (id: number | null) => { branchId = id; };
/** Called when the session can't be refreshed (expired, revoked, user deactivated). */
export const setSessionExpiredHandler = (fn: () => void) => { onSessionExpired = fn; };

api.interceptors.request.use((config) => {
  if (accessToken) config.headers.Authorization = `Bearer ${accessToken}`;
  if (branchId) config.headers['X-Branch-Id'] = String(branchId);
  return config;
});

interface TokenResponse { access_token: string; expires_in: number }

let refreshing: Promise<string | null> | null = null;

async function doRefresh(): Promise<string | null> {
  try {
    const res = await axios.post<TokenResponse>(`${api.defaults.baseURL}/auth/refresh`, {}, { withCredentials: true });
    accessToken = res.data.access_token;
    return accessToken;
  } catch {
    accessToken = null;
    return null;
  }
}

/** Gets a new access token from the refresh cookie. One refresh at a time, across all tabs. */
export function refreshAccessToken(): Promise<string | null> {
  refreshing ??= (navigator.locks
    ? navigator.locks.request('pharmacy-auth-refresh', doRefresh)
    : doRefresh()
  ).finally(() => { refreshing = null; });
  return refreshing;
}

const NO_RETRY = ['/auth/login', '/auth/refresh', '/auth/logout'];

api.interceptors.response.use(
  (response) => response,
  async (error: AxiosError) => {
    const config = error.config as (InternalAxiosRequestConfig & { _retried?: boolean }) | undefined;
    const url = config?.url ?? '';
    if (error.response?.status !== 401 || !config || config._retried || NO_RETRY.some((u) => url.endsWith(u))) {
      throw error;
    }
    config._retried = true;
    const token = await refreshAccessToken();
    if (!token) {
      onSessionExpired?.();
      throw error;
    }
    config.headers.Authorization = `Bearer ${token}`;
    return api(config);
  },
);

export default api;

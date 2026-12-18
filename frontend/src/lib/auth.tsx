import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from "react";
import { useQueryClient } from "@tanstack/react-query";
import { ApiError, apiRequest, getAuthToken, setAuthToken } from "@/lib/api";
import { setUploadSessionRefresher } from "@/lib/upload-manager";

export type User = {
  id: number | string;
  name: string;
  email: string;
  phone?: string | null;
  role: "student" | "mentor" | "admin";
  locale: "en" | "he" | "ar";
  country?: string | null;
  college?: { id: number | string; name: string } | null;
  major?: { id: number | string; name: string } | null;
  study_year?: number | string | null;
  avatar_url?: string | null;
  level?: number;
  bio?: string | null;
  notification_preferences?: Record<string, boolean>;
  /** Owner-controlled e-mail visibility (default off). */
  show_email?: boolean;
  provider_plan_active?: boolean;
  /** Mentors only: verification + plan state that gates the provider pages. */
  provider?: ProviderStatus | null;
  created_at?: string;
};

export type ProviderStatus = {
  verification_status: "pending" | "approved" | "rejected";
  rejection_reason?: string | null;
  plan_active: boolean;
  active: boolean;
};

export type Impersonation = { by: { id: number | string; name: string } };

export type StudentVerification = {
  status: "pending" | "approved" | "rejected";
  rejection_reason?: string | null;
};

export type AuthMe = {
  user: User;
  impersonation?: Impersonation | null;
  student_verification?: StudentVerification | null;
  plan?: { id: number | string; code: string; name: string } | null;
  subscription?: { status: string; ends_at?: string | null } | null;
  usage?: {
    mode?: "weekly" | "monthly";
    uploads_used: number;
    uploads_limit: number | null;
    remaining?: number | null;
    period_start?: string;
    renews_at?: string | null;
    timezone?: string;
    max_lecture_minutes?: number | null;
  } | null;
};

type AuthMePayload = Omit<AuthMe, "usage"> & {
  usage?:
    AuthMe["usage"] | { used?: number; limit?: number | null; remaining?: number | null } | null;
};

type AuthContextValue = {
  me: AuthMe | null;
  user: User | null;
  loading: boolean;
  isAuthenticated: boolean;
  login: (email: string, password: string) => Promise<AuthMe>;
  logout: () => Promise<void>;
  refresh: () => Promise<AuthMe | null>;
  /** Swap the session to an impersonation token minted by the admin endpoint. */
  adoptSession: (token: string) => Promise<AuthMe>;
  /** End an impersonation and return to the admin's own account. */
  stopImpersonating: () => Promise<AuthMe>;
  impersonation: Impersonation | null;
};

const AuthContext = createContext<AuthContextValue | null>(null);

/** A session is only real when the payload carries an identifiable user. */
function isUser(value: unknown): value is User {
  if (!value || typeof value !== "object" || Array.isArray(value)) return false;
  const candidate = value as Partial<User>;
  return (
    (typeof candidate.id === "number" || typeof candidate.id === "string") &&
    candidate.id !== "" &&
    typeof candidate.email === "string"
  );
}

/** Returns null when the payload is not a recognisable session, so callers never treat junk as a login. */
function normalizeMe(payload: unknown): AuthMe | null {
  if (!payload || typeof payload !== "object" || Array.isArray(payload)) return null;

  if ("user" in payload) {
    const record = payload as AuthMePayload;
    if (!isUser(record.user)) return null;
    const usage = record.usage;
    if (usage && !("uploads_used" in usage)) {
      return {
        ...record,
        usage: {
          uploads_used: usage.used ?? 0,
          uploads_limit: usage.limit ?? null,
          remaining: usage.remaining ?? null,
        },
      } as AuthMe;
    }
    return record as AuthMe;
  }

  return isUser(payload) ? { user: payload } : null;
}

function invalidSessionError() {
  return new ApiError(
    "We couldn't verify that login. Please check your details and try again.",
    401,
    "INVALID_SESSION",
  );
}

const MAX_SESSION_RETRIES = 3;
const SESSION_RETRY_MS = 2000;
/** The API allows 60 requests a minute, so a throttled session check may need a minute to clear. */
const MAX_THROTTLE_RETRIES = 5;
const MAX_THROTTLE_WAIT_MS = 65_000;

/**
 * How long to wait before re-checking a session whose /auth/me failed for a reason that
 * does not mean "signed out". A 429 carries Retry-After, which is honoured (capped) so a
 * burst of reloads does not drop the user at the sign-in gate while the token is valid.
 */
export function sessionRetryPlan(
  error: unknown,
  attempt: number,
): { retry: boolean; delayMs: number } {
  const throttled = error instanceof ApiError && error.status === 429;
  const max = throttled ? MAX_THROTTLE_RETRIES : MAX_SESSION_RETRIES;
  if (attempt >= max) return { retry: false, delayMs: 0 };
  if (!throttled) return { retry: true, delayMs: SESSION_RETRY_MS };
  const seconds = (error as ApiError).retryAfter;
  const wait = seconds && seconds > 0 ? seconds * 1000 + 250 : SESSION_RETRY_MS * (attempt + 1);
  return { retry: true, delayMs: Math.min(wait, MAX_THROTTLE_WAIT_MS) };
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient();
  const [me, setMe] = useState<AuthMe | null>(null);
  const [loading, setLoading] = useState(true);

  const meRef = useRef<AuthMe | null>(null);
  meRef.current = me;
  const retryTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const retryCount = useRef(0);

  const refresh = useCallback(async (): Promise<AuthMe | null> => {
    if (retryTimer.current) {
      clearTimeout(retryTimer.current);
      retryTimer.current = null;
    }
    if (!getAuthToken()) {
      setMe(null);
      setLoading(false);
      return null;
    }
    try {
      const next = normalizeMe(await apiRequest<unknown>("/auth/me"));
      if (!next) {
        // The token no longer resolves to a user — drop it instead of staying "signed in".
        setAuthToken(null);
        setMe(null);
        setLoading(false);
        return null;
      }
      retryCount.current = 0;
      setMe(next);
      setLoading(false);
      return next;
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        // Confirmed invalid or expired session: the only case that signs the user out.
        setAuthToken(null);
        setMe(null);
        setLoading(false);
        return null;
      }
      // Network failure, aborted request, 429, 5xx: the session may still be valid, so keep
      // the token (and any cached user) and retry shortly instead of signing the user out.
      const plan = sessionRetryPlan(error, retryCount.current);
      if (!meRef.current && plan.retry) {
        retryCount.current += 1;
        // Stay in the loading state while retrying so protected pages don't flash a sign-in gate.
        retryTimer.current = setTimeout(() => void refresh(), plan.delayMs);
        return null;
      }
      setLoading(false);
      return meRef.current;
    }
  }, []);

  useEffect(() => {
    void refresh();
    return () => {
      if (retryTimer.current) clearTimeout(retryTimer.current);
    };
  }, [refresh]);

  // If the session check kept failing, try again when the user returns to the tab.
  useEffect(() => {
    const onFocus = () => {
      if (!meRef.current && getAuthToken()) {
        retryCount.current = 0;
        void refresh();
      }
    };
    window.addEventListener("focus", onFocus);
    return () => window.removeEventListener("focus", onFocus);
  }, [refresh]);

  // Background uploads live outside React, so hand them a way to refresh the quota
  // once a lecture lands.
  useEffect(() => {
    setUploadSessionRefresher(refresh);
    return () => setUploadSessionRefresher(null);
  }, [refresh]);

  const login = useCallback(async (email: string, password: string) => {
    const result = await apiRequest<{ token?: unknown; user?: unknown }>("/auth/login", {
      method: "POST",
      auth: false,
      body: { email, password },
    });

    // Only a real bearer token counts as a successful login. Anything else (an empty
    // body, an HTML page from a proxy, a 200 with just a message) is a failed attempt.
    const token = typeof result?.token === "string" ? result.token.trim() : "";
    if (!token) {
      setAuthToken(null);
      setMe(null);
      throw invalidSessionError();
    }

    setAuthToken(token);
    const next = normalizeMe(await apiRequest<unknown>("/auth/me"));
    if (!next) {
      setAuthToken(null);
      setMe(null);
      throw invalidSessionError();
    }
    setMe(next);
    return next;
  }, []);

  /**
   * Replaces the current session with another token. Every cached query belongs
   * to the previous identity, so it is all dropped before the swap.
   */
  const adoptSession = useCallback(
    async (token: string) => {
      await queryClient.cancelQueries();
      queryClient.clear();

      const previous = getAuthToken();
      setAuthToken(token);

      const next = normalizeMe(await apiRequest<unknown>("/auth/me").catch(() => null));
      if (!next) {
        // Put the caller back where they were rather than stranding them signed out.
        setAuthToken(previous);
        throw invalidSessionError();
      }

      setMe(next);
      return next;
    },
    [queryClient],
  );

  const stopImpersonating = useCallback(async () => {
    const result = await apiRequest<{ token?: unknown }>("/auth/stop-impersonating", {
      method: "POST",
    });
    const token = typeof result?.token === "string" ? result.token.trim() : "";
    if (!token) throw invalidSessionError();

    return adoptSession(token);
  }, [adoptSession]);

  const logout = useCallback(async () => {
    await queryClient.cancelQueries();
    try {
      await apiRequest("/auth/logout", { method: "POST" });
    } catch {
      /* clear locally regardless */
    }
    setAuthToken(null);
    setMe(null);
    queryClient.clear();
    if (typeof window !== "undefined") window.dispatchEvent(new Event("talimi:logout"));
  }, [queryClient]);

  const value = useMemo<AuthContextValue>(
    () => ({
      me,
      user: me?.user ?? null,
      loading,
      isAuthenticated: Boolean(me),
      impersonation: me?.impersonation ?? null,
      login,
      logout,
      refresh,
      adoptSession,
      stopImpersonating,
    }),
    [me, loading, login, logout, refresh, adoptSession, stopImpersonating],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth() {
  const value = useContext(AuthContext);
  if (!value) throw new Error("useAuth must be used inside AuthProvider");
  return value;
}

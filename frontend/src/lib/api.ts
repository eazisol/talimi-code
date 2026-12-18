export type ApiValidationErrors = Record<string, string[]>;

export class ApiError extends Error {
  status: number;
  code?: string;
  errors?: ApiValidationErrors;
  retryAfter?: number;

  constructor(
    message: string,
    status: number,
    code?: string,
    errors?: ApiValidationErrors,
    retryAfter?: number,
  ) {
    super(message);
    this.name = "ApiError";
    this.status = status;
    this.code = code;
    this.errors = errors;
    this.retryAfter = retryAfter;
  }
}

/**
 * Resolve the Laravel API base URL from the environment.
 * Never fall back to a hard-coded production host — that caused local UI
 * traffic to hit api.talimi.co when VITE_API_BASE_URL was unset.
 *
 * Local default (dev only): http://127.0.0.1:8000/api/v1
 * Production: set VITE_API_BASE_URL at build time, or same-origin /api/v1.
 */
function resolveApiBaseUrl(): string {
  const configured = (import.meta.env.VITE_API_BASE_URL as string | undefined)?.trim();
  if (configured) return configured.replace(/\/$/, "");

  if (import.meta.env.DEV) {
    return "http://127.0.0.1:8000/api/v1";
  }

  if (typeof console !== "undefined") {
    console.warn(
      "[Talimi] VITE_API_BASE_URL is not set; using same-origin /api/v1. Set the variable for production builds.",
    );
  }
  return "/api/v1";
}

export const API_BASE_URL = resolveApiBaseUrl();
const TOKEN_KEY = "talimi.auth.token";

export function getAuthToken() {
  if (typeof window === "undefined") return null;
  return window.localStorage.getItem(TOKEN_KEY);
}

export function setAuthToken(token: string | null) {
  if (typeof window === "undefined") return;
  if (token) window.localStorage.setItem(TOKEN_KEY, token);
  else window.localStorage.removeItem(TOKEN_KEY);
}

type ApiOptions = Omit<RequestInit, "body"> & {
  body?: unknown;
  auth?: boolean;
};

function extractData<T>(payload: unknown): T {
  if (payload && typeof payload === "object" && "data" in payload) {
    return (payload as { data: T }).data;
  }
  return payload as T;
}

export async function apiRequest<T>(path: string, options: ApiOptions = {}): Promise<T> {
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");

  const token = getAuthToken();
  if (options.auth !== false && token) headers.set("Authorization", `Bearer ${token}`);

  let body: BodyInit | undefined;
  if (options.body instanceof FormData) {
    body = options.body;
  } else if (options.body !== undefined) {
    headers.set("Content-Type", "application/json");
    body = JSON.stringify(options.body);
  }

  let response: Response;
  try {
    response = await fetch(`${API_BASE_URL}${path.startsWith("/") ? path : `/${path}`}`, {
      ...options,
      headers,
      body,
    });
  } catch {
    throw new ApiError(
      "Unable to reach Talimi. Check your connection and try again.",
      0,
      "network_error",
    );
  }

  const contentType = response.headers.get("content-type") ?? "";
  const isJson = contentType.includes("json");
  const payload = isJson ? await response.json().catch(() => null) : await response.text();

  if (!response.ok) {
    const detail =
      payload && typeof payload === "object"
        ? (payload as { message?: string; code?: string; errors?: ApiValidationErrors })
        : null;
    if (response.status === 401) setAuthToken(null);
    const retryAfter = Number(response.headers.get("retry-after")) || undefined;
    let message = detail?.message || response.statusText || "Request failed";
    if (response.status === 429 && detail?.code === "AI_QUOTA_EXHAUSTED") {
      // Daily quota: a wait-N-seconds hint would be wrong, keep the API's safe message.
      message = detail.message || "AI daily quota reached. Please try again later.";
    } else if (response.status === 429 && detail?.code === "MESSAGE_RATE_LIMITED") {
      // Chat send throttle: callers map the stable code to their own translated text.
      message = detail.message || message;
    } else if (response.status === 429) {
      message = `The question generator is cooling down. Try again in ${retryAfter ?? 30} seconds.`;
    } else if (response.status === 403 && !detail?.message) {
      message = "You do not have permission to perform this action.";
    } else if (response.status >= 500 && !detail?.message) {
      message = "Something went wrong on the server. Please try again.";
    }
    throw new ApiError(message, response.status, detail?.code, detail?.errors, retryAfter);
  }

  // A 2xx that isn't JSON means the request never reached the API — an SPA fallback,
  // a proxy/captive-portal page, or a misconfigured base URL. Never let that body
  // through as a successful result: callers would read garbage as a valid session.
  if (!isJson && typeof payload === "string" && payload.trim() !== "") {
    throw new ApiError(
      "Talimi's API returned an unexpected response. Please try again.",
      response.status,
      "invalid_response",
    );
  }

  return extractData<T>(payload);
}

export async function apiDownload(
  path: string,
  filename: string,
  accept: string = "application/pdf",
) {
  const token = getAuthToken();
  const response = await fetch(`${API_BASE_URL}${path.startsWith("/") ? path : `/${path}`}`, {
    headers: {
      Accept: accept,
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
  });
  if (!response.ok) {
    const retryAfter = Number(response.headers.get("retry-after")) || undefined;
    let message = "Download failed";
    if (response.status === 429) {
      message = `Too many requests. Try again in ${retryAfter ?? 60} seconds.`;
    }
    throw new ApiError(message, response.status, undefined, undefined, retryAfter);
  }
  const url = URL.createObjectURL(await response.blob());
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = filename;
  anchor.click();
  URL.revokeObjectURL(url);
}

export type Paginated<T> = {
  data: T[];
  current_page?: number;
  last_page?: number;
  total?: number;
};

export function toList<T>(
  payload: T[] | Paginated<T> | { data: T[] } | Record<string, unknown>,
): T[] {
  if (Array.isArray(payload)) return payload;
  if (Array.isArray(payload.data)) return payload.data;
  const namedList = Object.values(payload).find(Array.isArray);
  return (namedList as T[] | undefined) ?? [];
}

/** Unwrap a single resource that the API may return under a named key, e.g. { course: {...} }. */
export function toItem<T>(payload: unknown, ...keys: string[]): T {
  if (!payload || typeof payload !== "object" || Array.isArray(payload)) return payload as T;
  const record = payload as Record<string, unknown>;
  for (const key of [...keys, "data"]) {
    const value = record[key];
    if (value && typeof value === "object") return value as T;
  }
  return payload as T;
}

/** Human-readable message for a failed request. */
export function errorMessage(cause: unknown, fallback: string) {
  return cause instanceof ApiError && cause.message ? cause.message : fallback;
}

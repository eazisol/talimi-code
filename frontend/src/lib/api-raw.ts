import { currentLang } from "@/lib/i18n-lang";
import { API_BASE_URL, ApiError, getAuthToken, setAuthToken } from "@/lib/api";

/**
 * Same transport rules as apiRequest (bearer token, JSON, ApiError with status/code/errors), but the body
 * is returned whole: the shared helper unwraps a top-level "data" key, and these responses carry siblings
 * (permissions, health, required_actions) next to it.
 */
export async function rawApi<T>(
  path: string,
  options: { method?: string; body?: unknown } = {},
): Promise<T> {
  const headers = new Headers({ Accept: "application/json" });
  // The integration configuration center is translated server-side (setup guides, test messages, status text).
  if (path.startsWith("/admin/integrations")) headers.set("X-Talimi-Lang", currentLang());
  const token = getAuthToken();
  if (token) headers.set("Authorization", `Bearer ${token}`);
  if (options.body !== undefined) headers.set("Content-Type", "application/json");

  let response: Response;
  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method: options.method ?? "GET",
      headers,
      body: options.body === undefined ? undefined : JSON.stringify(options.body),
      cache: "no-store",
    });
  } catch {
    throw new ApiError(
      "Unable to reach Talimi. Check your connection and try again.",
      0,
      "network_error",
    );
  }
  const payload = (await response.json().catch(() => null)) as
    | (Record<string, unknown> & {
        message?: string;
        code?: string;
        errors?: Record<string, string[]>;
      })
    | null;
  if (!response.ok) {
    if (response.status === 401) setAuthToken(null);
    const retryAfter = Number(response.headers.get("retry-after")) || undefined;
    throw new ApiError(
      payload?.message || response.statusText || "Request failed",
      response.status,
      payload?.code,
      payload?.errors,
      retryAfter,
    );
  }
  return payload as T;
}

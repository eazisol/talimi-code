import { API_BASE_URL, ApiError, getAuthToken } from "@/lib/api";

/**
 * `apiRequest` unwraps a top-level `data` key, which drops the sibling `stats` /
 * `current_page` / `last_page` / `total` of list envelopes. Use this when those siblings
 * are needed: it returns the whole parsed JSON body.
 */
export async function fetchEnvelope<T>(path: string): Promise<T> {
  const token = getAuthToken();
  const response = await fetch(`${API_BASE_URL}${path}`, {
    headers: { Accept: "application/json", ...(token ? { Authorization: `Bearer ${token}` } : {}) },
  });
  if (!response.ok) {
    const detail = (await response.json().catch(() => null)) as { message?: string } | null;
    throw new ApiError(detail?.message ?? "Request failed", response.status);
  }
  return (await response.json()) as T;
}

import type { APIRequestContext, APIResponse } from "@playwright/test";
import { API_URL } from "./env";

/**
 * POST /auth/register, honouring the real production throttle (30/min per IP): on HTTP 429 wait for
 * Retry-After and try again. A long parallel run registers far more accounts than one minute allows;
 * the limit itself is never relaxed or bypassed.
 */
export async function postRegister(
  request: APIRequestContext,
  options: { headers?: Record<string, string>; data: unknown },
): Promise<APIResponse> {
  let response = await request.post(`${API_URL}/auth/register`, options);
  for (let attempt = 0; attempt < 6 && response.status() === 429; attempt++) {
    const wait = Number(response.headers()["retry-after"]);
    await new Promise((r) => setTimeout(r, (Number.isFinite(wait) && wait > 0 ? Math.min(wait, 65) : 10) * 1000 + 250));
    response = await request.post(`${API_URL}/auth/register`, options);
  }
  return response;
}

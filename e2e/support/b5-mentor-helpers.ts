import type { APIRequestContext, Browser, Page, BrowserContext } from "@playwright/test";
import { API_URL, BASE_URL } from "./env";
import { authHeaders, expect, signInWithToken, type TestUser } from "./fixtures";
import { setAccountLocale, setGuestLang, type LangCode } from "./lang";

export const PHONE = { width: 390, height: 844 };
export const DESKTOP = { width: 1280, height: 800 };

// Every context made by openAs. A leftover context keeps its pages polling the API (messages poll
// every second), which starves the single-threaded dev server for later tests, so specs close them
// after each test with closeOpenedContexts().
const openedContexts: BrowserContext[] = [];

export async function closeOpenedContexts() {
  const contexts = openedContexts.splice(0);
  await Promise.all(contexts.map((context) => context.close().catch(() => undefined)));
}

/** A signed-in browser context of its own (localStorage is shared inside one context). */
export async function openAs(
  browser: Browser,
  user: TestUser,
  options: {
    lang?: LangCode;
    viewport?: { width: number; height: number };
    request?: APIRequestContext;
  } = {},
): Promise<Page> {
  const context = await browser.newContext({
    baseURL: BASE_URL,
    viewport: options.viewport ?? DESKTOP,
  });
  openedContexts.push(context);
  const page = await context.newPage();
  await signInWithToken(page, user.token);
  if (options.lang && options.lang !== "en") {
    await setGuestLang(page, options.lang);
    if (options.request) await setAccountLocale(options.request, user.token, options.lang);
  }
  return page;
}

export type Rule = { weekday: number; start_time: string; end_time: string; slot_minutes?: number };

/** Replaces the mentor's weekly schedule through the real API. */
export async function putAvailability(request: APIRequestContext, token: string, rules: Rule[]) {
  const res = await request.put(`${API_URL}/mentor/availability`, {
    headers: authHeaders(token),
    data: { rules },
  });
  expect(res.status(), await res.text()).toBe(200);
}

export type SlotDay = { date: string; weekday: number; slots: string[] };

export async function slotDays(request: APIRequestContext, slug: string, days = 14) {
  const res = await request.get(`${API_URL}/mentors/${slug}/slots?days=${days}`);
  expect(res.status(), await res.text()).toBe(200);
  return (await res.json()).data as SlotDay[];
}

export async function bookViaApi(
  request: APIRequestContext,
  token: string,
  slug: string,
  date: string,
  time: string,
  extra: Record<string, unknown> = {},
) {
  return request.post(`${API_URL}/sessions`, {
    headers: authHeaders(token),
    data: { mentor: slug, date, time, type: "zoom", ...extra },
  });
}

export async function sessionAction(
  request: APIRequestContext,
  token: string,
  id: number,
  action: string,
) {
  return request.post(`${API_URL}/sessions/${id}`, {
    headers: authHeaders(token),
    data: { action },
  });
}

/** Weekday (0=Sunday) of a YYYY-MM-DD date. */
export const weekdayOf = (date: string) => new Date(`${date}T12:00:00Z`).getUTCDay();

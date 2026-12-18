import { postRegister } from "./register-retry";
import { randomBytes } from "node:crypto";
import { mkdirSync } from "node:fs";
import path from "node:path";
import { test, expect, type APIRequestContext, type Page } from "@playwright/test";
import { API_URL, ARTIFACTS_DIR, DEFAULT_PASSWORD } from "./env";

export { test, expect };

const TOKEN_KEY = "talimi.auth.token";

export type TestUser = {
  id: number;
  name: string;
  email: string;
  password: string;
  token: string;
};

export function uniqueSuffix() {
  return `${Date.now().toString(36)}${randomBytes(3).toString("hex")}`;
}

/** Registers a fresh student through the public API (example.test addresses only). */
export async function registerUser(request: APIRequestContext, label: string): Promise<TestUser> {
  const suffix = uniqueSuffix();
  const email = `e2e-${label.toLowerCase().replace(/[^a-z0-9]+/g, "-")}-${suffix}@example.test`;
  const name = `E2E ${label} ${suffix}`;
  const response = await postRegister(request, {
    headers: { Accept: "application/json" },
    data: {
      name,
      email,
      password: DEFAULT_PASSWORD,
      password_confirmation: DEFAULT_PASSWORD,
      age_confirmed: true,
      role: "student",
      locale: "en",
    },
  });
  expect(response.status(), await response.text()).toBe(201);
  const body = await response.json();
  return { id: body.user.id, name, email, password: DEFAULT_PASSWORD, token: body.token };
}

export function authHeaders(token: string) {
  return { Accept: "application/json", Authorization: `Bearer ${token}` };
}

export async function createCourseViaApi(
  request: APIRequestContext,
  token: string,
  name: string,
): Promise<{ id: number; name: string }> {
  const response = await request.post(`${API_URL}/courses`, {
    headers: authHeaders(token),
    data: { name },
  });
  expect(response.status(), await response.text()).toBe(201);
  const body = await response.json();
  return body.course ?? body.data ?? body;
}

/**
 * Seeds the API token into localStorage once per tab (before the app boots), so a test can
 * start signed in without going through the login form. A later logout is not undone.
 */
export async function signInWithToken(page: Page, token: string) {
  await page.addInitScript(
    ([key, value]) => {
      if (window.sessionStorage.getItem("e2e.token-seeded")) return;
      window.sessionStorage.setItem("e2e.token-seeded", "1");
      window.localStorage.setItem(key, value);
    },
    [TOKEN_KEY, token] as const,
  );
}

export async function readToken(page: Page) {
  return page.evaluate((key) => window.localStorage.getItem(key), TOKEN_KEY);
}

/**
 * Pages are server-rendered; interacting before React hydrates submits forms natively
 * (e.g. GET /login?). I18nProvider sets <html dir> in an effect, which marks hydration.
 */
export async function waitForHydration(page: Page) {
  await page.waitForFunction(() => document.documentElement.hasAttribute("dir"));
}

/**
 * Navigates and waits until the app has hydrated and its first API calls finished.
 * Waiting for network idle matters: leaving a page while GET /auth/me is still in flight
 * currently signs the user out (see "session survives ..." in error-states.spec.ts).
 */
export async function gotoApp(page: Page, url: string) {
  const response = await page.goto(url);
  await waitForHydration(page);
  await page.waitForLoadState("networkidle");
  return response;
}

export async function loginViaUi(page: Page, email: string, password: string) {
  await gotoApp(page, "/login");
  await page.locator("#email").fill(email);
  await page.locator("#password").fill(password);
  // The login form has exactly one button (submit); the Google button sits outside the form.
  await page.locator("form").getByRole("button").click();
}

/** Full-page screenshot into e2e/artifacts/<name>.png; returns the path for the report. */
export async function shot(page: Page, name: string) {
  mkdirSync(ARTIFACTS_DIR, { recursive: true });
  const file = path.join(ARTIFACTS_DIR, `${name}.png`);
  await page.screenshot({ path: file, fullPage: true });
  test.info().annotations.push({ type: "screenshot", description: file });
  return file;
}

/** Records an observation in the test report without failing the test. */
export function note(type: string, description: string) {
  test.info().annotations.push({ type, description });
  console.log(`[${type}] ${description}`);
}

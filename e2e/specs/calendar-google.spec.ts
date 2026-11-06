import type { Page } from "@playwright/test";
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
  uniqueSuffix,
} from "../support/fixtures";
import { LANGS, probeErrors, setAccountLocale, type LangCode } from "../support/lang";

/**
 * Google connection UI against the LOCAL stub (e2e/support/stubs/google-stub-f.mjs).
 * This proves Talimi's behaviour against a mocked provider, not against real Google.
 * The API under test must be started with the GOOGLE_* endpoint variables pointing at the stub.
 */

const STUB = process.env.GOOGLE_STUB_URL ?? "http://127.0.0.1:8496";
const STUB_EMAIL = "stub.user@gmail.example";

async function stub(page: Page, query: string) {
  const res = await page.request.get(`${STUB}/__mode?${query}`);
  expect(res.ok()).toBeTruthy();
}

async function stubState(page: Page) {
  return (await (await page.request.get(`${STUB}/__state`)).json()) as {
    events: Array<Record<string, unknown>>;
    revoked: string[];
    tokenCalls: number;
  };
}

async function status(page: Page, token: string) {
  const res = await page.request.get(`${API_URL}/calendar/status`, { headers: authHeaders(token) });
  return res.json();
}

async function open(page: Page, token: string, url: string) {
  await signInWithToken(page, token);
  await gotoApp(page, url);
}

test.beforeEach(async ({ page }) => {
  // Skip cleanly when the stub is not running instead of failing every test.
  const alive = await page.request.get(`${STUB}/__state`).then(
    (r) => r.ok(),
    () => false,
  );
  test.skip(!alive, "google stub is not running on " + STUB);
  await stub(page, "reset=1");
});

test.describe("Google Calendar connection (local stub)", () => {
  test("connect shows the Google account email, sync pushes and pulls, disconnect revokes", async ({
    page,
  }) => {
    const errors = probeErrors(page);
    const user = await registerUser(page.request, "GcalFlow");
    await open(page, user.token, "/calendar");

    await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "false");
    await expect(page.getByTestId("google-account-email")).toHaveCount(0);

    // A local event created BEFORE connecting is pushed by the first sync.
    const title = `Local ${uniqueSuffix()}`;
    const day = new Date(Date.now() + 86_400_000).toISOString().slice(0, 10);
    const created = await page.request.post(`${API_URL}/calendar/events`, {
      headers: authHeaders(user.token),
      data: { title, starts_at: `${day}T09:00:00Z`, ends_at: `${day}T10:00:00Z` },
    });
    expect(created.status()).toBe(201);

    // Connect through the popup: consent (stub) -> API callback -> /auth/callback -> postMessage.
    await page.getByTestId("gcal-connect").click();
    await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "true", {
      timeout: 30_000,
    });

    // The status shows the GOOGLE account, never the Talimi login address.
    const email = page.getByTestId("google-account-email");
    await expect(email).toContainText(STUB_EMAIL);
    await expect(email).not.toContainText(user.email);
    expect((await status(page, user.token)).email).toBe(STUB_EMAIL);

    // Sync: the local event lands on "Google" exactly once, even if sync runs twice.
    await page.getByTestId("gcal-sync").click();
    await expect
      .poll(async () => (await stubState(page)).events.length, { timeout: 20_000 })
      .toBe(1);
    await page.getByTestId("gcal-sync").click();
    await page.waitForTimeout(1500);
    const pushed = (await stubState(page)).events;
    expect(pushed).toHaveLength(1);
    expect(pushed[0].summary).toBe(title);
    expect(pushed[0].start.timeZone).toBe("Asia/Jerusalem");

    // A Google-side event is pulled back as busy time.
    const gTitle = `FromGoogle ${uniqueSuffix()}`;
    await page.request.post(`${STUB}/__event`, {
      data: {
        summary: gTitle,
        start: { dateTime: `${day}T13:00:00Z` },
        end: { dateTime: `${day}T14:00:00Z` },
      },
    });
    await page.getByTestId("gcal-sync").click();
    await expect
      .poll(
        async () => {
          const items = await (
            await page.request.get(`${API_URL}/calendar/items?start=${day}&end=${day}`, {
              headers: authHeaders(user.token),
            })
          ).json();
          return items.data.filter((i: { title: string }) => i.title === gTitle).length;
        },
        { timeout: 20_000 },
      )
      .toBe(1);

    await shot(page, "calendar-google-connected");

    // Disconnect from profile settings.
    await gotoApp(page, "/profile/settings");
    await expect(page.getByTestId("google-account-email")).toContainText(STUB_EMAIL);
    await page.getByTestId("gcal-disconnect").click();
    await expect(page.getByTestId("gcal-connect-settings")).toBeVisible();
    expect((await stubState(page)).revoked).toEqual(["stub-refresh-token"]);
    const after = await status(page, user.token);
    expect(after.connected).toBe(false);
    expect(after.email).toBeNull();
    expect(
      errors.errors.filter((e) => !/409|403|404/.test(e)),
      errors.errors.join("\n"),
    ).toEqual([]);
  });

  test("denied consent leaves the account disconnected and says so", async ({ page }) => {
    const user = await registerUser(page.request, "GcalDeny");
    await open(page, user.token, "/calendar");
    await stub(page, "deny=1");

    await page.getByTestId("gcal-connect").click();
    await expect(page.locator("[data-sonner-toast]").first()).toBeVisible({ timeout: 30_000 });
    await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "false");
    expect((await status(page, user.token)).connected).toBe(false);
  });

  test("a withheld calendar permission is not shown as connected", async ({ page }) => {
    const user = await registerUser(page.request, "GcalWithhold");
    await open(page, user.token, "/calendar");
    await stub(page, "withhold=1");

    await page.getByTestId("gcal-connect").click();
    await expect(page.locator("[data-sonner-toast]").first()).toBeVisible({ timeout: 30_000 });
    await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "false");
    expect((await status(page, user.token)).connected).toBe(false);
  });

  test("a revoked grant flips the card back to Not connected and notifies once", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "GcalRevoked");
    await open(page, user.token, "/calendar");
    await page.getByTestId("gcal-connect").click();
    await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "true", {
      timeout: 30_000,
    });

    // Force a refresh by expiring the cached access token, and make Google reject the grant.
    await stub(page, "invalid_grant=1");
    const expire = await page.request.get(`${API_URL}/calendar/status`, {
      headers: authHeaders(user.token),
    });
    expect(expire.ok()).toBeTruthy();
    // Expire the stored token in the disposable DB through the artisan helper-free route: sync
    // twice is not enough, so use the provided test hook instead of waiting an hour.
    const { execFileSync } = await import("node:child_process");
    const path = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const backend = path.resolve(
      path.dirname(fileURLToPath(import.meta.url)),
      "..",
      "..",
      "backend",
    );
    execFileSync(
      "php",
      [
        "artisan",
        "tinker",
        `--execute=App\\Models\\User::whereKey(${user.id})->update(['google_token_expires_at'=>now()->subMinute()]); echo 'ok';`,
      ],
      { cwd: backend, stdio: "pipe" },
    );

    await page.getByTestId("gcal-sync").click();
    await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "false", {
      timeout: 20_000,
    });

    const notes = await (
      await page.request.get(`${API_URL}/notifications`, { headers: authHeaders(user.token) })
    ).json();
    const list = (notes.data ?? notes.notifications ?? notes) as Array<{ type: string }>;
    expect(list.filter((n) => n.type === "google_disconnected")).toHaveLength(1);
  });

  test("Google rate limiting is reported and the connection is kept", async ({ page }) => {
    const user = await registerUser(page.request, "GcalRate");
    await open(page, user.token, "/calendar");
    await page.getByTestId("gcal-connect").click();
    await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "true", {
      timeout: 30_000,
    });

    await stub(page, "rate=1");
    await page.getByTestId("gcal-sync").click();
    await expect(page.locator("[data-sonner-toast]").first()).toBeVisible({ timeout: 20_000 });
    expect((await status(page, user.token)).connected).toBe(true);
  });

  for (const lang of LANGS) {
    test(`connected state renders in ${lang.code} (${lang.dir})`, async ({ page }) => {
      const user = await registerUser(page.request, `GcalLang-${lang.code}`);
      await setAccountLocale(page.request, user.token, lang.code as LangCode);
      await open(page, user.token, "/calendar");
      await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);

      await page.getByTestId("gcal-connect").click();
      await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "true", {
        timeout: 30_000,
      });
      await expect(page.getByTestId("google-account-email")).toContainText(STUB_EMAIL);
      await shot(page, `calendar-google-${lang.code}`);
    });
  }
});

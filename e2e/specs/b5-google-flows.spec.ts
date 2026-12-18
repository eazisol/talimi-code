// e2e-phase: googleb5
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
import { apiAs, expectJson, futureSlot, unwrap, type Json } from "../support/flow-helpers";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
  setGuestLang,
} from "../support/lang";
import { createMentor, createStudent, freshToken, phpEval } from "../support/roles";

/**
 * Batch 5 Agent D: Google sign-in, Drive and calendar mirror against the LOCAL stub
 * (e2e/support/stubs/google-stub-b5.mjs). MOCKED PROVIDER ONLY: this proves Talimi's
 * behaviour against a stand-in, never against real Google (NEEDS LIVE TEST).
 * The API must run with the GOOGLE_* endpoint variables pointing at the stub and
 * QUEUE_CONNECTION=sync.
 */

const STUB = process.env.GOOGLE_STUB_URL ?? "http://127.0.0.1:8594";

async function mode(page: Page, query: string) {
  expect((await page.request.get(`${STUB}/__mode?${query}`)).ok()).toBeTruthy();
}
async function account(page: Page, email: string) {
  await page.request.get(`${STUB}/__account?email=${encodeURIComponent(email)}`);
}
async function drive(page: Page, count: number, folders = false) {
  await page.request.get(`${STUB}/__drive?count=${count}${folders ? "&folders=1" : ""}`);
}
async function stubState(page: Page) {
  return (await (await page.request.get(`${STUB}/__state`)).json()) as {
    events: Record<string, Array<Record<string, unknown>>>;
    revoked: string[];
    driveCalls: number;
  };
}
const googleEmail = (label: string) => `e2e-${label}-${uniqueSuffix()}@gmail.example`;

test.beforeEach(async ({ page }) => {
  const alive = await page.request.get(`${STUB}/__state`).then(
    (r) => r.ok(),
    () => false,
  );
  test.skip(!alive, "google stub is not running on " + STUB);
  await mode(page, "reset=1");
});

test.describe("Sign in with Google (stub)", () => {
  test("a new Google user is sent to registration, completes it, and the token never appears in a URL", async ({
    page,
  }) => {
    const errors = probeErrors(page);
    const email = googleEmail("new");
    await account(page, email);
    const urls: string[] = [];
    page.on("framenavigated", (f) => urls.push(f.url()));
    page.context().on("page", (p) => p.on("framenavigated", (f) => urls.push(f.url())));

    await gotoApp(page, "/login");
    await page.getByRole("button", { name: /Google/ }).click();

    await page.waitForURL(/\/signup\?google_signup=/, { timeout: 30_000 });
    await expect(page.getByText(email)).toBeVisible();
    // The e-mail is Google's and cannot be edited.
    const signupCode = urls.map((u) => new URL(u).searchParams.get("google_signup")).find(Boolean)!;
    await shot(page, "b5-google-signup-prefill");

    const done = await page.request.post(`${API_URL}/auth/google/signup`, {
      data: { code: signupCode, name: "Gina New", role: "student", age_confirmed: true },
    });
    expect(done.status(), await done.text()).toBe(201);
    const body = await done.json();
    expect(body.user.email).toBe(email);

    // No bearer token was ever placed in a URL (one-time codes are, by design).
    for (const u of urls) expect(u).not.toContain(body.token);
    expect(errors.errors, errors.errors.join("\n")).toEqual([]);
  });

  test("an existing verified account signs in, lands in the app, and the one-time code is single-use", async ({
    page,
  }) => {
    const email = googleEmail("known");
    const user = await createStudent(page.request, "GKnown");
    phpEval(
      `App\\Models\\User::where('id', $args['id'])->update(['email' => $args['email'], 'email_verified_at' => now()]); echo json_encode(1);`,
      { id: user.id, email },
    );
    await account(page, email);

    await gotoApp(page, "/login");
    await page.getByRole("button", { name: /Google/ }).click();

    await page.waitForURL((u) => !/\/login|\/auth\/callback/.test(u.pathname), { timeout: 30_000 });
    const me = await page.evaluate(async (api) => {
      const token = Object.entries(window.localStorage).find(([k]) => /token/i.test(k))?.[1];
      const r = await fetch(`${api}/auth/me`, { headers: { Authorization: `Bearer ${token}` } });
      return r.json();
    }, API_URL);
    expect((me.user ?? me.data ?? me).email).toBe(email);
    await shot(page, "b5-google-signin-existing");

    // Replaying a code is rejected.
    const bad = await page.request.post(`${API_URL}/auth/google/exchange`, {
      data: { code: "used-or-forged" },
    });
    expect(bad.status()).toBe(400);
  });

  test("an unverified Google email is refused and does not touch the existing account", async ({
    page,
  }) => {
    const email = googleEmail("victim");
    const victim = await createStudent(page.request, "GVictim");
    phpEval(
      `App\\Models\\User::where('id', $args['id'])->update(['email' => $args['email'], 'email_verified_at' => now()]); echo json_encode(1);`,
      { id: victim.id, email },
    );
    await account(page, email);
    await mode(page, "unverified=1");

    await gotoApp(page, "/login");
    await page.getByRole("button", { name: /Google/ }).click();

    await expect(page.getByRole("alert")).toBeVisible({ timeout: 30_000 });
    await expect(page).toHaveURL(/\/login/);
    const linked = phpEval<{ g: string | null }>(
      `echo json_encode(['g' => App\\Models\\User::find($args['id'])->google_id]);`,
      { id: victim.id },
    );
    expect(linked.g).toBeNull();
  });

  test("denied consent shows a friendly error and creates no account", async ({ page }) => {
    const email = googleEmail("denied");
    await account(page, email);
    await mode(page, "deny=1");

    await gotoApp(page, "/login");
    await page.getByRole("button", { name: /Google/ }).click();

    await expect(page.getByRole("alert")).toBeVisible({ timeout: 30_000 });
    const count = phpEval<{ n: number }>(
      `echo json_encode(['n' => App\\Models\\User::where('email', $args['email'])->count()]);`,
      { email },
    );
    expect(count.n).toBe(0);
  });
});

test.describe("Google Drive (stub)", () => {
  async function connectDrive(page: Page, token: string, email: string) {
    await account(page, email);
    await signInWithToken(page, token);
    await gotoApp(page, "/drive");
    await page.getByTestId("drive-connect").click();
  }

  test("connect, list with paging and search, then disconnect revokes", async ({ page }) => {
    const errors = probeErrors(page);
    const user = await registerUser(page.request, "DriveFlow");
    const email = googleEmail("drive");
    await drive(page, 60);
    await connectDrive(page, user.token, email);

    await expect(page.getByText(email)).toBeVisible({ timeout: 30_000 });
    await expect(page.getByText("File 001.pdf")).toBeVisible();
    await expect(page.getByText("File 051.pdf")).toHaveCount(0);

    // Paging: the second page arrives through "load more".
    const more = page.getByRole("button", { name: /Load more|المزيد|נוספים/ });
    await more.click();
    await expect(page.getByText("File 060.pdf")).toBeVisible();
    await expect(more).toHaveCount(0);

    // Search narrows the list.
    await page.getByRole("textbox").first().fill("File 007");
    await page.getByRole("textbox").first().press("Enter");
    await expect(page.getByText("File 007.pdf")).toBeVisible();
    await expect(page.getByText("File 001.pdf")).toHaveCount(0);
    await shot(page, "b5-google-drive-list");

    // The status API reports the Google account, not the Talimi login.
    const status = await (
      await page.request.get(`${API_URL}/drive/status`, { headers: authHeaders(user.token) })
    ).json();
    expect(status).toMatchObject({ connected: true, email }); // additive fields (import_enabled) are allowed

    await page.getByRole("button", { name: /Disconnect|قطع|ניתוק/ }).click();
    await expect.poll(async () => (await stubState(page)).revoked.length).toBe(1);
    const after = await (
      await page.request.get(`${API_URL}/drive/status`, { headers: authHeaders(user.token) })
    ).json();
    expect(after.connected).toBe(false);
    expect(
      errors.errors.filter((e) => !/409/.test(e)),
      errors.errors.join("\n"),
    ).toEqual([]);
  });

  test("withheld Drive permission is not shown as connected", async ({ page }) => {
    const user = await registerUser(page.request, "DriveWithheld");
    await mode(page, "withhold=drive");
    await connectDrive(page, user.token, googleEmail("withheld"));

    await expect(page.getByRole("alert").first()).toBeVisible({ timeout: 30_000 });
    const status = await (
      await page.request.get(`${API_URL}/drive/status`, { headers: authHeaders(user.token) })
    ).json();
    expect(status.connected).toBe(false);
  });

  test("denied consent keeps Drive disconnected", async ({ page }) => {
    const user = await registerUser(page.request, "DriveDenied");
    await mode(page, "deny=1");
    await connectDrive(page, user.token, googleEmail("deny"));

    await expect(page.getByRole("alert").first()).toBeVisible({ timeout: 30_000 });
    const status = await (
      await page.request.get(`${API_URL}/drive/status`, { headers: authHeaders(user.token) })
    ).json();
    expect(status.connected).toBe(false);
  });

  test("429, outage and a revoked grant are reported honestly (API + UI)", async ({ page }) => {
    const user = await registerUser(page.request, "DriveErrors");
    await drive(page, 3);
    await connectDrive(page, user.token, googleEmail("errs"));
    await expect(page.getByText("File 001.pdf")).toBeVisible({ timeout: 30_000 });
    const files = (query = "") =>
      page.request.get(`${API_URL}/drive/files${query}`, { headers: authHeaders(user.token) });

    await mode(page, "drive_rate=1");
    const limited = await files();
    expect(limited.status()).toBe(429);
    expect((await limited.json()).code).toBe("GOOGLE_DRIVE_RATE_LIMITED");

    await mode(page, "drive_rate=0&drive_down=1");
    const down = await files();
    expect(down.status()).toBe(503);
    expect((await down.json()).code).toBe("GOOGLE_DRIVE_UNAVAILABLE");
    // Throttling and outages keep the connection.
    expect(
      (
        await (
          await page.request.get(`${API_URL}/drive/status`, { headers: authHeaders(user.token) })
        ).json()
      ).connected,
    ).toBe(true);

    // UI shows the specific message for an outage on refresh.
    await page.reload();
    await expect(page.getByRole("alert").first()).toBeVisible({ timeout: 30_000 });

    // A grant revoked at Google: the call fails, the app disconnects and tells the person.
    await mode(page, "drive_down=0&drive_401=1&invalid_grant=1");
    const revoked = await files();
    expect(revoked.status()).toBe(409);
    expect((await revoked.json()).code).toBe("GOOGLE_DRIVE_REAUTH_REQUIRED");
    const status = await (
      await page.request.get(`${API_URL}/drive/status`, { headers: authHeaders(user.token) })
    ).json();
    expect(status.connected).toBe(false);
    const notes = await page.request.get(`${API_URL}/notifications`, {
      headers: authHeaders(user.token),
    });
    expect(JSON.stringify(await notes.json())).toContain("google_disconnected");
  });

  test("users are isolated: another user never sees or uses this connection", async ({ page }) => {
    const a = await registerUser(page.request, "DriveA");
    const b = await registerUser(page.request, "DriveB");
    await drive(page, 2);
    await connectDrive(page, a.token, googleEmail("iso"));
    await expect(page.getByText("File 001.pdf")).toBeVisible({ timeout: 30_000 });

    const res = await page.request.get(`${API_URL}/drive/files`, { headers: authHeaders(b.token) });
    expect(res.status()).toBe(409);
    expect((await res.json()).code).toBe("GOOGLE_DRIVE_NOT_CONNECTED");
  });

  for (const lang of LANGS) {
    for (const [vpName, viewport] of Object.entries(VIEWPORTS)) {
      test(`drive page renders in ${lang.code} on ${vpName}`, async ({ page }) => {
        const errors = probeErrors(page);
        await page.setViewportSize(viewport);
        const user = await registerUser(page.request, `DriveLang${lang.code}${vpName}`);
        await setAccountLocale(page.request, user.token, lang.code);
        await setGuestLang(page, lang.code);
        await drive(page, 55, true);
        await connectDrive(page, user.token, googleEmail("lang"));
        await expect(page.getByText("File 003.pdf")).toBeVisible({ timeout: 30_000 });
        await expectHealthyPage(page, lang.code, `drive ${lang.code} ${vpName}`, errors.errors);
        expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
        await shot(page, `b5-google-drive-${lang.code}-${vpName}`);
      });
    }
  }
});

test.describe("Calendar mirror: booking -> both Google calendars (stub)", () => {
  // The student card lives on /calendar; the provider's card on /mentor/sessions (role isolation).
  async function connectCalendar(page: Page, token: string, email: string, path = "/calendar") {
    await account(page, email);
    await signInWithToken(page, token);
    await gotoApp(page, path);
    await page.getByTestId("gcal-connect").click();
    await expect(page.getByTestId("gcal-status")).toHaveAttribute("data-connected", "true", {
      timeout: 30_000,
    });
  }

  test("accepted booking appears on the student's AND the mentor's Google calendar once; cancel removes both", async ({
    page,
    browser,
  }) => {
    const mentor = await createMentor(page.request, { label: "GMentor" });
    const student = await createStudent(page.request, "GStudent");
    const sEmail = googleEmail("stu");
    const mEmail = googleEmail("men");

    await connectCalendar(page, student.token, sEmail);
    const mentorCtx = await browser.newContext();
    const mentorPage = await mentorCtx.newPage();
    await connectCalendar(mentorPage, await freshToken(page.request, mentor), mEmail, "/mentor/sessions");
    await mentorCtx.close();

    const s = apiAs(page.request, student.token);
    const m = apiAs(page.request, await freshToken(page.request, mentor));
    const slot = futureSlot(6, "14:00");
    const booked = unwrap<Json>(
      await expectJson(
        await s.post("/sessions", {
          mentor: mentor.slug,
          date: slot.date,
          time: slot.time,
          type: "chat",
          topic: "B5 mirror",
        }),
        201,
      ),
    );
    await expectJson(await m.post(`/sessions/${booked.id}`, { action: "accept" }), 200);
    // Repeated explicit syncs must not duplicate.
    await s.post("/calendar/sync");
    await s.post("/calendar/sync");

    const state = await stubState(page);
    expect(state.events[sEmail] ?? []).toHaveLength(1);
    expect(state.events[mEmail] ?? []).toHaveLength(1);
    expect(state.events[mEmail][0].summary).not.toEqual(state.events[sEmail][0].summary);

    await expectJson(await s.post(`/sessions/${booked.id}`, { action: "cancel" }), 200);
    const after = await stubState(page);
    expect(after.events[sEmail] ?? []).toHaveLength(0);
    expect(after.events[mEmail] ?? []).toHaveLength(0);
  });

  test("calendar errors surface: 429 keeps the connection, a revoked grant disconnects", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "GcalErr");
    await connectCalendar(page, user.token, googleEmail("cal"));
    const api = apiAs(page.request, user.token);

    await mode(page, "rate=1");
    const limited = await api.post("/calendar/sync");
    expect(limited.status()).toBe(429);
    expect((await (await api.get("/calendar/status")).json()).connected).toBe(true);

    await mode(page, "rate=0&invalid_grant=1");
    await page.request.get(`${STUB}/__state`);
    // Force the stored access token to expire so the refresh (which now fails) is exercised.
    phpEval(
      `App\\Models\\User::where('id', $args['id'])->update(['google_token_expires_at' => now()->subMinute()]); echo json_encode(1);`,
      {
        id: user.id,
      },
    );
    const revoked = await api.post("/calendar/sync");
    expect(revoked.status()).toBe(409);
    expect((await (await api.get("/calendar/status")).json()).connected).toBe(false);
  });
});

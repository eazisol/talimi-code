import { readFileSync } from "node:fs";
import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import { test, expect } from "@playwright/test";

/**
 * Feature #69: browserless unit tests for frontend logic (no servers, no browser, no real API
 * or database). Same approach as i18n-parity.spec.ts: each module is bundled in memory with
 * esbuild (already in node_modules via Vite, honouring the `@/` alias from tsconfig) and loaded
 * as a CommonJS module. `fetch` and `window.localStorage` are replaced by in-memory fakes.
 *
 * Covered: API client + auth token handling + error mapping, response-envelope helper, role
 * based landing routes (permissions), Jerusalem time-zone maths (incl. DST), language/date
 * helpers, API-phrase translation, plan/month label helpers, notification mapping, class merging.
 */

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..");
const frontendDir = path.join(root, "frontend");
const require = createRequire(path.join(frontendDir, "package.json"));
const API = "https://api.test/api/v1";

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Mod = any;
const cache = new Map<string, Mod>();

async function load(file: string): Promise<Mod> {
  const hit = cache.get(file);
  if (hit) return hit;
  const { build } = require("esbuild") as typeof import("esbuild");
  const result = await build({
    entryPoints: [path.join(frontendDir, "src", file)],
    bundle: true,
    write: false,
    format: "cjs",
    platform: "node",
    logLevel: "silent",
    tsconfig: path.join(frontendDir, "tsconfig.json"),
    absWorkingDir: frontendDir,
    nodePaths: [path.join(frontendDir, "node_modules")],
    define: {
      "import.meta.env.VITE_API_BASE_URL": JSON.stringify(API),
      "import.meta.env.DEV": "false",
    },
  });
  const module = { exports: {} as Mod };
  new Function("module", "exports", "require", result.outputFiles[0].text)(
    module,
    module.exports,
    require,
  );
  cache.set(file, module.exports);
  return module.exports;
}

// ---- in-memory browser fakes -------------------------------------------------------------------
const store = new Map<string, string>();
const g = globalThis as Record<string, unknown>;
const realFetch = g.fetch;
let calls: { url: string; init: RequestInit & { headers: Headers } }[] = [];
type Reply = { status?: number; body?: unknown; type?: string; headers?: Record<string, string> };
let reply: Reply | Error = { body: {} };

test.beforeEach(() => {
  store.clear();
  calls = [];
  reply = { body: {} };
  g.window = {
    localStorage: {
      getItem: (k: string) => store.get(k) ?? null,
      setItem: (k: string, v: string) => void store.set(k, v),
      removeItem: (k: string) => void store.delete(k),
    },
  };
  g.fetch = async (url: string, init: RequestInit & { headers: Headers }) => {
    calls.push({ url, init });
    if (reply instanceof Error) throw reply;
    const type = reply.type ?? "application/json";
    const raw = type.includes("json") ? JSON.stringify(reply.body ?? {}) : String(reply.body ?? "");
    return new Response(raw, {
      status: reply.status ?? 200,
      headers: { "content-type": type, ...(reply.headers ?? {}) },
    });
  };
});
test.afterAll(() => {
  g.fetch = realFetch;
  delete g.window;
});

// ---- api.ts ------------------------------------------------------------------------------------
test.describe("api client (src/lib/api.ts)", () => {
  test("auth token is stored, read and cleared in localStorage", async () => {
    const api = await load("lib/api.ts");
    expect(api.getAuthToken()).toBeNull();
    api.setAuthToken("abc");
    expect(api.getAuthToken()).toBe("abc");
    api.setAuthToken(null);
    expect(api.getAuthToken()).toBeNull();
  });

  test("sends the bearer token, JSON body and unwraps the top-level data key", async () => {
    const api = await load("lib/api.ts");
    api.setAuthToken("tok-1");
    reply = { body: { data: { id: 7 }, meta: "dropped" } };
    const out = await api.apiRequest("courses", { method: "POST", body: { name: "Bio" } });
    expect(out).toEqual({ id: 7 });
    expect(calls[0].url).toBe(`${API}/courses`); // leading slash added
    expect(calls[0].init.headers.get("Authorization")).toBe("Bearer tok-1");
    expect(calls[0].init.headers.get("Content-Type")).toBe("application/json");
    expect(calls[0].init.headers.get("Accept")).toBe("application/json");
    expect(calls[0].init.body).toBe('{"name":"Bio"}');
  });

  test("auth:false omits the token; a payload without data is returned whole; FormData has no JSON header", async () => {
    const api = await load("lib/api.ts");
    api.setAuthToken("tok-2");
    reply = { body: { token: "t", user: { id: 1 } } };
    const out = await api.apiRequest("/auth/login", { method: "POST", body: {}, auth: false });
    expect(out).toEqual({ token: "t", user: { id: 1 } });
    expect(calls[0].init.headers.get("Authorization")).toBeNull();
    await api.apiRequest("/upload", { method: "POST", body: new FormData() });
    expect(calls[1].init.headers.get("Content-Type")).toBeNull();
  });

  test("422 keeps the server message, code and field errors", async () => {
    const api = await load("lib/api.ts");
    reply = {
      status: 422,
      body: {
        message: "The email field is required.",
        code: "validation",
        errors: { email: ["required"] },
      },
    };
    const error = await api
      .apiRequest("/auth/register", { method: "POST", body: {} })
      .catch((e: unknown) => e);
    expect(error).toBeInstanceOf(api.ApiError);
    expect(error).toMatchObject({
      name: "ApiError",
      status: 422,
      code: "validation",
      message: "The email field is required.",
      errors: { email: ["required"] },
    });
  });

  test("401 signs the user out locally (token removed)", async () => {
    const api = await load("lib/api.ts");
    api.setAuthToken("expired");
    reply = { status: 401, body: { message: "Unauthenticated." } };
    await expect(api.apiRequest("/me")).rejects.toMatchObject({ status: 401 });
    expect(api.getAuthToken()).toBeNull();
  });

  test("429 uses Retry-After; 403 and 5xx get friendly fallbacks only when the server sent no message", async () => {
    const api = await load("lib/api.ts");
    reply = { status: 429, body: {}, headers: { "retry-after": "12" } };
    await expect(api.apiRequest("/x")).rejects.toMatchObject({
      status: 429,
      retryAfter: 12,
      message: "The question generator is cooling down. Try again in 12 seconds.",
    });
    reply = { status: 403, body: {} };
    await expect(api.apiRequest("/x")).rejects.toMatchObject({
      message: "You do not have permission to perform this action.",
    });
    reply = { status: 403, body: { message: "Admins only." } };
    await expect(api.apiRequest("/x")).rejects.toMatchObject({ message: "Admins only." });
    reply = { status: 500, body: {} };
    await expect(api.apiRequest("/x")).rejects.toMatchObject({
      message: "Something went wrong on the server. Please try again.",
    });
  });

  test("a network failure is an ApiError with status 0; a 2xx HTML page is rejected as invalid", async () => {
    const api = await load("lib/api.ts");
    reply = new TypeError("Failed to fetch");
    await expect(api.apiRequest("/x")).rejects.toMatchObject({ status: 0, code: "network_error" });
    reply = { status: 200, type: "text/html", body: "<html>captive portal</html>" };
    await expect(api.apiRequest("/x")).rejects.toMatchObject({ code: "invalid_response" });
  });

  test("toList / toItem / errorMessage normalise the shapes the API returns", async () => {
    const api = await load("lib/api.ts");
    expect(api.toList([1, 2])).toEqual([1, 2]);
    expect(api.toList({ data: [3] })).toEqual([3]);
    expect(api.toList({ courses: [4], total: 1 })).toEqual([4]);
    expect(api.toList({ total: 0 })).toEqual([]);
    expect(api.toItem({ course: { id: 1 } }, "course")).toEqual({ id: 1 });
    expect(api.toItem({ data: { id: 2 } })).toEqual({ id: 2 });
    expect(api.toItem([1, 2])).toEqual([1, 2]);
    expect(api.errorMessage(new api.ApiError("Boom", 500), "fallback")).toBe("Boom");
    expect(api.errorMessage(new Error("x"), "fallback")).toBe("fallback");
    expect(api.errorMessage(new api.ApiError("", 500), "fallback")).toBe("fallback");
  });
});

// ---- api-envelope.ts ---------------------------------------------------------------------------
test.describe("fetchEnvelope (src/lib/api-envelope.ts)", () => {
  test("keeps the sibling fields apiRequest would drop (the empty-screen bug) and sends the token", async () => {
    const env = await load("lib/api-envelope.ts");
    store.set("talimi.auth.token", "tok-3");
    reply = { body: { data: [1], total: 9, last_page: 3 } };
    const body = await env.fetchEnvelope("/admin/users?page=1");
    expect(body).toEqual({ data: [1], total: 9, last_page: 3 });
    expect(calls[0].url).toBe(`${API}/admin/users?page=1`);
    expect((calls[0].init.headers as unknown as Record<string, string>).Authorization).toBe(
      "Bearer tok-3",
    );
  });

  test("a failed request throws an ApiError carrying the status", async () => {
    const env = await load("lib/api-envelope.ts");
    reply = { status: 403, body: { message: "Forbidden." } };
    await expect(env.fetchEnvelope("/admin/users")).rejects.toMatchObject({
      status: 403,
      message: "Forbidden.",
    });
    reply = { status: 500, type: "text/plain", body: "oops" };
    await expect(env.fetchEnvelope("/x")).rejects.toMatchObject({
      status: 500,
      message: "Request failed",
    });
  });
});

// ---- auth-routes.ts (role permissions) ---------------------------------------------------------
test.describe("role landing routes (src/lib/auth-routes.ts)", () => {
  test("each role lands on its own area; unknown/guest falls back to the student dashboard", async () => {
    const r = await load("lib/auth-routes.ts");
    expect(r.dashboardRouteForUser({ role: "student" })).toBe("/dashboard");
    expect(r.dashboardRouteForUser({ role: "mentor" })).toBe("/mentor");
    expect(r.dashboardRouteForUser({ role: "admin" })).toBe("/admin");
    expect(r.dashboardRouteForUser(null)).toBe("/dashboard");
    expect(r.dashboardRouteForUser(undefined)).toBe("/dashboard");
    expect(r.dashboardRouteForUser({})).toBe("/dashboard");
  });

  test("only a student who still needs onboarding is sent to the profile form after login", async () => {
    const r = await load("lib/auth-routes.ts");
    expect(r.postLoginRoute({ role: "student" }, true)).toBe("/profile/edit");
    expect(r.postLoginRoute({ role: "student" }, false)).toBe("/dashboard");
    expect(r.postLoginRoute({ role: "mentor" }, true)).toBe("/mentor");
    expect(r.postLoginRoute({ role: "admin" }, true)).toBe("/admin");
    expect(r.postLoginRoute(null, true)).toBe("/dashboard");
  });
});

// ---- timezone.ts -------------------------------------------------------------------------------
test.describe("Jerusalem time-zone helpers (src/lib/timezone.ts)", () => {
  test("date/time strings use Jerusalem wall-clock in winter (UTC+2) and summer (UTC+3)", async () => {
    const tz = await load("lib/timezone.ts");
    const winter = new Date("2025-01-15T22:30:00Z");
    expect(tz.zonedDateString(winter)).toBe("2025-01-16");
    expect(tz.zonedTimeString(winter)).toBe("00:30");
    expect(tz.zonedHourFraction(winter)).toBeCloseTo(0.5);
    const summer = new Date("2025-07-15T21:30:00Z");
    expect(tz.zonedDateString(summer)).toBe("2025-07-16");
    expect(tz.zonedTimeString(summer)).toBe("00:30");
  });

  test("zonedToInstant converts wall-clock to the right UTC instant and rejects garbage", async () => {
    const tz = await load("lib/timezone.ts");
    expect(tz.zonedToInstant("2025-01-16", "00:30").toISOString()).toBe("2025-01-15T22:30:00.000Z");
    expect(tz.zonedToInstant("2025-07-16", "00:30").toISOString()).toBe("2025-07-15T21:30:00.000Z");
    expect(tz.zonedToInstant("2025-01-16").toISOString()).toBe("2025-01-15T22:00:00.000Z");
    expect(tz.zonedToInstant("not-a-date")).toBeNull();
  });

  test("week starts on Sunday and day starts at Jerusalem midnight", async () => {
    const tz = await load("lib/timezone.ts");
    const wed = new Date("2025-01-15T10:00:00Z");
    expect(tz.zonedStartOfDay(wed).toISOString()).toBe("2025-01-14T22:00:00.000Z");
    expect(tz.zonedStartOfWeek(wed).toISOString()).toBe("2025-01-11T22:00:00.000Z"); // Sun 12 Jan
    const sunday = new Date("2025-01-12T09:00:00Z");
    expect(tz.zonedDateString(tz.zonedStartOfWeek(sunday))).toBe("2025-01-12");
  });

  test("addZonedDays moves calendar days, not 24h blocks, across the autumn clock change", async () => {
    const tz = await load("lib/timezone.ts");
    const sat = tz.zonedToInstant("2025-10-25", "00:00"); // still UTC+3
    const sun = tz.addZonedDays(sat, 1); // 26 Oct: the day clocks go back (25 hours long)
    const mon = tz.addZonedDays(sat, 2);
    expect(tz.zonedDateString(sun)).toBe("2025-10-26");
    expect(tz.zonedTimeString(sun)).toBe("00:00");
    expect(tz.zonedDateString(mon)).toBe("2025-10-27");
    expect(tz.zonedTimeString(mon)).toBe("00:00");
    expect((mon.getTime() - sun.getTime()) / 3_600_000).toBe(25);
  });

  test("formatZoned always renders in Jerusalem whatever the device zone", async () => {
    const tz = await load("lib/timezone.ts");
    const out = tz.formatZoned(
      new Date("2025-01-15T22:30:00Z"),
      { hour: "2-digit", minute: "2-digit", hour12: false },
      "en-GB",
    );
    expect(out).toBe("00:30");
  });
});

// ---- i18n-lang.ts / i18n-app.ts ---------------------------------------------------------------
test.describe("language helpers", () => {
  test("currentLang reads the stored choice and ignores unsupported values; dateLocale follows it", async () => {
    const l = await load("lib/i18n-lang.ts");
    expect(l.currentLang()).toBe("en");
    expect(l.dateLocale()).toBeUndefined();
    store.set("talimi-lang", "ar");
    expect(l.currentLang()).toBe("ar");
    expect(l.dateLocale()).toBe("ar-u-nu-latn");
    store.set("talimi-lang", "he");
    expect(l.dateLocale()).toBe("he");
    store.set("talimi-lang", "fr");
    expect(l.currentLang()).toBe("en");
  });

  test("fill replaces known placeholders and leaves unknown ones", async () => {
    const i = await load("lib/i18n-app.ts");
    expect(i.fill("{used} of {limit} used", { used: 2, limit: 3 })).toBe("2 of 3 used");
    expect(i.fill("Hello {name}", {})).toBe("Hello {name}");
  });

  test("tx keeps unknown text and handles the rate-limit pattern in every language", async () => {
    const i = await load("lib/i18n-app.ts");
    expect(i.tx("", "ar")).toBe("");
    expect(i.tx(null, "ar")).toBe("");
    expect(i.tx("Some validation message nobody translated", "he")).toBe(
      "Some validation message nobody translated",
    );
    const cooling = "The question generator is cooling down. Try again in 12 seconds.";
    expect(i.tx(cooling, "ar")).not.toBe(cooling);
    expect(i.tx(cooling, "ar")).toContain("12");
    expect(i.tx(cooling, "he")).toContain("12");
    expect(i.tx(cooling, "en")).toContain("12");
  });

  test("planLabel / monthLabel / weekdayLabel localise API values and pass unknown values through", async () => {
    const i = await load("lib/i18n-app.ts");
    const ar = i.appText("ar");
    const en = i.appText("en");
    expect(i.planLabel(en, "Free")).toBe(en.adminPeople.free);
    expect(i.planLabel(ar, "Pro")).toBe(ar.adminPeople.pro);
    expect(i.planLabel(ar, "Premium")).toBe(ar.adminPeople.premium);
    expect(i.planLabel(ar, "Enterprise")).toBe("Enterprise");
    expect(i.monthLabel("Jul", "en")).toBe("Jul");
    expect(i.monthLabel("Jul", "ar")).not.toBe("Jul");
    expect(i.monthLabel("Jul", "he")).not.toBe("Jul");
    expect(i.monthLabel("Xyz", "ar")).toBe("Xyz");
    expect(i.weekdayLabel(ar, "Mon")).toBe(ar.mentor.weekdays[1]);
    expect(i.weekdayLabel(ar, "Someday")).toBe("Someday");
  });
});

// ---- small shared utilities --------------------------------------------------------------------
test.describe("shared utilities", () => {
  test("cn merges classes and lets the last Tailwind utility win", async () => {
    const { cn } = await load("lib/utils.ts");
    expect(cn("p-2", "p-4")).toBe("p-4");
    expect(cn("w-full", false && "hidden", undefined, "mx-auto")).toBe("w-full mx-auto");
    expect(cn("h-40 w-full", "w-40")).toBe("h-40 w-40");
  });

  test("notification type -> category and icon mapping is consistent", async () => {
    const n = await load("lib/notification-display.ts");
    const cases: [string, string][] = [
      ["message.new", "Message"],
      ["booking.requested", "Booking"],
      ["session.reminder", "Session"],
      ["lecture.ready", "Recording"],
      ["forum.replied", "Community"],
      ["forum.liked", "Community"],
      ["mentor.approved", "Verification"],
      ["something.else", "Notification"],
    ];
    for (const [type, category] of cases) expect(n.categoryFor(type)).toBe(category);
    expect(n.iconFor("forum.replied")).not.toBe(n.iconFor("forum.liked"));
    expect(n.iconFor("unknown")).toBe(n.iconFor("another.unknown"));
    expect(n.iconFor("message.new")).not.toBe(n.iconFor("unknown"));
  });

  test("the static error page is a complete, self-contained HTML document", async () => {
    const { renderErrorPage } = await load("lib/error-page.ts");
    const html = renderErrorPage();
    expect(html.startsWith("<!doctype html>")).toBe(true);
    expect(html).toContain("This page didn't load");
    expect(html).toContain('href="/"');
    expect(html).not.toMatch(/<script/i);
  });
});

// ---- regressions found on 2026-11-30 -------------------------------------------------------------
test.describe("regressions: realtime transports and the data envelope", () => {
  test("LB-04: realtime.ts never restricts pusher-js to wss only (that made the connection fail before any socket opened)", async () => {
    const src = readFileSync(path.join(frontendDir, "src", "lib", "realtime.ts"), "utf8");
    const m = src.match(/enabledTransports:\s*(\[[^\]]*\]|[^,\n]+)/);
    expect(m, "enabledTransports option missing").not.toBeNull();
    expect(m![1]).toContain('"ws"');
    expect(m![1]).toContain('"wss"');
    expect(m![1]).not.toMatch(/forceTLS\s*\?/);
  });

  test("new API clients return the unwrapped payload (apiRequest already strips { data }; reading .data again returned undefined)", async () => {
    const s = await load("lib/sessions-api.ts");
    reply = { body: { data: { id: 3, session_id: 9, rating: 4, comment: "ok", status: "published" } } };
    expect((await s.studentRatingsApi.get(9)).rating).toBe(4);
    reply = { body: { data: null } };
    expect(await s.studentRatingsApi.get(9)).toBeNull();
    reply = { body: { data: { consent_required: true, workload: null, study_plan: [], suggestions: [], providers: [] } } };
    expect((await s.insightsApi.get()).consent_required).toBe(true);
    reply = { body: { data: { enabled: true, expertise: "anxiety", saved: true } } };
    expect((await s.recommendationPrefsApi.get()).expertise).toBe("anxiety");
    reply = { body: { data: { id: 5 } } };
    expect((await s.feedbackApi.send({ message: "hello there", anonymous: true })).id).toBe(5);
  });
});

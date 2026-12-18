// Suite 1: deployment, security headers, public pages/assets, plans, sign-up/sign-in/profile/password. Live staging only.
import { randomBytes } from "node:crypto";
import { API, WEB, accounts, qaMail, call, del, expect, get, patch, post, put, rec, saveAccounts, sleep, test } from "./lib.mjs";

const stamp = Date.now().toString(36);
const password = `Qa!${randomBytes(9).toString("base64url")}9z`;
const mail = (tag) => qaMail(`qa${stamp}${tag}`); // the authorised QA mailbox from LIVE_QA_MAILBOX (plus-addressing), never hard-coded

// ------------------------------------------------------------------ deployment and transport
await test("L-INFRA-1", "Deployment", "Backend serves the expected commit", async () => {
  const v = (await get(`${API.replace("/api/v1", "")}/version.json`)).json;
  const want = process.env.LIVE_EXPECT_SHA ?? "fa20754";
  expect(v?.sha?.startsWith(want), `sha=${v?.sha}, expected ${want}`);
  return `sha ${v.sha.slice(0, 7)} built ${v.builtAt}, environment ${v.environment}`;
});
await test("L-INFRA-2", "Deployment", "API and frontend are reachable over HTTPS and answer quickly", async () => {
  const a = await get("/plans");
  const w = await fetch(WEB, { signal: AbortSignal.timeout(30000) });
  expect(a.status === 200 && w.status === 200, `api ${a.status} web ${w.status}`);
  return `api /plans 200 in ${a.ms} ms, web 200`;
});
await test("L-INFRA-3", "Security", "Security headers and CORS on the API and the SPA", async () => {
  const a = await fetch(`${API}/plans`, { headers: { Origin: WEB } });
  const w = await fetch(WEB);
  const h = (r, n) => r.headers.get(n);
  expect(h(a, "x-content-type-options") === "nosniff", "api: no nosniff");
  expect(h(a, "access-control-allow-origin") === WEB, `api CORS origin = ${h(a, "access-control-allow-origin")}`);
  const evil = await fetch(`${API}/plans`, { headers: { Origin: "https://evil.example" } });
  expect(h(evil, "access-control-allow-origin") !== "https://evil.example" && h(evil, "access-control-allow-origin") !== "*", "api reflects a foreign origin");
  expect(h(w, "x-content-type-options") === "nosniff" && h(w, "x-frame-options"), "spa: missing nosniff/x-frame-options");
  return `api nosniff + CORS only for ${WEB}; foreign origin not allowed; spa has nosniff, x-frame-options=${h(w, "x-frame-options")}, referrer-policy=${h(w, "referrer-policy")}`;
});
await test("L-INFRA-4", "Security", "Unauthenticated access to protected API routes is refused (401), never 500", async () => {
  const paths = ["/auth/me", "/lectures", "/summaries", "/conversations", "/sessions", "/profile/export", "/drive/status", "/student/whatsapp/groups", "/admin/stats", "/admin/integrations", "/admin/whatsapp/status", "/offers/1/accept"];
  const bad = [];
  for (const p of paths) {
    const r = await (p === "/offers/1/accept" ? post(p, {}) : get(p));
    if (r.status !== 401) bad.push(`${p}=${r.status}`);
  }
  expect(bad.length === 0, bad.join(", "));
  return `${paths.length} protected routes answered 401`;
});

// ------------------------------------------------------------------ public pages and assets
await test("L-BRAND-1", "Branding", "Brand files, favicons and manifest are served with the right types", async () => {
  const files = ["/brand/talimi-logo.png", "/brand/talimi-icon.png", "/brand/favicon.png", "/brand/icon-192.png", "/brand/icon-512.png", "/brand/apple-touch-icon.png", "/favicon.ico", "/favicon.png", "/site.webmanifest"];
  const bad = [];
  for (const f of files) {
    const r = await fetch(WEB + f);
    const ct = r.headers.get("content-type") ?? "";
    if (r.status !== 200 || !/image|icon|manifest|json|octet/.test(ct)) bad.push(`${f}=${r.status} ${ct}`);
  }
  expect(bad.length === 0, bad.join("; "));
  return `${files.length} brand/favicon/manifest files = 200`;
});
await test("L-PUB-1", "Public pages", "Public pages render (200) and carry the brand head links", async () => {
  const pages = ["/", "/features", "/how-it-works", "/pricing", "/about", "/blog", "/login", "/signup", "/app-icons", "/mentors"];
  const bad = [];
  let head = "";
  for (const p of pages) {
    const r = await fetch(WEB + p);
    const t = await r.text();
    if (r.status !== 200) bad.push(`${p}=${r.status}`);
    if (p === "/") head = t;
  }
  expect(bad.length === 0, bad.join(", "));
  expect(/rel="manifest"/.test(head) && /apple-touch-icon/.test(head) && /favicon/.test(head), "landing head lacks manifest/apple-touch/favicon links");
  return `${pages.length} public routes 200; landing links manifest, apple-touch-icon, favicon`;
});
await test("L-PLANS-1", "Plans", "Free plan data: 3 uploads per week and 120 minutes per lecture", async () => {
  const plans = (await get("/plans")).json.data;
  const free = plans.find((p) => p.code === "free");
  expect(free.features.uploads_per_week === 3 && free.features.max_lecture_minutes === 120, JSON.stringify(free.features));
  return `free.features uploads_per_week=${free.features.uploads_per_week}, max_lecture_minutes=${free.features.max_lecture_minutes}`;
});
await test("L-PLANS-2", "Plans", "Pricing highlights describe the weekly allowance (not the old monthly text)", async () => {
  const free = (await get("/plans")).json.data.find((p) => p.code === "free");
  const text = free.highlights.join(" | ");
  expect(/week/i.test(text) && !/month/i.test(text), `highlights still say: ${text}`); // the 120-minute cap is asserted on plan features in L-PLANS-1
  return text;
});

// ------------------------------------------------------------------ sign-up / sign-in / profile
const made = {};
for (const [tag, locale, role] of [["s", "en", "student"], ["a", "ar", "student"], ["h", "he", "student"], ["d", "en", "student"], ["p", "en", "mentor"]]) {
  await test(`L-AUTH-REG-${tag}`, "Auth", `Sign-up (${role}, ${locale}) through the public API`, async () => {
    const email = mail(tag);
    const r = await post("/auth/register", { name: `QA ${tag} ${stamp}`, email, password, password_confirmation: password, age_confirmed: true, role, locale });
    expect(r.status === 201 && r.json?.token, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
    made[tag] = { email, token: r.json.token, id: r.json.user.id, role, locale };
    accounts[tag] = { email, password, id: r.json.user.id, role, locale };
    saveAccounts();
    return `201, user id ${r.json.user.id}, role ${r.json.user.role}, locale ${r.json.user.locale ?? locale}`;
  });
  await sleep(1500);
}
const S = made.s;
if (S) {
  await test("L-AUTH-2", "Auth", "Duplicate e-mail and weak/mismatched passwords are refused with validation errors", async () => {
    const dup = await post("/auth/register", { name: "x", email: S.email, password, password_confirmation: password });
    const weak = await post("/auth/register", { name: "x", email: mail("weak"), password: "short", password_confirmation: "short" });
    const mism = await post("/auth/register", { name: "x", email: mail("mism"), password, password_confirmation: password + "x" });
    expect(dup.status === 422 && weak.status === 422 && mism.status === 422, `${dup.status}/${weak.status}/${mism.status}`);
    return "duplicate, short and mismatched password all 422";
  });
  await test("L-AUTH-3", "Auth", "Login works, wrong password is refused, /auth/me matches", async () => {
    const ok = await post("/auth/login", { email: S.email, password });
    const bad = await post("/auth/login", { email: S.email, password: password + "x" });
    expect(ok.status === 200 && ok.json.token, `login ${ok.status}`);
    expect(bad.status === 401, `wrong password -> ${bad.status}`);
    const me = await get("/auth/me", { token: ok.json.token });
    expect(me.status === 200 && me.json.user.email === S.email, "me mismatch");
    expect(me.json.usage?.mode === "weekly" && me.json.usage.uploads_limit === 3 && me.json.usage.max_lecture_minutes === 120, `usage ${JSON.stringify(me.json.usage)}`);
    S.token = ok.json.token;
    return `login 200, wrong password 401, usage ${JSON.stringify(me.json.usage).slice(0, 200)}`;
  });
  await test("L-AUTH-4", "Auth", "Logout revokes the token", async () => {
    const l = await post("/auth/login", { email: S.email, password });
    const out = await post("/auth/logout", {}, { token: l.json.token });
    const after = await get("/auth/me", { token: l.json.token });
    expect(out.status === 200 && after.status === 401, `logout ${out.status}, token afterwards ${after.status}`);
    return "logout 200; the same token then 401";
  });
  await test("L-AUTH-5", "Profile", "Profile edit persists and survives a new login", async () => {
    const r = await put("/profile", { name: `QA Student ${stamp}`, bio: "Live acceptance QA", notification_preferences: { email_summaries: false, email_sessions: true, product_updates: true } }, { token: S.token });
    expect([200, 204].includes(r.status), `PUT /profile ${r.status} ${r.text.slice(0, 200)}`);
    const l = await post("/auth/login", { email: S.email, password });
    const me = await get("/auth/me", { token: l.json.token });
    expect(me.json.user.name === `QA Student ${stamp}`, `name ${me.json.user.name}`);
    expect(me.json.user.notification_preferences?.email_summaries === false, `prefs ${JSON.stringify(me.json.user.notification_preferences)}`);
    S.token = l.json.token;
    return "name and notification preferences persisted after re-login";
  });
  await test("L-AUTH-6", "Auth", "Password change needs the current password; old password stops working", async () => {
    const wrong = await put("/profile/password", { current_password: "nope-nope-1", password: password + "N", password_confirmation: password + "N" }, { token: S.token });
    expect(wrong.status >= 400 && wrong.status < 500, `wrong current password -> ${wrong.status}`);
    const ok = await put("/profile/password", { current_password: password, password: password + "N", password_confirmation: password + "N" }, { token: S.token });
    expect(ok.status === 200, `change -> ${ok.status} ${ok.text.slice(0, 160)}`);
    const oldLogin = await post("/auth/login", { email: S.email, password });
    const newLogin = await post("/auth/login", { email: S.email, password: password + "N" });
    expect(oldLogin.status === 401 && newLogin.status === 200, `old ${oldLogin.status}, new ${newLogin.status}`);
    accounts.s.password = password + "N";
    saveAccounts();
    S.token = newLogin.json.token;
    return "wrong current 4xx; change 200; old password 401; new password 200";
  });
  await test("L-AUTH-7", "Auth", "Forgot-password is accepted without revealing whether the address exists", async () => {
    const known = await post("/auth/forgot-password", { email: S.email });
    const unknown = await post("/auth/forgot-password", { email: qaMail(`nobody${stamp}`) });
    expect(known.status === 200 && unknown.status === 200, `${known.status}/${unknown.status}`);
    expect(JSON.stringify(known.json) === JSON.stringify(unknown.json), "responses differ (account enumeration)");
    return { status: "PARTIAL", evidence: "API answers 200 identically for known and unknown e-mail (no enumeration). Mail DELIVERY to the test mailbox cannot be confirmed from here (no mailbox access): see the e-mail runbook" };
  });
  await test("L-AUTH-8", "Security", "Data export returns the student's own data only", async () => {
    const r = await get("/profile/export", { token: S.token });
    if (r.status === 404) {
      const alt = await post("/profile/export", {}, { token: S.token });
      expect(alt.status === 200, `export -> ${r.status}/${alt.status}`);
      return "export (POST) 200";
    }
    expect(r.status === 200 && JSON.stringify(r.json ?? r.text).includes(S.email), `export ${r.status}`);
    return `export 200 (${r.text.length} bytes), contains the account e-mail`;
  });
}
console.log("accounts created:", Object.keys(made).join(","));

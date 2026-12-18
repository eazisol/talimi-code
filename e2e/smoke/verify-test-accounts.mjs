#!/usr/bin/env node
/**
 * Verifies the three client testing accounts (student / provider / admin) against a running API.
 *
 *   VERIFY_API_URL=https://api-staging.talimi.co/api/v1 \
 *   TEST_STUDENT_PASSWORD=... TEST_MENTOR_PASSWORD=... TEST_ADMIN_PASSWORD=... \
 *   node e2e/smoke/verify-test-accounts.mjs
 *
 * Optional: VERIFY_WEB_URL=https://staging.talimi.co also checks that the app shell answers, and
 * VERIFY_ROLES=student,mentor limits the roles (use it when an account, e.g. an admin that already
 * existed, is not one of the newly issued ones and its password is not available).
 * Passwords are read from the environment only, are never printed and never written anywhere. The script
 * logs in, reads, and logs out again (deleting the tokens it created); it creates no other data.
 * Plain Node 18+ (global fetch), no packages.
 */
const api = (process.env.VERIFY_API_URL ?? "").replace(/\/+$/, "");
const web = (process.env.VERIFY_WEB_URL ?? "").replace(/\/+$/, "");
const WANTED = (process.env.VERIFY_ROLES ?? "student,mentor,admin").split(",").map((r) => r.trim()).filter(Boolean);
const ACCOUNTS = [
  { role: "student", email: process.env.TEST_STUDENT_EMAIL ?? "student@talimi.co", env: "TEST_STUDENT_PASSWORD" },
  { role: "mentor", email: process.env.TEST_MENTOR_EMAIL ?? "mentor@talimi.co", env: "TEST_MENTOR_PASSWORD" },
  { role: "admin", email: process.env.TEST_ADMIN_EMAIL ?? "admin@talimi.co", env: "TEST_ADMIN_PASSWORD" },
].filter((a) => WANTED.includes(a.role));

if (!api) {
  console.error("Set VERIFY_API_URL (API base including /api/v1).");
  process.exit(2);
}
if (/\/\/(api|beta|www)\.talimi\.co(\/|$)/i.test(api) || /\/\/talimi\.co(\/|$)/i.test(api)) {
  console.error("Refusing to run against a production host.");
  process.exit(2);
}

let failed = 0;
const line = (ok, text) => {
  if (!ok) failed++;
  console.log(`${ok ? "PASS" : "FAIL"}  ${text}`);
};

async function call(method, path, token, body) {
  const res = await fetch(`${api}${path}`, {
    method,
    headers: {
      Accept: "application/json",
      ...(body ? { "Content-Type": "application/json" } : {}),
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    body: body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(30_000),
  });
  let json = null;
  try {
    json = await res.json();
  } catch {
    /* not JSON */
  }
  return { status: res.status, json };
}

const tokens = {};
for (const a of ACCOUNTS) {
  const password = process.env[a.env];
  if (!password) {
    line(false, `${a.role}: ${a.env} is not set`);
    continue;
  }
  const r = await call("POST", "/auth/login", null, { email: a.email, password });
  const ok = r.status === 200 && r.json?.user?.role === a.role && !!r.json?.token;
  line(ok, `${a.role} (${a.email}): login -> ${r.status}, role ${r.json?.user?.role ?? "?"}`);
  if (ok) tokens[a.role] = r.json.token;
}

const expectStatus = async (role, method, path, expected, label) => {
  if (!tokens[role]) return line(false, `${role}: ${label} (not logged in)`);
  const r = await call(method, path, tokens[role]);
  line(r.status === expected, `${role}: ${label} -> ${r.status} (expected ${expected})`);
  return r;
};

if (tokens.student) {
  const me = await call("GET", "/auth/me", tokens.student);
  line(me.status === 200 && me.json?.user?.role === "student", "student: /auth/me returns the student");
  await expectStatus("student", "GET", "/dashboard", 200, "student dashboard data");
  await expectStatus("student", "GET", "/admin/stats", 403, "admin API is refused");
  await expectStatus("student", "GET", "/mentor/earnings/summary", 403, "provider API is refused");
}
if (tokens.mentor) {
  const profile = await expectStatus("mentor", "GET", "/mentor/profile", 200, "provider profile");
  const p = profile?.json?.data ?? profile?.json ?? {};
  line(p.verification_status === "approved", `mentor: profile is approved (${p.verification_status})`);
  line(p.is_listed === true || p.listed === true, "mentor: profile is listed");
  await expectStatus("mentor", "GET", "/mentor/earnings/summary", 200, "provider earnings");
  await expectStatus("mentor", "GET", "/sessions?scope=mentor", 200, "provider sessions");
  await expectStatus("mentor", "GET", "/admin/stats", 403, "admin API is refused");
  const listing = await call("GET", "/mentors?per_page=100");
  const slug = p.slug ?? p.id;
  line(listing.status === 200 && JSON.stringify(listing.json).includes(String(slug)), "mentor: appears in the public provider list");
}
if (tokens.admin) {
  await expectStatus("admin", "GET", "/admin/stats", 200, "admin dashboard data");
  await expectStatus("admin", "GET", "/admin/users", 200, "admin user list");
  await expectStatus("admin", "GET", "/admin/mentors", 200, "admin provider queue");
}

if (web) {
  for (const path of ["/login", "/dashboard", "/mentor", "/admin"]) {
    try {
      const res = await fetch(`${web}${path}`, { headers: { Accept: "text/html" }, signal: AbortSignal.timeout(30_000) });
      line(res.status === 200, `web: ${path} answers ${res.status} (app shell only; the role redirect happens in the browser)`);
    } catch (error) {
      line(false, `web: ${path} unreachable (${error.message})`);
    }
  }
}

for (const [role, token] of Object.entries(tokens)) {
  const r = await call("POST", "/auth/logout", token);
  line(r.status === 200, `${role}: logged out, token deleted`);
}

console.log(failed === 0 ? "\nALL CHECKS PASSED" : `\n${failed} CHECK(S) FAILED`);
process.exit(failed === 0 ? 0 : 1);

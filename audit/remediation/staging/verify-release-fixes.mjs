#!/usr/bin/env node
// Focused, read-only verification of the 2026-11-13 staging fixes. No writes, no provider calls.
//
//   node audit/remediation/staging/verify-release-fixes.mjs
//   STAGING_TOKEN=<bearer token of a QA account> node audit/remediation/staging/verify-release-fixes.mjs
//
// Without STAGING_TOKEN the authenticated checks are reported as SKIPPED (not PASS).
// Staging only: the hosts are fixed below and the script refuses any other.

const WEB = "https://staging.talimi.co";
const API = "https://api-staging.talimi.co/api/v1";
const TOKEN = process.env.STAGING_TOKEN;
const results = [];

const record = (name, status, detail = "") => {
  results.push({ name, status, detail });
  console.log(`${status.padEnd(7)} ${name}${detail ? "  — " + detail : ""}`);
};
const check = (name, ok, detail) => record(name, ok ? "PASS" : "FAIL", detail);
const auth = TOKEN ? { Authorization: `Bearer ${TOKEN}` } : {};

// 1. Frontend security headers on HTML, a static asset and a 404 page.
const html = await fetch(`${WEB}/pricing`);
const text = await html.text();
const entry = text.match(/\/assets\/index-[A-Za-z0-9_-]+\.js/)?.[0];
const expected = {
  "x-content-type-options": "nosniff",
  "x-frame-options": "SAMEORIGIN",
  "referrer-policy": "strict-origin-when-cross-origin",
  "permissions-policy": "camera=(), geolocation=(), microphone=(self)",
};
const headerTargets = [
  ["HTML page", html],
  ["static asset", entry ? await fetch(WEB + entry) : null],
  ["404 page", await fetch(`${WEB}/nope-${Date.now()}`)],
];
for (const [label, res] of headerTargets) {
  if (!res) {
    record(`security headers: ${label}`, "FAIL", "could not locate the asset");
    continue;
  }
  const bad = Object.entries(expected).filter(([k, v]) => res.headers.get(k) !== v);
  check(`security headers: ${label}`, bad.length === 0, bad.map(([k]) => k).join(", "));
}
record("frontend entry bundle", "INFO", entry ?? "not found");

// 2. CORS preflight: cacheable for staging origin, not granted to a foreign origin.
const pf = (origin) =>
  fetch(`${API}/auth/login`, {
    method: "OPTIONS",
    headers: {
      Origin: origin,
      "Access-Control-Request-Method": "POST",
      "Access-Control-Request-Headers": "authorization,content-type",
    },
  });
const ok = await pf(WEB);
check("CORS max-age is 600", ok.headers.get("access-control-max-age") === "600", `got ${ok.headers.get("access-control-max-age")}`);
check("CORS allows the staging origin", ok.headers.get("access-control-allow-origin") === WEB);
const evil = await pf("https://evil.example");
check("CORS refuses a foreign origin", !evil.headers.get("access-control-allow-origin"));

// 3. Non-numeric IDs are 404, never 500 (needs a token; these routes are authenticated).
if (TOKEN) {
  for (const path of ["/courses/abc", "/folders/undefined", "/books/x", "/summaries/null"]) {
    const r = await fetch(API + path, { headers: { Accept: "application/json", ...auth } });
    check(`GET ${path} returns 404`, r.status === 404, `got ${r.status}`);
  }
  const me = await fetch(`${API}/auth/me`, { headers: { Accept: "application/json", ...auth } });
  check("GET /auth/me returns 200", me.status === 200, `got ${me.status}`);
} else {
  for (const n of ["non-numeric id routes return 404", "/auth/me returns 200", "/study/due stays 2xx under load"]) {
    record(n, "SKIPPED", "set STAGING_TOKEN");
  }
}

// 4. /study/due intermittent 500: two small sequential bursts, kept under the 60/min limit.
//    A 500 here is the bug; 429 is only the rate limiter and is reported separately.
if (TOKEN) {
  const tally = {};
  const started = Date.now();
  for (let burst = 0; burst < 2; burst++) {
    const codes = await Promise.all(
      Array.from({ length: 12 }, async () => {
        try {
          return (await fetch(`${API}/study/due`, { headers: { Accept: "application/json", ...auth } })).status;
        } catch {
          return "network-error";
        }
      }),
    );
    for (const c of codes) tally[c] = (tally[c] ?? 0) + 1;
  }
  const seconds = Math.round((Date.now() - started) / 1000);
  check("/study/due: no 5xx in 24 parallel requests", !Object.keys(tally).some((c) => /^5/.test(c)), `${JSON.stringify(tally)} in ${seconds}s`);
}

const failed = results.filter((r) => r.status === "FAIL").length;
const skipped = results.filter((r) => r.status === "SKIPPED").length;
console.log(`\n${results.filter((r) => r.status === "PASS").length} passed, ${failed} failed, ${skipped} skipped`);
process.exit(failed ? 1 : 0);

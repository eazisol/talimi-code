#!/usr/bin/env node
/**
 * Talimi read-only staging smoke check. No Playwright, no dependencies, no accounts, no writes.
 *
 *   SMOKE_BASE_URL=https://staging.talimi.co \
 *   SMOKE_API_URL=https://api-staging.talimi.co/api/v1 \
 *   node e2e/smoke/staging-smoke.mjs
 *
 * Optional:
 *   SMOKE_EXPECT_PRODUCTION=1   also require HSTS, no localhost CORS origin, webhook disabled (needs SMOKE_CHECK_WEBHOOK=1)
 *   SMOKE_CHECK_WEBHOOK=1       POST an EMPTY, unsigned body to the payment webhook (rejected without state change)
 *
 * Only GET / OPTIONS requests are sent (plus the optional webhook probe above). Exit code 1 on any failure.
 */
const base = (process.env.SMOKE_BASE_URL ?? "").replace(/\/+$/, "");
const api = (process.env.SMOKE_API_URL ?? "").replace(/\/+$/, "");
if (!base || !api) {
  console.error("Set SMOKE_BASE_URL (frontend origin) and SMOKE_API_URL (API base incl. /api/v1).");
  process.exit(2);
}
const apiOrigin = new URL(api).origin;
const expectProd = process.env.SMOKE_EXPECT_PRODUCTION === "1";
const origin = new URL(base).origin;

const results = [];
async function check(name, fn) {
  try {
    const detail = await fn();
    results.push({ name, ok: true, detail: detail ?? "" });
    console.log(`PASS  ${name}${detail ? "  (" + detail + ")" : ""}`);
  } catch (e) {
    results.push({ name, ok: false, detail: String(e.message ?? e) });
    console.log(`FAIL  ${name}  -> ${e.message ?? e}`);
  }
}
function must(cond, msg) {
  if (!cond) throw new Error(msg);
}
const req = (url, init = {}) =>
  fetch(url, { redirect: "manual", signal: AbortSignal.timeout(20000), ...init });

await check("API health /up returns 200", async () => {
  const r = await req(`${apiOrigin}/up`);
  must(r.status === 200, `status ${r.status}`);
});

await check("Public plans list (GET /plans) is JSON with data", async () => {
  const r = await req(`${api}/plans`, { headers: { Accept: "application/json" } });
  must(r.status === 200, `status ${r.status}`);
  const j = await r.json();
  must(Array.isArray(j.data) && j.data.length > 0, "no plans in response (seed PlanSeeder?)");
  return `${j.data.length} plans`;
});

for (const path of ["/dashboard", "/courses", "/summaries", "/admin/stats"]) {
  await check(`Guest gets JSON 401 on ${path} (Accept: application/json)`, async () => {
    const r = await req(`${api}${path}`, { headers: { Accept: "application/json" } });
    must(r.status === 401, `status ${r.status}`);
    must((r.headers.get("content-type") ?? "").includes("json"), "not JSON");
  });
}

await check("Guest gets JSON 401 (not 500/redirect) WITHOUT an Accept header", async () => {
  const r = await req(`${api}/dashboard`, { headers: { Accept: "*/*" } });
  must(r.status === 401, `status ${r.status}`);
  must((r.headers.get("content-type") ?? "").includes("json"), "not JSON");
  const text = await r.text();
  must(!/Route \[login\]|vendor[\\/]laravel|Stack trace/i.test(text), "debug output leaked");
});

await check("Error bodies do not expose exception/file (APP_DEBUG off)", async () => {
  const r = await req(`${api}/admin/stats`, { headers: { Accept: "application/json" } });
  const text = await r.text();
  must(!/"exception"|"file"|"trace"/.test(text), "response contains debug keys");
});

await check(`CORS preflight from ${origin} is allowed with credentials`, async () => {
  const r = await req(`${api}/auth/login`, {
    method: "OPTIONS",
    headers: {
      Origin: origin,
      "Access-Control-Request-Method": "POST",
      "Access-Control-Request-Headers": "content-type,authorization",
    },
  });
  must(r.status === 200 || r.status === 204, `status ${r.status}`);
  must(
    r.headers.get("access-control-allow-origin") === origin,
    `ACAO=${r.headers.get("access-control-allow-origin")}`,
  );
  must(r.headers.get("access-control-allow-credentials") === "true", "credentials header missing");
});

await check("CORS preflight from an unknown origin is NOT allowed", async () => {
  const r = await req(`${api}/auth/login`, {
    method: "OPTIONS",
    headers: { Origin: "https://evil.example", "Access-Control-Request-Method": "POST" },
  });
  const acao = r.headers.get("access-control-allow-origin");
  must(acao === null || (acao !== "*" && acao !== "https://evil.example"), `ACAO=${acao}`);
});

await check(
  "CORS: localhost origin is rejected" + (expectProd ? "" : " (informational outside production)"),
  async () => {
    const r = await req(`${api}/auth/login`, {
      method: "OPTIONS",
      headers: { Origin: "http://localhost:5173", "Access-Control-Request-Method": "POST" },
    });
    const acao = r.headers.get("access-control-allow-origin");
    if (expectProd) must(acao === null, `ACAO=${acao}`);
    return `ACAO=${acao}`;
  },
);

await check("API security headers present (nosniff, frame, referrer)", async () => {
  const r = await req(`${api}/plans`, { headers: { Accept: "application/json" } });
  must(r.headers.get("x-content-type-options") === "nosniff", "X-Content-Type-Options missing");
  must(r.headers.get("x-frame-options") === "DENY", "X-Frame-Options missing");
  must(r.headers.get("referrer-policy") === "no-referrer", "Referrer-Policy missing");
  if (expectProd || apiOrigin.startsWith("https://")) {
    must(!!r.headers.get("strict-transport-security"), "HSTS missing over HTTPS");
  }
});

await check("API is served over HTTPS" + (expectProd ? "" : " (informational)"), async () => {
  if (expectProd) must(apiOrigin.startsWith("https://"), apiOrigin);
  return apiOrigin;
});

await check("Frontend login page renders an SPA shell", async () => {
  const r = await req(`${base}/login`, { headers: { Accept: "text/html" } });
  must(r.status === 200, `status ${r.status}`);
  const html = await r.text();
  must(/<html/i.test(html) && /<script/i.test(html), "no HTML shell with scripts");
  must(
    !/api\.talimi\.co/.test(html) || apiOrigin.includes("api.talimi.co"),
    "build points at the production API",
  );
});

await check("Frontend root renders", async () => {
  const r = await req(`${base}/`, { headers: { Accept: "text/html" } });
  must(r.status === 200, `status ${r.status}`);
});

if (process.env.SMOKE_CHECK_WEBHOOK === "1") {
  await check(
    "Payment webhook rejects an unsigned empty call (disabled or signature required)",
    async () => {
      const r = await req(`${api}/public/webhooks/payments`, {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: "{}",
      });
      must([401, 403, 404, 422].includes(r.status), `status ${r.status} (must not be 2xx)`);
      return `status ${r.status}`;
    },
  );
}

const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
process.exit(failed.length ? 1 : 0);

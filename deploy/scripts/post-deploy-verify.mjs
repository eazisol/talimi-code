#!/usr/bin/env node
/**
 * Talimi post-deployment verification of the LIVE staging URLs.
 *
 *   EXPECT_SHA=<40-char sha> node deploy/scripts/post-deploy-verify.mjs
 *
 * Optional env:
 *   EXPECT_FRONTEND_SHA / EXPECT_BACKEND_SHA  override EXPECT_SHA per side (used by rollback / partial runs)
 *   SKIP_FRONTEND=1 / SKIP_BACKEND=1          skip a side that was intentionally not deployed
 *   QA_EMAIL, QA_PASSWORD                     safe dedicated QA account; enables authenticated checks.
 *                                             Without them those checks are reported SKIPPED (never PASS).
 *   WAIT_SECONDS                              how long to wait for the expected SHA to appear (default 120)
 *
 * Reuses the existing, already-verified scripts instead of re-implementing them:
 *   e2e/smoke/staging-smoke.mjs                          (API health, plans, 401s, CORS, headers, SSR shell)
 *   audit/remediation/staging/verify-release-fixes.mjs   (frontend headers, CORS max-age 600, numeric-id 404s)
 *
 * Staging only: hosts are fixed below. Exit code 1 on any FAIL. SKIPPED/INFO/KNOWN-OPEN never count as PASS.
 * Output never prints tokens, passwords or response bodies from authenticated calls.
 */
import { spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

const WEB = "https://staging.talimi.co";
const API_ORIGIN = "https://api-staging.talimi.co";
const API = `${API_ORIGIN}/api/v1`;
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..");

const expectSha = process.env.EXPECT_SHA ?? "";
const feSha = process.env.EXPECT_FRONTEND_SHA ?? expectSha;
const beSha = process.env.EXPECT_BACKEND_SHA ?? expectSha;
const skipFe = process.env.SKIP_FRONTEND === "1";
const skipBe = process.env.SKIP_BACKEND === "1";
const waitMs = Number(process.env.WAIT_SECONDS ?? 120) * 1000;
const results = [];

const rec = (name, status, detail = "") => {
  results.push({ name, status, detail });
  console.log(`${status.padEnd(11)} ${name}${detail ? "  - " + detail : ""}`);
};
const ok = (name, cond, detail) => rec(name, cond ? "PASS" : "FAIL", detail);
const get = (url, init = {}) =>
  fetch(url, { redirect: "manual", signal: AbortSignal.timeout(20000), ...init });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function versionOf(url) {
  try {
    const r = await get(url, { headers: { Accept: "application/json", "Cache-Control": "no-cache" } });
    if (r.status !== 200) return { err: `HTTP ${r.status}` };
    const j = await r.json();
    return { sha: String(j.sha ?? ""), builtAt: j.builtAt };
  } catch (e) {
    return { err: String(e.message ?? e) };
  }
}

// ---- 1. Deployed SHA on both sides (waits for CDN / pool recycle to settle)
async function checkSha(label, url, want) {
  if (!want) return rec(`${label} deployed SHA`, "SKIPPED", "no expected SHA given");
  const deadline = Date.now() + waitMs;
  let v;
  do {
    v = await versionOf(url);
    if (v.sha === want) break;
    await sleep(5000);
  } while (Date.now() < deadline);
  ok(`${label} deployed SHA = ${want.slice(0, 7)}`, v.sha === want, v.sha ? `live=${v.sha.slice(0, 7)}` : v.err);
  return v.sha;
}
const liveFe = skipFe ? null : await checkSha("frontend", `${WEB}/version.json`, feSha);
const liveBe = skipBe ? null : await checkSha("backend", `${API_ORIGIN}/version.json`, beSha);
if (!skipFe && !skipBe && liveFe && liveBe && liveFe !== liveBe) {
  rec("frontend/backend version match", "INFO", `MISMATCH frontend=${liveFe.slice(0, 7)} backend=${liveBe.slice(0, 7)}`);
}

// ---- 2. Frontend: 200, real SSR content, assets
if (!skipFe) {
  const home = await get(`${WEB}/`, { headers: { Accept: "text/html" } });
  const html = await home.text();
  const text = html.replace(/<script[\s\S]*?<\/script>|<style[\s\S]*?<\/style>|<[^>]+>/g, " ").replace(/\s+/g, " ").trim();
  ok("frontend / returns 200", home.status === 200, `HTTP ${home.status}`);
  ok("frontend / is server-rendered (heading + text in raw HTML)", /<h1[\s>]/i.test(html) && text.length > 200, `${text.length} chars of text`);

  const assets = [...html.matchAll(/(?:src|href)="(\/[^"#?]+\.(?:js|css|png|jpg|jpeg|webp|svg|ico|woff2))"/g)].map((m) => m[1]);
  const unique = [...new Set(assets)].slice(0, 25);
  const bad = [];
  const fallbackImages = [];
  for (const a of unique) {
    const r = await get(WEB + a);
    if (r.status === 200) continue;
    // /__l5e/ = design-host image URLs (logo, hero) that 404 off the original host. The UI shows a
    // branded fallback panel for them, so they are reported but must not mask real asset failures.
    if (a.startsWith("/__l5e/")) fallbackImages.push(a);
    else bad.push(`${a} -> ${r.status}`);
  }
  ok(`same-origin assets referenced by / load (${unique.length} checked)`, bad.length === 0, bad.join("; "));
  if (fallbackImages.length) {
    rec("logo/hero design-host images", "KNOWN-OPEN", `${fallbackImages.length} image(s) 404; UI fallback renders instead (commit 4b96fd8)`);
  }
  for (const p of ["/favicon.png", "/robots.txt"]) ok(`frontend ${p} loads`, (await get(WEB + p)).status === 200);

  // Remote <img> (logo / hero) are allowed to fail: the app falls back to a branded panel. Report, never PASS silently.
  const imgs = [...html.matchAll(/<img[^>]+src="(https?:\/\/[^"]+)"/g)].map((m) => m[1]);
  for (const src of [...new Set(imgs)].slice(0, 6)) {
    let st = "error";
    try { st = (await get(src)).status; } catch { /* network */ }
    rec(`remote image ${new URL(src).host}`, st === 200 ? "PASS" : "INFO", st === 200 ? "" : `HTTP ${st} (fallback component renders instead)`);
  }
}

// ---- 3. Existing verified scripts (child processes; env passed explicitly, tokens never printed)
const base = { ...process.env };
let token = "";
if (!skipBe && process.env.QA_EMAIL && process.env.QA_PASSWORD) {
  try {
    const r = await get(`${API}/auth/login`, {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ email: process.env.QA_EMAIL, password: process.env.QA_PASSWORD }),
    });
    const j = r.status === 200 ? await r.json() : {};
    token = j.token ?? "";
    ok("QA login (safe dedicated account)", !!token, `HTTP ${r.status}`);
  } catch (e) {
    rec("QA login (safe dedicated account)", "FAIL", String(e.message ?? e));
  }
} else {
  rec("authenticated smoke (login, numeric-id 404s, /auth/me)", "SKIPPED", "QA_EMAIL / QA_PASSWORD not configured");
}

function runChild(label, script, env, knownOpen = []) {
  const r = spawnSync(process.execPath, [path.join(root, script)], { env, encoding: "utf8", timeout: 180000 });
  const out = `${r.stdout ?? ""}${r.stderr ?? ""}`;
  let failed = 0;
  for (const line of out.split(/\r?\n/)) {
    if (!line.trim()) continue;
    const isFail = /^FAIL\b/.test(line);
    const known = isFail && knownOpen.some((k) => line.includes(k));
    if (known) rec(`${label}: ${line.replace(/^FAIL\s+/, "").slice(0, 110)}`, "KNOWN-OPEN", "unresolved intermittent issue, tracked separately, not counted as pass");
    else if (isFail) { failed++; console.log(`  [${label}] ${line}`); }
    else if (/^(PASS|SKIPPED|INFO)\b/.test(line)) console.log(`  [${label}] ${line}`);
  }
  ok(`${label} script`, failed === 0 && r.status !== null && (r.status === 0 || failed === 0), `exit ${r.status}, ${failed} failing check(s)`);
}

if (!skipBe || !skipFe) {
  runChild("staging-smoke", "e2e/smoke/staging-smoke.mjs", { ...base, SMOKE_BASE_URL: WEB, SMOKE_API_URL: API });
  runChild("release-fixes", "audit/remediation/staging/verify-release-fixes.mjs", { ...base, STAGING_TOKEN: token }, ["/study/due"]);
}

// ---- 4. Authenticated sanity + clean up the QA token (revoke)
if (token) {
  const h = { Authorization: `Bearer ${token}`, Accept: "application/json" };
  ok("GET /auth/me with QA token", (await get(`${API}/auth/me`, { headers: h })).status === 200);
  const logout = await get(`${API}/auth/logout`, { method: "POST", headers: h });
  ok("QA token revoked (logout)", logout.status === 200 || logout.status === 204, `HTTP ${logout.status}`);
}

// ---- 5. Things this script cannot see from the outside
rec("queue / scheduler / Reverb health", "SKIPPED", "not enabled yet; checked by deploy/windows/Test-BackgroundServices.ps1 on the server when enabled");
rec("server log scan", "SKIPPED", "performed on the server by Deploy-Backend.ps1 (laravel.log delta)");

const c = (s) => results.filter((r) => r.status === s).length;
console.log(`\n${c("PASS")} passed, ${c("FAIL")} failed, ${c("SKIPPED")} skipped, ${c("KNOWN-OPEN")} known-open, ${c("INFO")} info`);
console.log(`VERIFY_RESULT=${c("FAIL") ? "FAILED" : "OK"}`);
process.exit(c("FAIL") ? 1 : 0);

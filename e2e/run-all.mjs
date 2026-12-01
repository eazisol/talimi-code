#!/usr/bin/env node
/**
 * One-command full-suite runner (batch 5, Agent G).
 *
 *   node e2e/run-all.mjs [--backend <dir>] [--db-source <file>] [--only a,b] [--phases base,legacy,fake]
 *                        [--api-port N] [--fe-port N] [--stub-port N] [--keep] [--list] [-- <extra playwright args>]
 *
 * What it does (everything is torn down by PID at the end, also on Ctrl-C or a crash):
 *   1. copies the backend's SQLite DB to a scratch file and points the API at it with DB_DATABASE
 *      (the original database is never opened for writing; `.env` is never modified);
 *   2. starts `php artisan serve --no-reload` and Vite (private cache dir) on free ports;
 *   3. runs one Playwright process per PHASE, never two at once (one DB, one writer). Between phases
 *      ONLY the API is restarted, with the phase's process env (GEMINI_*, GOOGLE_*) and the phase's
 *      stub servers running;
 *   4. prints a combined passed / failed / skipped summary and exits non-zero on any failure.
 *
 * Phases are table driven (PHASES below). A spec is assigned to a phase by, in order:
 *   - a header comment  `// e2e-phase: base | legacy | googleb5 | fake`  (use this for new stub-driven specs),
 *   - content: `flow-stubs` / `E2E_STUBS`            -> fake   (fake-gemini 849x + fake-google)
 *              `AI_STUB` / `GOOGLE_STUB_URL` / ai-stub -> legacy (ai-stub + google-stub-f)
 *   - everything else                                -> base   (no stubs, .env AI/Google keys blank)
 * Spec files can be given with --only (comma separated substrings of the file name).
 */
import { spawn, spawnSync } from "node:child_process";
import crypto from "node:crypto";
import fs from "node:fs";
import net from "node:net";
import os from "node:os";
import path from "node:path";
import process from "node:process";
import { fileURLToPath } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..");
const frontendDir = path.join(root, "frontend");
const isWin = process.platform === "win32";

// ---------------------------------------------------------------- arguments
const rawArgs = process.argv.slice(2);
const dd = rawArgs.indexOf("--");
const extraPw = dd >= 0 ? rawArgs.slice(dd + 1) : [];
const argv = dd >= 0 ? rawArgs.slice(0, dd) : rawArgs;
function opt(name, fallback) {
  const i = argv.indexOf(name);
  if (i >= 0 && argv[i + 1] !== undefined) return argv[i + 1];
  const eq = argv.find((a) => a.startsWith(`${name}=`));
  return eq ? eq.slice(name.length + 1) : fallback;
}
const flag = (name) => argv.includes(name);

const backendDir = path.resolve(
  opt("--backend", process.env.E2E_BACKEND_DIR ?? path.join(root, "backend")),
);
const dbSource = path.resolve(
  opt("--db-source", path.join(backendDir, "database", "database.sqlite")),
);
const only = (opt("--only", "") || "")
  .split(",")
  .map((s) => s.trim())
  .filter(Boolean);
const phaseFilter = (opt("--phases", "") || "")
  .split(",")
  .map((s) => s.trim())
  .filter(Boolean);
const keep = flag("--keep");
const listOnly = flag("--list");
const cacheSuffix = opt("--cache-suffix", process.env.E2E_RUNALL_SUFFIX ?? "runall");
const php = process.env.E2E_PHP ?? "php";
const integrationsKey = crypto.randomBytes(32).toString("base64");

// ------------------------------------------------------------------- phases
/**
 * stubs: which stub servers the phase needs; backendEnv(ctx) builds the API's process env.
 * ctx = { api, ports: { gemini, google, aiStub, googleF, googleB5 } }.
 */
const PHASES = [
  {
    id: "base",
    title: "no stubs (AI and Google keys blank, as in .env)",
    stubs: [],
    clearEnvPrefixes: ["GEMINI_", "OPENAI_", "GOOGLE_"],
    backendEnv: () => ({}),
    specEnv: () => ({}),
  },
  {
    id: "legacy",
    title: "ai-stub (Gemini generateContent) + google-stub-f (batch 4 B/F specs)",
    stubs: ["aiStub", "googleF"],
    backendEnv: ({ api, ports }) => ({
      GEMINI_API_KEY: "stub-key",
      GEMINI_BASE_URL: `http://127.0.0.1:${ports.aiStub}`,
      GEMINI_FILE_POLL_SECONDS: "0",
      GOOGLE_CLIENT_ID: "stub-client",
      GOOGLE_CLIENT_SECRET: "stub-secret",
      GOOGLE_REDIRECT_URI: `${api}/api/v1/auth/google/callback`,
      GOOGLE_API_BASE: `http://127.0.0.1:${ports.googleF}`,
      GOOGLE_OAUTH_AUTH_URL: `http://127.0.0.1:${ports.googleF}/o/oauth2/v2/auth`,
      GOOGLE_OAUTH_TOKEN_URL: `http://127.0.0.1:${ports.googleF}/token`,
      GOOGLE_OAUTH_REVOKE_URL: `http://127.0.0.1:${ports.googleF}/revoke`,
    }),
    specEnv: ({ ports }) => ({ GOOGLE_STUB_URL: `http://127.0.0.1:${ports.googleF}` }),
  },
  {
    id: "googleb5",
    title: "google-stub-b5 (batch 5 D specs: Google sign-in, Drive, calendar mirror)",
    stubs: ["googleB5"],
    clearEnvPrefixes: ["GEMINI_", "OPENAI_", "GOOGLE_"],
    backendEnv: ({ api, ports }) => ({
      // The booking -> calendar mirror runs as a queued job; this phase starts no queue worker, so
      // run jobs inline (production uses the database queue plus the Forge worker).
      QUEUE_CONNECTION: "sync",
      GOOGLE_CLIENT_ID: "stub-client",
      GOOGLE_CLIENT_SECRET: "stub-secret",
      GOOGLE_REDIRECT_URI: `${api}/api/v1/auth/google/callback`,
      GOOGLE_API_BASE: `http://127.0.0.1:${ports.googleB5}`,
      GOOGLE_OAUTH_AUTH_URL: `http://127.0.0.1:${ports.googleB5}/o/oauth2/v2/auth`,
      GOOGLE_OAUTH_TOKEN_URL: `http://127.0.0.1:${ports.googleB5}/token`,
      GOOGLE_OAUTH_REVOKE_URL: `http://127.0.0.1:${ports.googleB5}/revoke`,
    }),
    specEnv: ({ ports }) => ({ GOOGLE_STUB_URL: `http://127.0.0.1:${ports.googleB5}` }),
  },
  {
    id: "fake",
    title: "fake-gemini + fake-google (flow-* specs, E2E_STUBS=1)",
    stubs: ["gemini", "google"],
    backendEnv: ({ api, ports }) => ({
      GEMINI_API_KEY: "stub",
      GEMINI_BASE_URL: `http://127.0.0.1:${ports.gemini}`,
      GEMINI_FILE_POLL_SECONDS: "0",
      GOOGLE_CLIENT_ID: "stub-client",
      GOOGLE_CLIENT_SECRET: "stub-secret",
      GOOGLE_REDIRECT_URI: `${api}/api/v1/auth/google/callback`,
      GOOGLE_API_BASE: `http://127.0.0.1:${ports.google}`,
      // WhatsApp module on, with throwaway credentials: no Green API call is ever made (the specs post
      // webhooks themselves and the queue worker never syncs against the real service).
      WHATSAPP_INTEGRATION_ENABLED: "true",
      GREEN_API_ID_INSTANCE: "1100000000",
      GREEN_API_TOKEN: "e2e-not-a-real-token",
      GREEN_API_WEBHOOK_SECRET: "e2e-webhook-token",
      GOOGLE_OAUTH_TOKEN_URL: `http://127.0.0.1:${ports.google}/token`,
      GOOGLE_OAUTH_REVOKE_URL: `http://127.0.0.1:${ports.google}/revoke`,
      GOOGLE_OAUTH_AUTH_URL: `http://127.0.0.1:${ports.google}/o/oauth2/v2/auth`,
    }),
    specEnv: ({ ports }) => ({
      E2E_STUBS: "1",
      E2E_GEMINI_PORT: String(ports.gemini),
      E2E_GOOGLE_PORT: String(ports.google),
    }),
  },
];

const STUB_DEFS = {
  aiStub: {
    file: path.join(here, "support", "ai-stub.mjs"),
    args: () => [],
    env: (p) => ({ AI_STUB_PORT: String(p) }),
    health: "/__requests",
  },
  googleF: {
    file: path.join(here, "support", "stubs", "google-stub-f.mjs"),
    args: (p) => [String(p)],
    env: () => ({}),
    health: "/__state",
  },
  googleB5: {
    file: path.join(here, "support", "stubs", "google-stub-b5.mjs"),
    args: (p) => [String(p)],
    env: () => ({}),
    health: "/__state",
  },
  gemini: {
    file: path.join(here, "support", "stubs", "fake-gemini.mjs"),
    args: (p) => ["--port", String(p)],
    env: () => ({}),
    health: "/__health",
  },
  google: {
    file: path.join(here, "support", "stubs", "fake-google.mjs"),
    args: (p) => ["--port", String(p)],
    env: () => ({}),
    health: "/__health",
  },
};

function phaseOfSpec(file) {
  const text = fs.readFileSync(file, "utf8");
  const header = /^\s*\/\/\s*e2e-phase:\s*(\w+)/m.exec(text.slice(0, 2000));
  if (header && PHASES.some((p) => p.id === header[1])) return header[1];
  if (/flow-stubs|E2E_STUBS/.test(text)) return "fake";
  if (/AI_STUB|GOOGLE_STUB_URL|ai-stub/.test(text)) return "legacy";
  return "base";
}

const specsDir = path.join(here, "specs");
const allSpecs = fs
  .readdirSync(specsDir)
  .filter((f) => /\.spec\.[cm]?[jt]s$/.test(f))
  .filter((f) => only.length === 0 || only.some((o) => f.includes(o)))
  .sort();
const plan = PHASES.filter((p) => phaseFilter.length === 0 || phaseFilter.includes(p.id)).map(
  (p) => ({
    ...p,
    specs: allSpecs.filter((f) => phaseOfSpec(path.join(specsDir, f)) === p.id),
  }),
);

if (listOnly) {
  for (const p of plan) console.log(`${p.id} (${p.specs.length}): ${p.specs.join(" ")}`);
  process.exit(0);
}
if (plan.every((p) => p.specs.length === 0)) {
  console.error("No specs selected.");
  process.exit(2);
}

// ----------------------------------------------------------------- helpers
const children = new Map(); // name -> ChildProcess
let scratch = "";

function killTree(child) {
  if (!child || child.pid === undefined || child.exitCode !== null) return;
  if (isWin) spawnSync("taskkill", ["/PID", String(child.pid), "/T", "/F"], { stdio: "ignore" });
  else {
    try {
      process.kill(-child.pid, "SIGKILL");
    } catch {
      try {
        child.kill("SIGKILL");
      } catch {
        /* gone */
      }
    }
  }
}
function stop(name) {
  const c = children.get(name);
  if (c) killTree(c);
  children.delete(name);
}
function stopAll() {
  for (const name of [...children.keys()]) stop(name);
}
let cleaned = false;
function cleanup() {
  if (cleaned) return;
  cleaned = true;
  stopAll();
  if (scratch && !keep) {
    try {
      fs.rmSync(scratch, { recursive: true, force: true });
    } catch {
      /* best effort */
    }
  }
}
process.on("exit", cleanup);
for (const sig of ["SIGINT", "SIGTERM", "SIGBREAK"])
  process.on(sig, () => {
    cleanup();
    process.exit(130);
  });
process.on("uncaughtException", (e) => {
  console.error(e);
  cleanup();
  process.exit(1);
});

function listenable(port, host) {
  return new Promise((resolve) => {
    const s = net.createServer();
    s.once("error", (e) => resolve(e.code === "EADDRNOTAVAIL" || e.code === "EAFNOSUPPORT"));
    s.listen(port, host, () => s.close(() => resolve(true)));
  });
}
const taken = new Set();
function accepting(port) {
  return new Promise((resolve) => {
    const s = net.connect({ port, host: "127.0.0.1" });
    s.once("connect", () => {
      s.destroy();
      resolve(true);
    });
    s.once("error", () => resolve(false));
  });
}
async function freePort(start) {
  for (let p = start; p < start + 200; p += 1) {
    if (taken.has(p)) continue;
    if (await accepting(p)) continue; // something (maybe another run) already answers there
    if (
      (await listenable(p, "127.0.0.1")) &&
      (await listenable(p, "::1")) &&
      (await listenable(p, "0.0.0.0"))
    ) {
      taken.add(p);
      return p;
    }
  }
  throw new Error(`no free port from ${start}`);
}

async function waitFor(url, label, accept, ms = 120_000, proc) {
  const end = Date.now() + ms;
  while (Date.now() < end) {
    if (proc && proc.exitCode !== null)
      throw new Error(`${label} exited early (code ${proc.exitCode})`);
    try {
      const res = await fetch(url, { headers: { Accept: accept } });
      if (res.ok) return;
    } catch {
      /* not yet */
    }
    await new Promise((r) => setTimeout(r, 400));
  }
  throw new Error(`${label} did not answer at ${url} within ${ms / 1000}s`);
}

/** The answering server must be OUR child (a stray process on the port would otherwise be used). */
async function aliveCheck(proc, label) {
  await new Promise((r) => setTimeout(r, 800));
  if (proc.exitCode !== null)
    throw new Error(`${label} child exited (port taken by another process?)`);
}

function start(name, cmd, args, { cwd, env, logName }) {
  const out = fs.openSync(path.join(scratch, `${logName ?? name}.log`), "a");
  const child = spawn(cmd, args, {
    cwd,
    env,
    stdio: ["ignore", out, out],
    windowsHide: true,
    detached: !isWin,
  });
  children.set(name, child);
  child.on("exit", () => fs.closeSync(out));
  return child;
}

// -------------------------------------------------------------------- main
if (!fs.existsSync(path.join(backendDir, "artisan"))) {
  console.error(`artisan not found in ${backendDir}`);
  process.exit(2);
}
if (!fs.existsSync(dbSource)) {
  console.error(`database not found: ${dbSource}`);
  process.exit(2);
}

scratch = fs.mkdtempSync(path.join(os.tmpdir(), "talimi-runall-"));
const dbCopy = path.join(scratch, "database.sqlite");
fs.copyFileSync(dbSource, dbCopy);
for (const ext of ["-wal", "-shm"])
  if (fs.existsSync(dbSource + ext)) fs.copyFileSync(dbSource + ext, dbCopy + ext);

const apiPort = await freePort(Number(opt("--api-port", 8300)));
const fePort = await freePort(Number(opt("--fe-port", 8380)));
const stubBase = Number(opt("--stub-port", 8490));
const ports = {
  aiStub: await freePort(stubBase),
  googleF: await freePort(stubBase + 1),
  gemini: await freePort(stubBase + 2),
  google: await freePort(stubBase + 3),
  googleB5: await freePort(stubBase + 4),
};
// Opt-in (E2E_REVERB=1): a REAL Laravel Reverb server for the WebSocket delivery test (dec1-reverb spec). Off by default:
// the rest of the suite runs with BROADCAST_CONNECTION=log because a missing socket makes sends slow.
const useReverb = process.env.E2E_REVERB === "1";
const reverbPort = useReverb ? await freePort(8581) : 0;
const reverb = useReverb
  ? { id: "e2e" + crypto.randomBytes(3).toString("hex"), key: crypto.randomBytes(8).toString("hex"), secret: crypto.randomBytes(16).toString("hex") }
  : null;
const api = `http://127.0.0.1:${apiPort}`;
const apiUrl = `${api}/api/v1`;
const baseUrl = `http://localhost:${fePort}`;
const mailLog = path.join(backendDir, "storage", "logs", "laravel.log");

console.log(`[run-all] backend=${backendDir}`);
console.log(`[run-all] scratch DB=${dbCopy} (copy of ${dbSource})`);
console.log(
  `[run-all] api=${api} frontend=${baseUrl} stubs=${JSON.stringify(ports)} logs=${scratch}`,
);

const baseEnv = { ...process.env };
function backendProcessEnv(phase) {
  const env = { ...baseEnv };
  for (const key of Object.keys(env)) {
    if ((phase.clearEnvPrefixes ?? []).some((pre) => key.startsWith(pre))) delete env[key];
  }
  return {
    ...env,
    DB_CONNECTION: "sqlite",
    DB_DATABASE: dbCopy,
    APP_URL: api,
    FRONTEND_URL: baseUrl,
    MAIL_MAILER: "log",
    // Dedicated key for the encrypted integration-credential store (Admin > Integrations). Random per run,
    // never reused anywhere else: the disposable database it protects disappears with the run.
    INTEGRATIONS_ENCRYPTION_KEYS: `v1:base64:${integrationsKey}`,
    INTEGRATIONS_ENCRYPTION_CURRENT: "v1",
    // Payments are out of scope (#64): the harness always runs them OFF (the production default), even when
    // a developer's local .env enables the fake provider. This is what lets the "payments unavailable" (503)
    // checkout specs run instead of skipping themselves.
    PAYMENTS_FAKE: "false",
    // The harness runs no Reverb server. With BROADCAST_CONNECTION=reverb (the local .env) every send
    // waits ~6 s for the unreachable socket, which makes timing-based specs (message rate limit) flaky.
    BROADCAST_CONNECTION: useReverb ? "reverb" : "log",
    ...(useReverb
      ? {
          REVERB_APP_ID: reverb.id, REVERB_APP_KEY: reverb.key, REVERB_APP_SECRET: reverb.secret,
          REVERB_HOST: "127.0.0.1", REVERB_PORT: String(reverbPort), REVERB_SCHEME: "http",
          REVERB_SERVER_HOST: "127.0.0.1", REVERB_SERVER_PORT: String(reverbPort),
        }
      : {}),
    // `php artisan serve` is single-threaded on Windows: the 20 s message long-poll would block every
    // other request, so tests use a 1 s hold (production default stays 20).
    MESSAGING_POLL_TIMEOUT: process.env.MESSAGING_POLL_TIMEOUT ?? "1",
    ...phase.backendEnv({ api, ports }),
  };
}

async function startApi(phase) {
  const env = backendProcessEnv(phase);
  const proc = start(
    "api",
    php,
    ["artisan", "serve", "--no-reload", "--host=127.0.0.1", `--port=${apiPort}`],
    {
      cwd: backendDir,
      env,
      logName: `api-${phase.id}`,
    },
  );
  await waitFor(`${apiUrl}/plans`, "API", "application/json", 60_000, proc);
  await aliveCheck(proc, "API");
  return env;
}

async function startReverb(phase) {
  const proc = start("reverb", php, ["artisan", "reverb:start", "--host=127.0.0.1", `--port=${reverbPort}`], {
    cwd: backendDir,
    env: backendProcessEnv(phase),
    logName: "reverb",
  });
  // the server answers its health route once it listens
  await waitFor(`http://127.0.0.1:${reverbPort}/up`, "Reverb", "*/*", 30_000, proc).catch(async () => {
    await new Promise((r) => setTimeout(r, 2500));
  });
  await aliveCheck(proc, "Reverb");
}

async function startVite() {
  const proc = start(
    "vite",
    process.execPath,
    [
      path.join(frontendDir, "node_modules", "vite", "bin", "vite.js"),
      "dev",
      "--config",
      path.join(here, "vite.e2e.config.ts"),
      "--port",
      String(fePort),
      "--strictPort",
    ],
    {
      cwd: frontendDir,
      env: {
        ...process.env,
        VITE_API_BASE_URL: apiUrl,
        ...(useReverb
          ? { VITE_REVERB_APP_KEY: reverb.key, VITE_REVERB_HOST: "127.0.0.1", VITE_REVERB_PORT: String(reverbPort), VITE_REVERB_SCHEME: "http" }
          : {}),
        E2E_VITE_CACHE_DIR: path.join(os.tmpdir(), `talimi-e2e-vite-cache-${cacheSuffix}`),
      },
    },
  );
  await waitFor(`${baseUrl}/login`, "Vite", "text/html", 180_000, proc);
  await aliveCheck(proc, "Vite");
}

async function startStubs(phase) {
  for (const key of phase.stubs) {
    const def = STUB_DEFS[key];
    const port = ports[key];
    const proc = start(`stub-${key}`, process.execPath, [def.file, ...def.args(port)], {
      cwd: root,
      env: { ...process.env, ...def.env(port) },
    });
    await waitFor(
      `http://127.0.0.1:${port}${def.health}`,
      `stub ${key}`,
      "application/json",
      15_000,
      proc,
    );
  }
}

function summarise(jsonFile) {
  const r = { passed: 0, failed: 0, flaky: 0, skipped: 0, failures: [], files: {}, missing: false };
  if (!fs.existsSync(jsonFile)) return { ...r, missing: true };
  const data = JSON.parse(fs.readFileSync(jsonFile, "utf8"));
  const walk = (suite, trail) => {
    for (const s of suite.suites ?? []) walk(s, [...trail, s.title].filter(Boolean));
    for (const spec of suite.specs ?? []) {
      for (const t of spec.tests ?? []) {
        const name = `${trail.join(" > ")} > ${spec.title}`;
        const f = (r.files[currentFile] ??= { passed: 0, failed: 0, skipped: 0, ms: 0 });
        f.ms += (t.results ?? []).reduce((sum, x) => sum + (x.duration ?? 0), 0);
        if (t.status === "expected") f.passed += 1;
        else if (t.status === "skipped") f.skipped += 1;
        else if (t.status === "flaky") f.passed += 1;
        else f.failed += 1;
        if (t.status === "expected") r.passed += 1;
        else if (t.status === "skipped") r.skipped += 1;
        else if (t.status === "flaky") {
          r.flaky += 1;
          r.passed += 1;
        } else {
          r.failed += 1;
          r.failures.push(name);
        }
      }
    }
  };
  let currentFile = "";
  for (const s of data.suites ?? []) {
    currentFile = s.file ?? s.title;
    walk(s, [s.title].filter(Boolean));
  }
  return r;
}

const results = [];
const t0 = Date.now();
let fatal = null;
try {
  await startApi(plan.find((p) => p.specs.length) ?? plan[0]);
  if (useReverb) await startReverb(plan.find((p) => p.specs.length) ?? plan[0]);
  await startVite();
  let first = true;
  for (const phase of plan) {
    if (phase.specs.length === 0) continue;
    const started = Date.now();
    console.log(
      `\n[run-all] ===== PHASE ${phase.id}: ${phase.title} (${phase.specs.length} spec files) =====`,
    );
    // Only the API is restarted between phases (the first start already used the first phase's env).
    if (!first) {
      stop("api");
      await startApi(phase);
    }
    first = false;
    await startStubs(phase);

    const jsonFile = path.join(scratch, `results-${phase.id}.json`);
    const filters = phase.specs.map(
      (f) => `specs[\\\\/]${f.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}$`,
    );
    const pwEnv = {
      ...process.env,
      E2E_BASE_URL: baseUrl,
      E2E_API_URL: apiUrl,
      E2E_MAIL_LOG: mailLog,
      E2E_BACKEND_DIR: backendDir,
      DB_DATABASE: dbCopy,
      DB_CONNECTION: "sqlite",
      PLAYWRIGHT_JSON_OUTPUT_NAME: jsonFile,
      ...phase.specEnv({ ports }),
    };
    delete pwEnv.E2E_STUBS;
    Object.assign(pwEnv, phase.specEnv({ ports }));
    const res = spawnSync(
      process.execPath,
      [path.join(here, "run.mjs"), "--reporter=list,json", ...extraPw, ...filters],
      { cwd: root, env: pwEnv, stdio: "inherit" },
    );
    const sum = summarise(jsonFile);
    results.push({
      phase: phase.id,
      exit: res.status,
      seconds: Math.round((Date.now() - started) / 1000),
      ...sum,
    });
    for (const key of phase.stubs) stop(`stub-${key}`);
  }
} catch (error) {
  fatal = error;
  console.error(`[run-all] FATAL: ${error instanceof Error ? error.message : error}`);
}

stopAll();

// ----------------------------------------------------------------- summary
console.log("\n[run-all] ================= SUMMARY =================");
let total = { passed: 0, failed: 0, flaky: 0, skipped: 0 };
let bad = fatal !== null;
for (const r of results) {
  console.log(
    `phase ${r.phase.padEnd(7)} passed ${String(r.passed).padStart(4)}  failed ${String(r.failed).padStart(3)}  skipped ${String(r.skipped).padStart(3)}  flaky ${r.flaky}  ${r.seconds}s  (exit ${r.exit}${r.missing ? ", no JSON report" : ""})`,
  );
  for (const [file, f] of Object.entries(r.files)) {
    console.log(
      `    ${file.padEnd(34)} passed ${String(f.passed).padStart(3)} failed ${f.failed} skipped ${String(f.skipped).padStart(2)}  ${(f.ms / 1000).toFixed(0)}s`,
    );
  }
  for (const f of r.failures) console.log(`    FAILED: ${f}`);
  for (const k of Object.keys(total)) total[k] += r[k];
  if (r.failed > 0 || r.missing || (r.exit ?? 1) !== 0) bad = true;
}
console.log(
  `TOTAL        passed ${total.passed}  failed ${total.failed}  skipped ${total.skipped}  flaky ${total.flaky}  in ${((Date.now() - t0) / 60000).toFixed(1)} min`,
);
console.log(
  `[run-all] logs and per-phase JSON: ${scratch}${keep ? " (kept)" : " (deleted; use --keep)"}`,
);
cleanup();
process.exit(bad ? 1 : 0);

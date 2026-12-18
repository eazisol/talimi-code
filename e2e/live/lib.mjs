// Live acceptance helpers (staging). API-driven; nothing here deletes or edits existing client data, touches the server, CPA or
// production. QA accounts are created through the app's own public sign-up and kept OUTSIDE the repository.
import { existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

export const API = process.env.LIVE_API ?? "https://api-staging.talimi.co/api/v1";
export const WEB = process.env.LIVE_WEB ?? "https://staging.talimi.co";
const here = path.dirname(fileURLToPath(import.meta.url));

/**
 * The authorised QA mailbox for the live e-mail checks, from the environment (never hard-coded):
 *   LIVE_QA_MAILBOX=name@example.com   -> plus-addressing is used: name+<tag>@example.com
 * Without it a non-routable address is used, so no real mailbox is ever contacted and e-mail dependent checks stay BLOCKED.
 */
export const QA_MAILBOX = process.env.LIVE_QA_MAILBOX ?? "";
export function qaMail(tag) {
  const m = /^([^@+\s]+)(?:\+[^@\s]*)?@([^@\s]+)$/.exec(QA_MAILBOX);
  return m ? `${m[1]}+${tag}@${m[2]}` : `qa+${tag}@example.invalid`;
}
export const OUT = process.env.LIVE_OUT ? path.resolve(process.env.LIVE_OUT) : path.resolve(here, "..", "..", "audit", "remediation", "live-acceptance-2026-11-27");
export const WORK = process.env.LIVE_WORK ?? path.join(here, ".work"); // generated media + QA account file (gitignored)
mkdirSync(OUT, { recursive: true });
mkdirSync(WORK, { recursive: true });

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** One HTTP call. Never throws on HTTP errors; returns {status, json, text, headers, ms}. */
export async function call(method, p, { token, body, form, headers = {}, raw = false, timeout = 60000 } = {}) {
  const h = { Accept: "application/json", ...headers };
  if (token) h.Authorization = `Bearer ${token}`;
  let payload;
  if (form) payload = form;
  else if (body !== undefined) {
    h["Content-Type"] = "application/json";
    payload = JSON.stringify(body);
  }
  const t0 = Date.now();
  let res;
  for (let attempt = 0; attempt < 4; attempt++) {
    res = await fetch(p.startsWith("http") ? p : `${API}${p}`, { method, headers: h, body: payload, signal: AbortSignal.timeout(timeout) });
    if (res.status !== 429) break;
    const wait = Math.min(65, Number(res.headers.get("retry-after") ?? 20)) * 1000;
    await sleep(wait + 500); // honour the server's rate limit; it is behaviour under test, never a failure by itself
  }
  const ms = Date.now() - t0;
  if (raw) return { status: res.status, buf: Buffer.from(await res.arrayBuffer()), headers: res.headers, ms };
  const text = await res.text();
  let json = null;
  try {
    json = text ? JSON.parse(text) : null;
  } catch {
    /* not json */
  }
  return { status: res.status, json, text, headers: res.headers, ms };
}
export const get = (p, o) => call("GET", p, o);
export const post = (p, body, o = {}) => call("POST", p, { ...o, body });
export const put = (p, body, o = {}) => call("PUT", p, { ...o, body });
export const patch = (p, body, o = {}) => call("PATCH", p, { ...o, body });
export const del = (p, o) => call("DELETE", p, o);

// ----------------------------------------------------------------------------------------------- results
const resultsFile = path.join(OUT, "results.json");
export const results = existsSync(resultsFile) ? JSON.parse(readFileSync(resultsFile, "utf8")) : {};
/** status: PASS | FAIL | PARTIAL | BLOCKED. A test must record evidence (what was observed), never an assumption. */
export function rec(id, area, title, status, evidence, extra = {}) {
  results[id] = { id, area, title, status, evidence: String(evidence).slice(0, 1200), at: new Date().toISOString(), ...extra };
  // merge with what other suites wrote meanwhile (suites may run in parallel): never overwrite their entries with an old snapshot
  let onDisk = {};
  try { onDisk = JSON.parse(readFileSync(resultsFile, "utf8")); } catch { /* first write */ }
  writeFileSync(resultsFile, JSON.stringify({ ...onDisk, [id]: results[id] }, null, 2));
  console.log(`${status.padEnd(7)} ${id.padEnd(8)} ${title}  ${String(evidence).slice(0, 160).replace(/\s+/g, " ")}`);
}
/** Runs fn and records PASS/FAIL from a thrown assertion; fn may return a string (evidence) or {status, evidence}. */
export async function test(id, area, title, fn) {
  try {
    const r = await fn();
    if (r && typeof r === "object") rec(id, area, title, r.status ?? "PASS", r.evidence ?? "");
    else rec(id, area, title, "PASS", r ?? "ok");
  } catch (e) {
    rec(id, area, title, "FAIL", `${e.message}`.slice(0, 900));
  }
}
export function expect(cond, msg) {
  if (!cond) throw new Error(msg);
}

// ----------------------------------------------------------------------------------------------- QA accounts
const acctFile = path.join(WORK, "qa-accounts.json");
export const accounts = existsSync(acctFile) ? JSON.parse(readFileSync(acctFile, "utf8")) : {};
export const saveAccounts = () => writeFileSync(acctFile, JSON.stringify(accounts, null, 2));

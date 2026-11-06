import { spawn, type ChildProcess } from "node:child_process";
import path from "node:path";
import process from "node:process";
import { fileURLToPath } from "node:url";

/**
 * Starts / reuses the local stub servers from a spec. The BACKEND must be started with the
 * matching env (see e2e/support/stubs/README.md); these helpers only run the stubs and give
 * specs the control surface (/__control, /__requests, /__reset, /__events, /__seed).
 */

const here = path.dirname(fileURLToPath(import.meta.url));

export const GEMINI_PORT = Number(process.env.E2E_GEMINI_PORT ?? 8497);
export const GOOGLE_PORT = Number(process.env.E2E_GOOGLE_PORT ?? 8498);

export type StubName = "gemini" | "google";

const children = new Map<StubName, ChildProcess>();

export function stubUrl(name: StubName) {
  return `http://127.0.0.1:${name === "gemini" ? GEMINI_PORT : GOOGLE_PORT}`;
}

async function healthy(name: StubName) {
  try {
    const res = await fetch(`${stubUrl(name)}/__health`);
    return res.ok;
  } catch {
    return false;
  }
}

/** Starts the stub unless one already answers on its port (then it is reused and not stopped). */
export async function ensureStub(name: StubName) {
  if (await healthy(name)) return;
  const port = name === "gemini" ? GEMINI_PORT : GOOGLE_PORT;
  const child = spawn(
    process.execPath,
    [path.join(here, "stubs", `fake-${name}.mjs`), "--port", String(port)],
    { stdio: "ignore" },
  );
  children.set(name, child);
  for (let i = 0; i < 50; i += 1) {
    if (await healthy(name)) return;
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error(`stub ${name} did not start on :${port}`);
}

/** Stops only stubs this process started. */
export function stopStubs() {
  for (const child of children.values()) child.kill();
  children.clear();
}

export async function stubControl(name: StubName, body: Record<string, unknown>) {
  const res = await fetch(`${stubUrl(name)}/__control`, {
    method: "POST",
    headers: { "content-type": "application/json" },
    body: JSON.stringify(body),
  });
  return res.json();
}

export async function stubReset(name: StubName) {
  await fetch(`${stubUrl(name)}/__reset`, { method: "POST" });
}

export async function stubRequests(name: StubName): Promise<Array<Record<string, unknown>>> {
  const res = await fetch(`${stubUrl(name)}/__requests`);
  return (await res.json()).data;
}

/** Env for backend child processes (queue worker) so they talk to the stubs. */
export function stubBackendEnv() {
  return {
    GEMINI_API_KEY: "stub",
    GEMINI_BASE_URL: stubUrl("gemini"),
    GEMINI_FILE_POLL_SECONDS: "0",
    GOOGLE_API_BASE: stubUrl("google"),
    GOOGLE_OAUTH_TOKEN_URL: `${stubUrl("google")}/token`,
    GOOGLE_OAUTH_REVOKE_URL: `${stubUrl("google")}/revoke`,
    GOOGLE_OAUTH_AUTH_URL: `${stubUrl("google")}/o/oauth2/v2/auth`,
  };
}

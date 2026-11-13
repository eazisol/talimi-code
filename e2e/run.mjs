#!/usr/bin/env node
/**
 * Runs the Playwright CLI without adding Playwright to package.json.
 *
 *   node e2e/run.mjs                 # = playwright test --config e2e/playwright.config.mjs
 *   node e2e/run.mjs --grep checkout # extra args are passed through to `playwright test`
 *
 * Playwright is located from (first match wins):
 *   1. E2E_PLAYWRIGHT_DIR  - a directory containing Playwright's package.json + cli.js
 *   2. a normal install    - frontend/node_modules/playwright or @playwright/test
 *   3. the offline npx cache under %LOCALAPPDATA%/npm-cache/_npx (or ~/.npm/_npx)
 * Browsers are never downloaded; they must already be in the ms-playwright cache.
 */
import { spawnSync } from "node:child_process";
import { existsSync, readdirSync } from "node:fs";
import { createRequire } from "node:module";
import os from "node:os";
import path from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..");
const frontendDir = path.join(root, "frontend");

function findPlaywrightDir() {
  const fromEnv = process.env.E2E_PLAYWRIGHT_DIR;
  if (fromEnv && existsSync(path.join(fromEnv, "cli.js"))) return fromEnv;

  const require = createRequire(path.join(frontendDir, "package.json"));
  for (const name of ["playwright/package.json", "@playwright/test/package.json"]) {
    try {
      const dir = path.dirname(require.resolve(name));
      const cli = existsSync(path.join(dir, "cli.js"))
        ? dir
        : path.join(dir, "..", "..", "playwright");
      if (existsSync(path.join(cli, "cli.js"))) return cli;
    } catch {
      // not installed this way
    }
  }

  const caches = [
    process.env.LOCALAPPDATA && path.join(process.env.LOCALAPPDATA, "npm-cache", "_npx"),
    path.join(os.homedir(), ".npm", "_npx"),
  ].filter(Boolean);
  for (const cache of caches) {
    if (!existsSync(cache)) continue;
    for (const entry of readdirSync(cache)) {
      const dir = path.join(cache, entry, "node_modules", "playwright");
      if (existsSync(path.join(dir, "cli.js"))) return dir;
    }
  }
  return null;
}

const playwrightDir = findPlaywrightDir();
if (!playwrightDir) {
  console.error(
    "Playwright not found. Set E2E_PLAYWRIGHT_DIR to the playwright package directory.",
  );
  process.exit(1);
}

const registerUrl = pathToFileURL(path.join(here, "support", "pw-register.mjs")).href;
const env = {
  ...process.env,
  E2E_PLAYWRIGHT_DIR: playwrightDir,
  NODE_OPTIONS: `${process.env.NODE_OPTIONS ?? ""} --import ${registerUrl}`.trim(),
};

const args = process.argv.slice(2);
const hasConfig = args.some(
  (arg) => arg === "--config" || arg.startsWith("--config=") || arg === "-c",
);
const result = spawnSync(
  process.execPath,
  [
    path.join(playwrightDir, "cli.js"),
    "test",
    ...(hasConfig ? [] : ["--config", path.join("e2e", "playwright.config.mjs")]),
    ...args,
  ],
  { cwd: root, env, stdio: "inherit" },
);
process.exit(result.status ?? 1);

// Talimi browser regression suite. See e2e/README.md for servers, ports and env vars.
import { defineConfig } from "@playwright/test";

const baseURL = (process.env.E2E_BASE_URL ?? "http://localhost:8380").replace(/\/+$/, "");

export default defineConfig({
  testDir: "./specs",
  outputDir: process.env.E2E_OUTPUT_DIR ?? "./artifacts/test-results", // a second run sets its own folder so two runs never delete each other's traces
  globalSetup: "./support/global-setup.mjs",
  // Specs share one API (per-user rate limits, one SQLite file); run them one at a time.
  fullyParallel: false,
  workers: 1,
  retries: 0,
  // The Vite dev server compiles routes on first visit, which can take a while.
  timeout: 120_000,
  expect: { timeout: 15_000 },
  // No HTML reporter: it writes minified JS under e2e/, which `eslint e2e` would then lint
  // (flat-config ESLint does not read .gitignore). Traces open with `playwright show-trace`.
  reporter: [["list"], ["json", { outputFile: "./artifacts/results.json" }]],
  use: {
    baseURL,
    browserName: "chromium",
    headless: process.env.E2E_HEADED !== "1",
    viewport: { width: 1366, height: 900 },
    navigationTimeout: 60_000,
    actionTimeout: 20_000,
    screenshot: "only-on-failure",
    trace: "retain-on-failure",
    locale: "en-US",
  },
});

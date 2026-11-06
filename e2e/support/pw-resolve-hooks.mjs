/**
 * Node ESM resolve hook: lets specs `import { test } from "@playwright/test"` when
 * Playwright is not installed in this project (it runs from an offline npx cache).
 * If the package IS installed normally, the normal resolution wins and this is a no-op.
 * The Playwright package directory comes from E2E_PLAYWRIGHT_DIR (set by e2e/run.mjs).
 */
import { pathToFileURL } from "node:url";
import path from "node:path";

const MAPPED = new Map([
  ["@playwright/test", "test.mjs"],
  ["playwright/test", "test.mjs"],
  ["playwright", "index.mjs"],
]);

export async function resolve(specifier, context, nextResolve) {
  try {
    return await nextResolve(specifier, context);
  } catch (error) {
    const file = MAPPED.get(specifier);
    const dir = process.env.E2E_PLAYWRIGHT_DIR;
    if (!file || !dir || error?.code !== "ERR_MODULE_NOT_FOUND") throw error;
    return nextResolve(pathToFileURL(path.join(dir, file)).href, context);
  }
}

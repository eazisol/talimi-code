import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";

/**
 * The app-shell dictionary (frontend/src/lib/i18n-app.ts) imports through the `@/` alias, so it is
 * bundled in memory with esbuild (already in node_modules via Vite) and evaluated, the same way
 * i18n-parity.spec.ts and unit-frontend-lib.spec.ts load frontend modules. Browserless.
 */
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..");
const frontendDir = path.join(root, "frontend");

// eslint-disable-next-line @typescript-eslint/no-explicit-any
export type AppDictAny = any;

export async function loadAppDict(): Promise<Record<"en" | "ar" | "he", AppDictAny>> {
  const require = createRequire(path.join(frontendDir, "package.json"));
  const { build } = require("esbuild") as typeof import("esbuild");
  const result = await build({
    stdin: {
      contents:
        'import { appText } from "@/lib/i18n-app"; module.exports = { en: appText("en"), ar: appText("ar"), he: appText("he") };',
      resolveDir: path.join(frontendDir, "src"),
      loader: "ts",
    },
    bundle: true,
    write: false,
    format: "cjs",
    platform: "node",
    logLevel: "silent",
    tsconfig: path.join(frontendDir, "tsconfig.json"),
    absWorkingDir: frontendDir,
    define: { "import.meta.env.VITE_API_BASE_URL": '"http://x/api/v1"', "import.meta.env.DEV": "false" },
  });
  const module = { exports: {} as Record<"en" | "ar" | "he", AppDictAny> };
  new Function("module", "exports", "require", result.outputFiles[0].text)(
    module,
    module.exports,
    require,
  );
  return module.exports;
}

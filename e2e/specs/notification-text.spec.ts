// e2e-phase: base
import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import { expect, test } from "@playwright/test";

/**
 * Server notifications are written in English; the bell and the notifications page rebuild them in
 * the viewer's language from the notification type and the names inside the English body.
 * Browserless: the frontend module is bundled in memory with esbuild, like i18n-parity.spec.ts.
 */
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..");
const frontendDir = path.join(root, "frontend");
const requireFromFrontend = createRequire(path.join(frontendDir, "package.json"));

type Mod = {
  localizeNotificationTitle: (t: string, l: "en" | "ar" | "he") => string;
  localizeNotificationBody: (b: string | null, l: "en" | "ar" | "he") => string;
};
let mod: Mod;

test.beforeAll(async () => {
  const { build } = requireFromFrontend("esbuild") as typeof import("esbuild");
  const result = await build({
    stdin: {
      contents: 'module.exports = require("@/lib/notification-text");',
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
    jsx: "automatic",
    define: { "import.meta.env.VITE_API_BASE_URL": '"http://x/api/v1"', "import.meta.env.DEV": "false" },
  });
  const module_ = { exports: {} as Mod };
  new Function("module", "exports", "require", result.outputFiles[0].text)(
    module_,
    module_.exports,
    requireFromFrontend,
  );
  mod = module_.exports;
});

const HAS_ARABIC = /[؀-ۿ]/;
const HAS_HEBREW = /[֐-׿]/;

test("every server notification type is translated, names are kept", () => {
  const cases: Array<[string, string, string]> = [
    ["New message", "Sara Cohen sent you a message.", "Sara Cohen"],
    ["New booking request", "Ali Student requested a video session.", "Ali Student"],
    ["Booking accepted", "Dr. Omar accepted your session request.", "Dr. Omar"],
    ["Booking declined", "Dr. Omar declined your session request.", "Dr. Omar"],
    ["Session completed", "Dr. Omar marked your session as complete.", "Dr. Omar"],
    ["Session cancelled", "Ali cancelled a session.", "Ali"],
    ["Recording uploaded", "Your recording was uploaded and queued for processing.", ""],
    ["Summary ready", "Your recording has been summarized.", ""],
    ["Recording failed", "Talimi could not process this recording.", ""],
    ["New reply on your discussion", 'Noor replied to "Exam tips".', "Exam tips"],
    ["You are verified", "Your provider profile was approved — students can now find and book you.", ""],
    ["Verification needs changes", "Your provider profile was not approved: Blurry scan", "Blurry scan"],
    ["Your reply was removed", 'A moderator removed your reply "Hi" for breaking the community guidelines.', ""],
    ["Your discussion was hidden", 'A moderator hid your discussion "Hi" from the community.', ""],
    ["Your provider plan is active", "Your provider plan has been activated. Set your availability and students can start booking you.", ""],
  ];
  for (const [title, body, keep] of cases) {
    for (const [lang, script] of [["ar", HAS_ARABIC], ["he", HAS_HEBREW]] as const) {
      const t = mod.localizeNotificationTitle(title, lang);
      const b = mod.localizeNotificationBody(body, lang);
      expect(t, `${lang} title for "${title}"`).toMatch(script);
      expect(t).not.toBe(title);
      expect(b, `${lang} body for "${body}"`).toMatch(script);
      expect(b).not.toBe(body);
      if (keep) expect(b, `${lang} keeps "${keep}"`).toContain(keep);
    }
  }
});

test("English and unknown text are returned untouched", () => {
  expect(mod.localizeNotificationTitle("New message", "en")).toBe("New message");
  expect(mod.localizeNotificationBody("Sara sent you a message.", "en")).toBe("Sara sent you a message.");
  // A reminder's own title is the student's text and must never be rewritten.
  expect(mod.localizeNotificationTitle("Call the dentist", "ar")).toBe("Call the dentist");
  expect(mod.localizeNotificationBody("Something new we have never seen", "he")).toBe(
    "Something new we have never seen",
  );
});

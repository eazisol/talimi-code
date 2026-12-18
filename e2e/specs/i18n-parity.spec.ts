import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import { test, expect } from "@playwright/test";

/**
 * Browserless i18n checks (no servers needed). The typed dictionaries already stop a missing
 * key from compiling; this spec additionally guards what the type system cannot see:
 *   - key parity across en / ar / he, including array lengths,
 *   - no empty or whitespace-only values,
 *   - `{placeholder}` tokens identical in every language,
 *   - Arabic / Hebrew values that are still the English text, for the student-facing sections.
 *
 * The dictionaries are plain TypeScript with `@/` imports, so they are bundled in memory with
 * esbuild (a transitive dependency of Vite, already in node_modules) and loaded as a module.
 */

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..");
const frontendDir = path.join(root, "frontend");
const require = createRequire(path.join(frontendDir, "package.json"));

type Dict = Record<string, unknown>;
type Lang = "en" | "ar" | "he";
type Group = { name: string; en: Dict; ar: Dict; he: Dict };

async function loadGroups(): Promise<Group[]> {
  const { build } = require("esbuild") as typeof import("esbuild");
  const src = (file: string) => JSON.stringify(path.join(frontendDir, "src", file).replace(/\\/g, "/"));
  const result = await build({
    stdin: {
      contents: `
        export { appDictionaries } from ${src("lib/i18n-app.ts")};
        export { authSections } from ${src("lib/i18n/auth.ts")};
        export { marketingCoreSections } from ${src("lib/i18n/marketing-core.ts")};
        export { marketingContentSections } from ${src("lib/i18n/marketing-content.ts")};
      `,
      resolveDir: root,
      sourcefile: "i18n-entry.ts",
      loader: "ts",
    },
    bundle: true,
    write: false,
    format: "esm",
    platform: "node",
    target: "node18",
    jsx: "automatic",
    alias: { "@": path.join(frontendDir, "src") },
    define: { "import.meta.env": "{}" },
    logLevel: "silent",
  });
  const code = result.outputFiles[0].text;
  const mod = await import(
    `data:text/javascript;base64,${Buffer.from(code, "utf8").toString("base64")}`
  );
  const sections = (name: string, value: Record<Lang, Dict>): Group => ({ name, ...value });
  return [
    sections("app", mod.appDictionaries),
    sections("auth", mod.authSections),
    sections("marketing-core", mod.marketingCoreSections),
    sections("marketing-content", mod.marketingContentSections),
  ];
}

/** Flattens to `path -> string`; arrays use their index so length differences show up. */
function flatten(value: unknown, prefix = "", out = new Map<string, string>()) {
  if (typeof value === "string") {
    out.set(prefix, value);
  } else if (Array.isArray(value)) {
    value.forEach((item, index) => flatten(item, `${prefix}[${index}]`, out));
  } else if (value && typeof value === "object") {
    for (const [key, item] of Object.entries(value)) {
      flatten(item, prefix ? `${prefix}.${key}` : key, out);
    }
  }
  return out;
}

const placeholders = (text: string) => [...text.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();

/** Student-facing sections: identical-to-English values are reported for these only. */
const OUT_OF_SCOPE_SECTIONS = new Set([
  // provider / admin dashboards
  "mentor",
  "admin",
  "mentorSessions",
  "mentorStudents",
  "mentorMessages",
  "mentorReviews",
  "mentorEarnings",
  "mentorProfile",
  "mentorSettings",
  "providerStatus",
  "adminPeople",
  "adminVerification",
  "studentVerification",
  "adminActions",
  "impersonation",
  "adminOrders",
  "adminSummaries",
  "adminProcessing",
  "adminReviews",
  "adminFeedbacks",
  "supportReports",
  "adminColleges",
  "adminMajors",
  "adminBlog",
  "adminCommunity",
  "adminChatbot",
  // community / providers directory / WhatsApp placeholder
  "community",
  "communityThread",
  "providers",
  "providerProfile",
  "whatsapp",
  // marketing pages
  "featuresPage",
  "howItWorksPage",
  "aboutPage",
  "contactPage",
  "faqPage",
  "supportPage",
  "blogPage",
  "termsPage",
  "privacyPage",
]);

/** Words that are brand names or technical terms and legitimately stay Latin. */
const BRAND =
  /\b(Talimi|Google|Drive|WhatsApp|PDF|MP3|MP4|MPEG|MPGA|M4A|WAV|WEBM|MOV|PNG|JPG|AI|ID|Zoom|WebSocket|Webhook)\b/g;

/**
 * Exact `section.path` values that may equal the English text in ar/he (proper names, symbols,
 * example input). Anything not matching here or by the brand rule must be translated.
 */
const SAME_AS_ENGLISH_ALLOWED = new Set<string>([
  "signupPage.firstNamePlaceholder",
  "signupPage.lastNamePlaceholder",
  "loginPage.emailPlaceholder",
  "signupPage.emailPlaceholder",
  "forgotPasswordPage.emailPlaceholder",
  // Product names of third-party services / protocols (Admin > Integrations provider tabs).
  "integrationsAdmin.providers.gemini.name",
  "integrationsAdmin.providers.openai.name",
  "integrationsAdmin.providers.smtp.name",
  "integrationsAdmin.providers.reverb.name",
  // Product name of a third-party service.
  "googleCalendar.title",
]);

function isAllowedSame(key: string, english: string) {
  if (SAME_AS_ENGLISH_ALLOWED.has(key)) return true;
  const stripped = english.replace(/\{\w+\}/g, "").replace(BRAND, "");
  // No real word left once brands, placeholders and symbols are removed.
  return !/[A-Za-z]{2,}/.test(stripped);
}

let groups: Group[];

test.beforeAll(async () => {
  groups = await loadGroups();
});

test.describe("i18n dictionaries (en / ar / he)", () => {
  test("every group exposes the same keys in en, ar and he", () => {
    for (const group of groups) {
      const en = [...flatten(group.en).keys()].sort();
      for (const lang of ["ar", "he"] as const) {
        const other = [...flatten(group[lang]).keys()].sort();
        const missing = en.filter((key) => !other.includes(key));
        const extra = other.filter((key) => !en.includes(key));
        expect(missing, `${group.name}: keys missing in ${lang}`).toEqual([]);
        expect(extra, `${group.name}: keys only in ${lang}`).toEqual([]);
      }
    }
    expect(groups.length).toBeGreaterThan(0);
  });

  test("no empty values and the dictionaries are not trivially small", () => {
    let total = 0;
    for (const group of groups) {
      for (const lang of ["en", "ar", "he"] as const) {
        const empty = [...flatten(group[lang])].filter(([, text]) => text.trim() === "");
        expect(
          empty.map(([key]) => key),
          `${group.name}.${lang}: empty values`,
        ).toEqual([]);
        total += flatten(group[lang]).size;
      }
    }
    expect(total).toBeGreaterThan(3000);
  });

  test("placeholders match the English text in every language", () => {
    const problems: string[] = [];
    for (const group of groups) {
      const en = flatten(group.en);
      for (const lang of ["ar", "he"] as const) {
        for (const [key, text] of flatten(group[lang])) {
          const english = en.get(key);
          if (english === undefined) continue;
          // Singular forms ("...One") may spell the number out instead of using {count}.
          const singular = /One$/.test(key) && placeholders(text).length === 0;
          if (!singular && placeholders(english).join() !== placeholders(text).join()) {
            problems.push(
              `${group.name}.${lang}.${key}: ${placeholders(english)} vs ${placeholders(text)}`,
            );
          }
        }
      }
    }
    expect(problems).toEqual([]);
  });

  test("student-facing ar/he text is translated, not left as English", () => {
    const untranslated: string[] = [];
    for (const group of groups) {
      const en = flatten(group.en);
      for (const lang of ["ar", "he"] as const) {
        for (const [key, text] of flatten(group[lang])) {
          const section = key.split(/[.[]/)[0];
          if (OUT_OF_SCOPE_SECTIONS.has(section)) continue;
          const english = en.get(key);
          if (english === undefined || text !== english) continue;
          // `nav` is keyed by its English label, `known` by the English phrase itself.
          if (section === "nav" || section === "known") continue;
          if (isAllowedSame(key, english)) continue;
          untranslated.push(`${lang}:${key} = ${JSON.stringify(text)}`);
        }
      }
    }
    expect(untranslated).toEqual([]);
  });

  test("API phrases in `known` have a different translation in ar and he", () => {
    const app = groups.find((g) => g.name === "app")!;
    const known = (lang: Lang) => (app[lang] as { known: Record<string, string> }).known;
    const same = Object.keys(known("en")).filter(
      (phrase) =>
        !isAllowedSame(`known.${phrase}`, phrase) &&
        (known("ar")[phrase] === phrase || known("he")[phrase] === phrase),
    );
    expect(same).toEqual([]);
  });
});

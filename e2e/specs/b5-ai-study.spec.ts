// e2e-phase: legacy
import type { Page } from "@playwright/test";
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
} from "../support/fixtures";
import { setAccountLocale, setGuestLang, VIEWPORTS, type LangCode } from "../support/lang";
import { loadDictionaries, seedSummary, type Dicts } from "../support/b5-ai-helpers";

/**
 * Batch 5 (Agent A): browser journeys for glossary generation + CRUD, quiz generation + taking,
 * Ask AI on a selection, and summary edit/save/share/export. Local AI stub only (port 8591).
 */

let dict: Dicts;
test.beforeAll(async () => {
  dict = await loadDictionaries();
});

const LANGS: LangCode[] = ["en", "ar", "he"];
const TITLE: Record<LangCode, string> = {
  en: "Cell biology",
  ar: "علم الخلية",
  he: "ביולוגיה של התא",
};

async function start(page: Page, lang: LangCode, label: string, viewport: "desktop" | "mobile") {
  const user = await registerUser(page.request, label);
  await setAccountLocale(page.request, user.token, lang);
  const { summary_id } = seedSummary(user.id, lang);
  await setGuestLang(page, lang);
  await signInWithToken(page, user.token);
  await page.setViewportSize(VIEWPORTS[viewport]);
  return { user, summary_id };
}

async function pickOption(page: Page, trigger: ReturnType<Page["locator"]>, text: string) {
  await trigger.click();
  await page.getByRole("option", { name: text }).click();
}

for (const lang of LANGS) {
  for (const viewport of ["desktop", "mobile"] as const) {
    test.describe(`Study tools with the AI stub (${lang}, ${viewport})`, () => {
      test("glossary: generate from a summary, add, edit, search and delete a term", async ({
        page,
      }) => {
        const { user } = await start(page, lang, `B5Gloss-${lang}-${viewport}`, viewport);
        const t = dict[lang].studyTools;
        await gotoApp(page, "/study?tab=glossary");

        await expect(page.getByText(t.noTerms)).toBeVisible();
        // Pick the seeded summary, then generate (stub returns Mitochondria + ATP).
        await pickOption(
          page,
          page.getByRole("combobox").filter({ hasText: t.fromSummaryOption }),
          TITLE[lang],
        );
        await page.getByRole("button", { name: t.generate, exact: true }).click();
        await expect(page.getByRole("heading", { name: "Mitochondria" })).toBeVisible();
        await expect(page.getByRole("heading", { name: "ATP", exact: true })).toBeVisible();
        await shot(page, `b5-ai-glossary-${lang}-${viewport}`);

        // Re-generating the same summary adds nothing new (no duplicates).
        await page.getByRole("button", { name: t.generate, exact: true }).click();
        await expect(page.getByText(t.noNewTerms)).toBeVisible();
        const list = await page.request.get(`${API_URL}/glossary`, {
          headers: authHeaders(user.token),
        });
        expect((await list.json()).data).toHaveLength(2);

        // Add manually.
        await page.getByRole("button", { name: t.addTerm }).click();
        const dialog = page.getByRole("dialog");
        await dialog.getByPlaceholder(t.termPlaceholder).fill("Ribosome");
        await dialog.getByPlaceholder(t.definitionPlaceholder).fill("Builds proteins.");
        await dialog.getByRole("button", { name: t.saveTerm }).click();
        await expect(page.getByRole("heading", { name: "Ribosome" })).toBeVisible();

        // Edit it.
        const card = page.locator("div.p-5", { hasText: "Ribosome" }).first();
        await card.getByTitle(t.editTerm).click();
        await dialog.getByPlaceholder(t.definitionPlaceholder).fill("Makes proteins.");
        await dialog.getByRole("button", { name: t.saveTerm }).click();
        await expect(page.getByText("Makes proteins.")).toBeVisible();

        // Search narrows the list.
        await page.getByPlaceholder(t.searchTerms).fill("ribo");
        await expect(page.getByRole("heading", { name: "ATP", exact: true })).toHaveCount(0);
        await page.getByPlaceholder(t.searchTerms).fill("");

        // Delete it (native confirm).
        page.once("dialog", (d) => void d.accept());
        await page
          .locator("div.p-5", { hasText: "Ribosome" })
          .first()
          .getByTitle(t.deleteTerm)
          .click();
        await expect(page.getByRole("heading", { name: "Ribosome" })).toHaveCount(0);
        const overflow = await page.evaluate(
          () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);
      });

      test("quiz: generate from a summary and take it to a score", async ({ page }) => {
        await start(page, lang, `B5Quiz-${lang}-${viewport}`, viewport);
        const t = dict[lang].studyTools;
        await gotoApp(page, "/study?tab=quiz");

        await expect(page.getByText(t.noQuizzes)).toBeVisible();
        await page.getByRole("button", { name: t.createQuiz }).first().click();
        const dialog = page.getByRole("dialog");
        await pickOption(page, dialog.getByRole("combobox").nth(1), TITLE[lang]);
        await dialog.getByRole("button", { name: t.generate, exact: true }).click();
        await expect(page.getByText(fillCount(t.questionsCount, 3))).toBeVisible();
        await shot(page, `b5-ai-quiz-list-${lang}-${viewport}`);

        await page.getByRole("button", { name: t.start }).click();
        // Q1 correct (ATP), Q2 correct (Nucleus), Q3 wrong (A protein).
        await page.getByRole("button", { name: "ATP", exact: true }).click();
        await page.getByRole("button", { name: t.nextQuestion }).click();
        await page.getByRole("button", { name: "Nucleus", exact: true }).click();
        await page.getByRole("button", { name: t.nextQuestion }).click();
        await page.getByRole("button", { name: "A protein", exact: true }).click();
        await shot(page, `b5-ai-quiz-run-${lang}-${viewport}`);
        await page.getByRole("button", { name: t.submitQuiz }).click();
        await expect(page.getByRole("heading", { name: "2 / 3" })).toBeVisible();
      });

      test("summary: Ask AI on a selection, edit text and save, share, PDF export", async ({
        page,
        context,
      }) => {
        const { user, summary_id } = await start(page, lang, `B5Sum-${lang}-${viewport}`, viewport);
        await context.grantPermissions(["clipboard-read", "clipboard-write"]).catch(() => {});
        const t = dict[lang].summaryEditor;
        await gotoApp(page, `/summaries/${summary_id}`);

        // Select a paragraph (triple-click) -> the selection toolbar offers Ask AI.
        const para = page.locator("[contenteditable] p").first();
        await expect(para).toBeVisible();
        await para.click({ clickCount: 3 });
        const selected = (
          (await page.evaluate(() => window.getSelection()?.toString())) ?? ""
        ).trim();
        expect(selected.length).toBeGreaterThan(3);
        await page.getByRole("button", { name: t.askAi, exact: true }).last().click();
        // Ask AI is a persistent side panel (CM-B3-01); the selection travels with the question
        const ask = page.getByTestId(viewport === "mobile" ? "ask-ai-panel-mobile" : "ask-ai-panel");
        await expect(ask).toBeVisible();
        // opened from a selection, the panel starts in rewrite mode with the selection in its context field
        expect(await ask.getByRole("textbox").first().inputValue()).toContain(selected.slice(0, 12));
        await ask.getByRole("button", { name: t.askAi, exact: true }).click(); // switch to plain Ask AI
        const askInput = ask.getByRole("textbox").last();
        await askInput.fill(lang === "en" ? "Explain" : lang === "ar" ? "اشرح" : "הסבר");
        await askInput.press("Enter");
        await expect(
          ask.getByText("Mitochondria produce ATP, the cell's energy currency."),
        ).toBeVisible();
        await shot(page, `b5-ai-ask-selection-${lang}-${viewport}`);
        await ask
          .getByRole("button", { name: dict[lang].aiPanel.closePanel, exact: true })
          .first()
          .click();

        // Edit text + save (PUT) and confirm persistence over the API.
        await page.getByRole("button", { name: t.editText }).click();
        const box = page.locator("textarea").first();
        await box.fill(`${await box.inputValue()}\n\nB5 added line`);
        await page.getByRole("button", { name: t.save, exact: true }).click();
        await expect(page.getByText(t.saved).first()).toBeVisible();
        const saved = await page.request.get(`${API_URL}/summaries/${summary_id}`, {
          headers: authHeaders(user.token),
        });
        expect(JSON.stringify(await saved.json())).toContain("B5 added line");

        // Share creates a link.
        const shareReq = page.waitForResponse(
          (r) => /\/summaries\/\d+\/share$/.test(r.url()) && r.request().method() === "POST",
        );
        await page.getByTitle(t.share, { exact: true }).click();
        const share = await shareReq;
        expect(share.status()).toBe(200);
        expect((await share.json()).share_url).toMatch(/^http/);

        // PDF export downloads a PDF.
        const pdfReq = page.waitForResponse((r) => /\/summaries\/\d+\/pdf$/.test(r.url()));
        await page
          .getByRole("button", { name: t.downloadPdf })
          .or(page.locator("header button").filter({ has: page.locator("svg.lucide-download") }))
          .first()
          .click();
        const pdf = await pdfReq;
        expect(pdf.status()).toBe(200);
        expect(pdf.headers()["content-type"]).toContain("pdf");
        await shot(page, `b5-ai-summary-saved-${lang}-${viewport}`);
      });
    });
  }
}

function fillCount(template: string, count: number) {
  return template.replace("{count}", String(count));
}

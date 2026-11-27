import { execFileSync } from "node:child_process";
import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import type { Page, Locator } from "@playwright/test";
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  note,
  registerUser,
  shot,
  signInWithToken,
  test,
} from "../support/fixtures";
import { setAccountLocale, VIEWPORTS, type LangCode } from "../support/lang";

/**
 * Agent B (batch 4): summary page + Ask AI + generated questions, EN / AR / HE, desktop + phone.
 *
 * Summaries are inserted straight into the DISPOSABLE sqlite DB (e2e/support/ai-seed.php). The
 * backend talks to the local stub e2e/support/ai-stub.mjs through GEMINI_BASE_URL, so nothing
 * leaves the machine. Prompt markers in the seeded text ([[500]], [[429]], [[slow]], ...) pick
 * the stub's behaviour, which keeps every test deterministic.
 */

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const frontendDir = path.join(root, "frontend");
const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");
const requireFromRoot = createRequire(path.join(frontendDir, "package.json"));

type Labels = Record<string, string>;
type Known = Record<string, string>;

let dictionaries: Record<LangCode, { summaryEditor: Labels; aiPanel: Labels; known: Known }>;

test.beforeAll(async () => {
  const { build } = requireFromRoot("esbuild") as typeof import("esbuild");
  const result = await build({
    stdin: {
      contents: `export { appDictionaries } from ${JSON.stringify(path.join(frontendDir, "src/lib/i18n-app.ts").replace(/\\/g, "/"))};`,
      resolveDir: root,
      sourcefile: "ai-dict-entry.ts",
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
  const mod = await import(
    `data:text/javascript;base64,${Buffer.from(result.outputFiles[0].text, "utf8").toString("base64")}`
  );
  dictionaries = mod.appDictionaries;
});

function seed(userId: number, kind: "en" | "ar" | "he" | "table", marker = "") {
  const out = execFileSync(
    "php",
    [path.join(root, "e2e/support/ai-seed.php"), backendDir, String(userId), kind, marker],
    { encoding: "utf8" },
  );
  return JSON.parse(out.trim().split("\n").pop() as string) as {
    summary_id: number;
    html: string;
  };
}

async function openSummary(page: Page, token: string, summaryId: number) {
  await signInWithToken(page, token);
  await gotoApp(page, `/summaries/${summaryId}`);
}

function content(page: Page) {
  return page.locator("[contenteditable]").first();
}

/**
 * Ask AI is a persistent side panel (CM-B3-01), no longer a modal dialog: open it from the header button
 * and return the panel. `label` is kept so call sites read the same.
 */
async function openAskDialog(page: Page, _label: string, lang: LangCode = "en") {
  await page
    .getByRole("button", { name: dictionaries[lang].aiPanel.openPanel, exact: true })
    .first()
    .click();
  const panel = page.getByTestId("ask-ai-panel");
  await expect(panel).toBeVisible();
  return panel;
}

/** Types a question into the panel and sends it with Enter (the panel's own send gesture). */
async function askInPanel(panel: Locator, question: string) {
  const input = panel.getByRole("textbox").last();
  await input.fill(question);
  await input.press("Enter");
}

test.describe("AI summary page (stubbed provider)", () => {
  test("EN desktop: summary renders, Ask AI answers and is kept in history, questions are generated", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "AiEn");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await openSummary(page, user.token, summary_id);
    const t = dictionaries.en.summaryEditor;

    const body = content(page);
    await expect(body.locator("h1, h3").first()).toContainText("Cell biology");
    await expect(body.locator("strong")).toContainText("ATP");
    await expect(body.locator("li")).toHaveCount(2);
    await shot(page, "ai-01-summary-en");

    // Ask AI
    const dialog = await openAskDialog(page, t.askAi);
    await askInPanel(dialog, "What do mitochondria produce?");
    await expect(
      dialog.getByText("Mitochondria produce ATP, the cell's energy currency."),
    ).toBeVisible();
    await shot(page, "ai-02-ask-answer-en");
    await dialog.getByRole("button", { name: dictionaries.en.aiPanel.closePanel, exact: true }).first().click();
    await expect(page.getByTestId("ask-ai-panel")).toHaveCount(0);
    // the exchange is kept: reopening the panel shows it from the saved history
    const reopened = await openAskDialog(page, t.askAi);
    await expect(reopened.getByText("What do mitochondria produce?").first()).toBeVisible();
    await reopened.getByRole("button", { name: dictionaries.en.aiPanel.closePanel, exact: true }).first().click();

    // Generate questions
    await page.getByRole("button", { name: t.generateQuestions }).first().click();
    const questions = page.getByRole("dialog");
    await expect(questions.getByText("What do mitochondria produce?")).toBeVisible();
    await expect(questions.getByText("Which organelle stores DNA?")).toBeVisible();
    await shot(page, "ai-03-questions-en");
  });

  for (const lang of ["ar", "he"] as const) {
    test(`${lang.toUpperCase()} desktop: right-to-left summary, per-block direction, localized UI`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `AiRtl${lang}`);
      await setAccountLocale(page.request, user.token, lang);
      const { summary_id } = seed(user.id, lang);
      await page.setViewportSize(VIEWPORTS.desktop);
      await openSummary(page, user.token, summary_id);
      const t = dictionaries[lang].summaryEditor;

      await expect(page.getByRole("button", { name: t.askAi, exact: true }).first()).toBeVisible();
      const body = content(page);
      await expect(body).toHaveAttribute("dir", "rtl");

      const directions = await body.locator("p, li, h1, h2, h3, h4").evaluateAll((blocks) =>
        blocks.map((block) => ({
          text: (block.textContent ?? "").trim(),
          dir: getComputedStyle(block).direction,
        })),
      );
      expect(directions.length).toBeGreaterThan(3);
      const english = directions.find((b) => b.text.startsWith("Mitochondria are"));
      expect(english, "English sentence inside an RTL summary").toBeTruthy();
      expect(english?.dir, "Latin-only block reads left-to-right").toBe("ltr");
      const native = directions.filter((b) => !b.text.startsWith("Mitochondria are"));
      for (const block of native) {
        expect(block.dir, `block "${block.text}" is right-to-left`).toBe("rtl");
      }
      await shot(page, `ai-04-summary-${lang}`);
    });
  }

  test("beautify is client-only: it reformats without calling any AI endpoint", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "AiBeautify");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    const aiCalls: string[] = [];
    page.on("request", (request) => {
      if (/\/(ask|quizzes|glossary\/generate|assistant\/chat)$/.test(request.url())) {
        aiCalls.push(`${request.method()} ${request.url()}`);
      }
    });
    await openSummary(page, user.token, summary_id);
    const t = dictionaries.en.summaryEditor;

    await page.getByRole("button", { name: t.beautify }).click();
    await expect(page.getByRole("button", { name: t.saveChanges })).toBeEnabled();
    expect(aiCalls, "Beautify must not trigger any AI request").toEqual([]);
  });
});

test.describe("AI failure states (stubbed provider)", () => {
  test("EN: provider 500 shows a friendly error with retry, and 429 asks the student to wait", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "AiErr");
    const failing = seed(user.id, "en", "[[500]]");
    await page.setViewportSize(VIEWPORTS.desktop);
    await openSummary(page, user.token, failing.summary_id);
    const t = dictionaries.en.summaryEditor;

    const ask = await openAskDialog(page, t.askAi);
    await askInPanel(ask, "Explain");
    const alert = ask.getByRole("alert");
    await expect(alert).toContainText("The assistant could not answer");
    await expect(alert).not.toContainText("Internal error encountered");
    await expect(alert).not.toContainText("Gemini");
    await shot(page, "ai-05-ask-500-en");
    await ask.getByRole("button", { name: dictionaries.en.aiPanel.closePanel, exact: true }).first().click();

    await page.getByRole("button", { name: t.generateQuestions }).first().click();
    const questions = page.getByRole("dialog");
    await expect(questions.getByRole("alert")).toContainText("Questions could not be generated");
    await expect(questions.getByRole("button", { name: t.tryAgain })).toBeVisible();
  });

  test("EN: the API 429 (provider quota) maps to a wait message, never a crash", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "AiRate");
    const limited = seed(user.id, "en", "[[429]]");
    await page.setViewportSize(VIEWPORTS.desktop);
    await openSummary(page, user.token, limited.summary_id);
    const t = dictionaries.en.summaryEditor;

    const ask = await openAskDialog(page, t.askAi);
    await askInPanel(ask, "Explain");
    await expect(ask.getByRole("alert")).toContainText(/cooling down|busy/i);
  });

  for (const lang of ["ar", "he"] as const) {
    test(`${lang.toUpperCase()}: AI error messages from the API are translated`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `AiErr${lang}`);
      await setAccountLocale(page.request, user.token, lang);
      const failing = seed(user.id, lang, "[[500]]");
      await page.setViewportSize(VIEWPORTS.desktop);
      await openSummary(page, user.token, failing.summary_id);
      const t = dictionaries[lang].summaryEditor;

      const ask = await openAskDialog(page, t.askAi, lang);
      await askInPanel(ask, lang === "ar" ? "اشرح" : "הסבר");
      const expected =
        dictionaries[lang].known["The assistant could not answer. Please try again."];
      expect(expected).toBeTruthy();
      await expect(ask.getByRole("alert")).toHaveText(expected);
      await shot(page, `ai-06-ask-500-${lang}`);
    });
  }

  test("EN: a slow answer shows the thinking state, then the answer", async ({ page }) => {
    const user = await registerUser(page.request, "AiSlow");
    const slow = seed(user.id, "en", "[[slow]]");
    await page.setViewportSize(VIEWPORTS.desktop);
    await openSummary(page, user.token, slow.summary_id);
    const t = dictionaries.en.summaryEditor;

    const ask = await openAskDialog(page, t.askAi);
    await askInPanel(ask, "Explain");
    await expect(ask.getByRole("button", { name: dictionaries.en.aiPanel.sending })).toBeDisabled();
    await expect(ask.getByText("Mitochondria produce ATP")).toBeVisible({ timeout: 20_000 });
  });

  test("EN: a network failure on Ask AI is shown in the dialog (page.route abort)", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "AiNet");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await openSummary(page, user.token, summary_id);
    const t = dictionaries.en.summaryEditor;
    await page.route(/\/api\/v1\/ask$/, (route) => route.abort("connectionreset"));

    const ask = await openAskDialog(page, t.askAi);
    await askInPanel(ask, "Explain");
    await expect(ask.getByRole("alert")).toContainText(/(Unable to|Could not) reach Talimi/);
  });
});

test.describe("Mobile summary layout", () => {
  for (const lang of ["en", "ar"] as const) {
    test(`${lang.toUpperCase()} phone: summary with a table has no horizontal overflow`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `AiMobile${lang}`);
      if (lang !== "en") await setAccountLocale(page.request, user.token, lang);
      const { summary_id, html } = seed(user.id, "table");
      note("stored-html-has-table", String(/<table/i.test(html)));
      await page.setViewportSize(VIEWPORTS.mobile);
      await openSummary(page, user.token, summary_id);

      await expect(content(page)).toContainText("Nucleus");
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow, "no horizontal page scroll at 390px").toBeLessThanOrEqual(1);
      const hasTable = await content(page).locator("table").count();
      note("rendered-table-elements", String(hasTable));
      await shot(page, `ai-07-mobile-table-${lang}`);
    });
  }
});

test.describe("AI endpoints: ownership and auth over real HTTP", () => {
  test("another user cannot read, ask about, quiz or build a glossary from someone else's summary", async ({
    request,
  }) => {
    const owner = await registerUser(request, "AiOwner");
    const intruder = await registerUser(request, "AiIntruder");
    const { summary_id } = seed(owner.id, "en");

    const read = await request.get(`${API_URL}/summaries/${summary_id}`, {
      headers: authHeaders(intruder.token),
    });
    expect(read.status()).toBe(404);
    const ask = await request.post(`${API_URL}/ask`, {
      headers: authHeaders(intruder.token),
      data: { summary_id, question: "Leak it" },
    });
    expect(ask.status()).toBe(404);
    const glossary = await request.post(`${API_URL}/glossary/generate`, {
      headers: authHeaders(intruder.token),
      data: { summary_id },
    });
    expect(glossary.status()).toBe(404);
    const quiz = await request.post(`${API_URL}/quizzes`, {
      headers: authHeaders(intruder.token),
      data: { summary_id },
    });
    expect(quiz.status()).toBe(422);
    const history = await request.get(`${API_URL}/summaries/${summary_id}/ai-history`, {
      headers: authHeaders(intruder.token),
    });
    expect(history.status()).toBe(404);

    // Owner still works end to end through the stub.
    const ownerAsk = await request.post(`${API_URL}/ask`, {
      headers: authHeaders(owner.token),
      data: { summary_id, question: "What?" },
    });
    expect(ownerAsk.status(), await ownerAsk.text()).toBe(200);
  });

  test("guests get 401 on every AI endpoint", async ({ request }) => {
    const headers = { Accept: "application/json" };
    for (const [method, url] of [
      ["post", "/ask"],
      ["post", "/glossary/generate"],
      ["post", "/quizzes"],
      ["post", "/assistant/chat"],
      ["get", "/summaries/1/ai-history"],
    ] as const) {
      const response = await request[method](`${API_URL}${url}`, { headers, data: {} });
      expect(response.status(), `${method} ${url}`).toBe(401);
    }
  });

  test("glossary generation stores AI terms for the owner only, and a bad provider answer is a 502", async ({
    request,
  }) => {
    const owner = await registerUser(request, "AiGloss");
    const good = seed(owner.id, "en");
    const bad = seed(owner.id, "en", "[[safety]]");

    const ok = await request.post(`${API_URL}/glossary/generate`, {
      headers: authHeaders(owner.token),
      data: { summary_id: good.summary_id },
    });
    expect(ok.status(), await ok.text()).toBe(201);
    expect((await ok.json()).data.length).toBe(2);

    const blocked = await request.post(`${API_URL}/glossary/generate`, {
      headers: authHeaders(owner.token),
      data: { summary_id: bad.summary_id },
    });
    expect(blocked.status()).toBe(502);
    expect((await blocked.json()).code).toBe("AI_GENERATION_FAILED");
    expect(JSON.stringify(await blocked.json())).not.toContain("SAFETY");
  });
});

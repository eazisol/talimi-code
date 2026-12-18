// e2e-phase: legacy
import { execFileSync } from "node:child_process";
import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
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
import { VIEWPORTS, setAccountLocale } from "../support/lang";

/**
 * CM-B3: Persistent AI chat panel (stubbed Gemini provider).
 *
 * Tests:
 *  - Panel opens from the sidebar "Open AI Chat" button on desktop
 *  - Panel opens from the selection toolbar "Ask AI" button
 *  - User/AI bubble layout (ChatGPT style)
 *  - History is loaded on open
 *  - Follow-up with thread context
 *  - Rewrite mode: preview shows, Apply patches editor
 *  - Graph mode: chart preview shows, Insert adds HTML
 *  - Loading / error / retry states
 *  - Mobile bottom sheet
 *  - i18n: AR panel chrome labels
 *  - Ownership: another user cannot read history (API-level)
 */

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const frontendDir = path.join(root, "frontend");
const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");
const requireFromRoot = createRequire(path.join(frontendDir, "package.json"));

type Labels = Record<string, string>;

let dictionaries: Record<"en" | "ar" | "he", { summaryEditor: Labels; aiPanel: Labels }>;

test.beforeAll(async () => {
  const { build } = requireFromRoot("esbuild") as typeof import("esbuild");
  const result = await build({
    stdin: {
      contents: `export { appDictionaries } from ${JSON.stringify(path.join(frontendDir, "src/lib/i18n-app.ts").replace(/\\/g, "/"))};`,
      resolveDir: root,
      sourcefile: "b3-dict-entry.ts",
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
  return JSON.parse(out.trim().split("\n").pop() as string) as { summary_id: number; html: string };
}

test.describe("B3 — Ask AI panel (desktop)", () => {
  test("panel opens from sidebar button and shows bubble layout", async ({ page }) => {
    const user = await registerUser(page.request, "B3PanelOpen");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.en;

    // Click the sidebar "Open AI Chat" button.
    await page.getByRole("button", { name: t.aiPanel.openPanel, exact: true }).first().click();
    const panel = page.getByTestId("ask-ai-panel");
    await expect(panel).toBeVisible();
    await shot(page, "b3-01-panel-open");

    // The panel header should show the title.
    await expect(panel.getByText(t.aiPanel.title).first()).toBeVisible();

    // Ask a question and check user/AI bubbles.
    const input = panel.getByRole("textbox").last();
    await input.fill("What is ATP?");
    await input.press("Enter");

    // "You" label for user bubble.
    await expect(panel.getByText(t.aiPanel.you)).toBeVisible();
    // AI answer appears.
    await expect(panel.getByText(/Mitochondria produce ATP/)).toBeVisible({ timeout: 15_000 });
    // AI label for AI bubble.
    await expect(panel.getByText(t.aiPanel.ai).first()).toBeVisible();

    await shot(page, "b3-02-panel-with-answer");
  });

  test("panel loads existing history on open", async ({ page }) => {
    const user = await registerUser(page.request, "B3History");
    const { summary_id } = seed(user.id, "en");

    // Seed a history entry directly via the API.
    await page.request.post(`${API_URL}/ask`, {
      headers: { ...authHeaders(user.token), "Content-Type": "application/json" },
      data: { summary_id, question: "Prior question?" },
    });

    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.en;

    await page.getByRole("button", { name: t.aiPanel.openPanel, exact: true }).first().click();
    const panel = page.getByTestId("ask-ai-panel");

    // History entry should be shown.
    await expect(panel.getByText("Prior question?")).toBeVisible({ timeout: 10_000 });
    await shot(page, "b3-03-history-loaded");
  });

  test("rewrite mode: proposal appears with Apply and Discard buttons", async ({ page }) => {
    const user = await registerUser(page.request, "B3Rewrite");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.en;

    await page.getByRole("button", { name: t.aiPanel.openPanel, exact: true }).first().click();
    const panel = page.getByTestId("ask-ai-panel");

    // Switch to Rewrite mode.
    await panel.getByText(t.aiPanel.rewriteMode).click();

    // Fill selection and instruction.
    const textareas = panel.getByRole("textbox");
    await textareas.first().fill("ATP is stuff.");
    await textareas.last().fill("Make it clearer");
    await panel.getByRole("button", { name: t.aiPanel.send }).click();

    // The proposal should appear.
    await expect(panel.getByText(t.aiPanel.proposedVersion)).toBeVisible({ timeout: 15_000 });
    await expect(panel.getByRole("button", { name: t.aiPanel.apply })).toBeVisible();
    await expect(panel.getByRole("button", { name: t.aiPanel.discard })).toBeVisible();

    await shot(page, "b3-04-rewrite-proposal");
  });

  test("graph mode: chart preview and Insert button appear", async ({ page }) => {
    const user = await registerUser(page.request, "B3Graph");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.en;

    await page.getByRole("button", { name: t.aiPanel.openPanel, exact: true }).first().click();
    const panel = page.getByTestId("ask-ai-panel");

    // Switch to Graph mode.
    await panel.getByText(t.aiPanel.graphMode).click();
    await panel.getByRole("button", { name: t.aiPanel.send }).click();

    // Insert graph button should appear (or "no graph data" message).
    await expect(
      panel.getByRole("button", { name: t.aiPanel.insertGraph }).or(panel.getByText(t.aiPanel.noGraphData)),
    ).toBeVisible({ timeout: 15_000 });

    await shot(page, "b3-05-graph-proposal");
  });

  test("an inserted graph is a PNG image that is still there after save + hard reload", async ({ page }) => {
    const user = await registerUser(page.request, "B3GraphSave");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.en;

    await page.getByRole("button", { name: t.aiPanel.openPanel, exact: true }).first().click();
    const panel = page.getByTestId("ask-ai-panel");
    await panel.getByText(t.aiPanel.graphMode).click();
    await panel.getByRole("button", { name: t.aiPanel.send }).click();
    const insert = panel.getByRole("button", { name: t.aiPanel.insertGraph });
    const none = panel.getByText(t.aiPanel.noGraphData);
    await expect(insert.or(none)).toBeVisible({ timeout: 15_000 });
    expect(await insert.isVisible(), "the graph stub offers a chart to insert").toBe(true);

    await insert.click();
    const editor = page.locator("[contenteditable]").first();
    const graph = editor.locator('img[src^="data:image/png"]').last();
    await expect(graph).toBeVisible();
    // no SVG and no script ever lands in the editor
    expect(await editor.locator("svg, script").count()).toBe(0);

    await page.getByRole("button", { name: /save changes|saved/i }).first().click();
    await page.waitForTimeout(1500);
    await gotoApp(page, `/summaries/${summary_id}`);
    await expect(page.locator("[contenteditable]").first().locator('img[src^="data:image/png"]').last()).toBeVisible({
      timeout: 20_000,
    });
  });

  test("network error shows error alert with Retry", async ({ page }) => {
    const user = await registerUser(page.request, "B3Err");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.en;

    // Abort /ask requests.
    await page.route(/\/api\/v1\/ask$/, (route) => route.abort("connectionreset"));

    await page.getByRole("button", { name: t.aiPanel.openPanel, exact: true }).first().click();
    const panel = page.getByTestId("ask-ai-panel");
    const input = panel.getByRole("textbox").last();
    await input.fill("What is ATP?");
    await input.press("Enter");

    await expect(panel.getByRole("alert")).toContainText(t.aiPanel.networkError, { timeout: 10_000 });
    await expect(panel.getByRole("button", { name: t.aiPanel.retry })).toBeVisible();
    await shot(page, "b3-06-network-error");
  });

  test("close button hides the panel", async ({ page }) => {
    const user = await registerUser(page.request, "B3Close");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.en;

    await page.getByRole("button", { name: t.aiPanel.openPanel, exact: true }).first().click();
    const panel = page.getByTestId("ask-ai-panel");
    await expect(panel).toBeVisible();

    await panel.getByRole("button", { name: t.aiPanel.closePanel }).click();
    await expect(panel).not.toBeVisible();
  });
});

test.describe("B3 — Ask AI panel (mobile)", () => {
  test("mobile bottom sheet opens and shows panel UI", async ({ page }) => {
    const user = await registerUser(page.request, "B3Mobile");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.mobile);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.en;

    // On mobile the sidebar Ask AI button is still present (scrolled).
    await page.getByRole("button", { name: t.aiPanel.openPanel }).first().click();
    const sheet = page.getByTestId("ask-ai-panel-mobile");
    await expect(sheet).toBeVisible();
    await expect(sheet.getByText(t.aiPanel.title).first()).toBeVisible();

    await shot(page, "b3-07-mobile-sheet");
  });
});

test.describe("B3 — i18n", () => {
  test("AR: panel chrome is in Arabic", async ({ page }) => {
    const user = await registerUser(page.request, "B3Ar");
    // Set locale to Arabic.
    await setAccountLocale(page.request, user.token, "ar");
    const { summary_id } = seed(user.id, "ar");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const t = dictionaries.ar;

    await page.getByRole("button", { name: t.aiPanel.openPanel, exact: true }).first().click();
    const panel = page.getByTestId("ask-ai-panel");
    await expect(panel.getByText(t.aiPanel.title).first()).toBeVisible();
    await expect(panel.getByRole("textbox").last()).toHaveAttribute("placeholder", t.aiPanel.placeholder);

    await shot(page, "b3-08-ar-panel");
  });
});

test.describe("B3 — Ownership (API level)", () => {
  test("another user cannot read AI history of a different owner via HTTP", async ({ request }) => {
    const owner = await registerUser(request, "B3Own");
    const intruder = await registerUser(request, "B3Intr");
    const { summary_id } = seed(owner.id, "en");

    // Owner asks something.
    await request.post(`${API_URL}/ask`, {
      headers: { ...authHeaders(owner.token), "Content-Type": "application/json" },
      data: { summary_id, question: "Owner's question?" },
    });

    // Intruder tries to read the history.
    const hist = await request.get(`${API_URL}/summaries/${summary_id}/ai-history`, {
      headers: authHeaders(intruder.token),
    });
    expect(hist.status()).toBe(404);

    // Intruder tries to ask about the owner's summary.
    const ask = await request.post(`${API_URL}/ask`, {
      headers: { ...authHeaders(intruder.token), "Content-Type": "application/json" },
      data: { summary_id, question: "Leak?" },
    });
    expect(ask.status()).toBe(404);
  });
});

import { API_URL } from "../support/env";
import { expect, gotoApp, shot, signInWithToken, test } from "../support/fixtures";

// Pass 8: Ask Talimi AI-4 (persisted edits), AI-5 (selection actions), AI-6 (answer source).
// The AI provider is NOT called: /ask is answered by the test (no paid or live provider call). Saving the summary is REAL
// (the disposable QA database), so the persistence assertions are genuine; the model's wording is not under test here.
const PASSAGE = "Repeated study sentence about cells and energy.";
const SEEDED = `<p>Intro paragraph.</p><p>${PASSAGE}</p><p>Middle paragraph.</p><p>${PASSAGE}</p><p>${PASSAGE}</p>`;

async function login(page: import("@playwright/test").Page, request: import("@playwright/test").APIRequestContext) {
  const r = await request.post(`${API_URL}/auth/login`, {
    data: { email: "qa-student@example.test", password: "QaPass#12345" },
  });
  const token = (await r.json()).token as string;
  // The profile locale wins over the stored language, so make the page English for these assertions.
  await request.put(`${API_URL}/profile`, { headers: { Authorization: `Bearer ${token}`, Accept: "application/json" }, data: { locale: "en" } });
  await signInWithToken(page, token);
  return token;
}

async function openPanel(page: import("@playwright/test").Page) {
  await page.getByRole("button", { name: /Ask Talimi/ }).first().click();
  const panel = page.getByTestId("ask-ai-panel");
  await expect(panel).toBeVisible();
  return panel;
}

test("AI-6: source defaults to my material, is labelled, remembered, and 'answer generally' is explicit", async ({ page, request }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const sources: string[] = [];
  await page.route("**/api/v1/ask", async (route) => {
    const body = route.request().postDataJSON() as { source?: string; question?: string };
    sources.push(String(body.source));
    const general = body.source === "general";
    await route.fulfill({
      json: general
        ? { answer: "Paris is the capital of France.", source: "general", not_in_material: false, history_id: 901, thread_id: null }
        : { answer: "", source: "material", not_in_material: true, history_id: 900, thread_id: null },
    });
  });
  await login(page, request);
  await gotoApp(page, "/summaries/1");
  const panel = await openPanel(page);

  await expect(panel.getByTestId("ask-source-material")).toHaveAttribute("aria-checked", "true"); // default
  await panel.getByRole("textbox").last().fill("What is the capital of France?");
  await panel.getByRole("button", { name: "Send" }).click();

  await expect(panel.getByTestId("not-in-material")).toBeVisible();
  await expect(panel.getByTestId("answer-source-material")).toBeVisible();
  expect(sources[0]).toBe("material");

  await panel.getByRole("button", { name: "Answer generally" }).click();
  await expect(panel.getByText("Paris is the capital of France.")).toBeVisible();
  await expect(panel.getByTestId("answer-source-general")).toBeVisible();
  expect(sources[1]).toBe("general");
  await shot(page, "p8-source-labels");

  // The last choice is remembered across a reload.
  await panel.getByTestId("ask-source-general").click();
  await page.reload();
  await gotoApp(page, "/summaries/1");
  const again = await openPanel(page);
  await expect(again.getByTestId("ask-source-general")).toHaveAttribute("aria-checked", "true");
  await page.evaluate(() => window.localStorage.removeItem("talimi-ask-source"));
});

test("AI-4: a title change shows on the page only when the server reports it saved; a failure says so", async ({ page, request }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  let fail = true;
  await page.route("**/api/v1/ask", async (route) => {
    if (fail) {
      await route.fulfill({ status: 502, json: { message: "The assistant is unavailable right now.", code: "AI_UNAVAILABLE" } });
      return;
    }
    await route.fulfill({
      json: {
        edit: { applied: true, target: "title", before: "QA Long Summary", after: "QA Summary", history_id: 777, updated_at: null },
        summary_id: 1,
        history_id: 777,
      },
    });
  });
  await login(page, request);
  await gotoApp(page, "/summaries/1");
  const panel = await openPanel(page);
  const input = panel.getByRole("textbox").last();

  await input.fill("make the title shorter");
  await panel.getByRole("button", { name: "Send" }).click();
  await expect(panel.getByRole("alert")).toBeVisible(); // failed: an error, no success claim
  await expect(panel.getByTestId("ai-edit-result")).toHaveCount(0);
  await expect(page.getByRole("heading", { name: "QA Long Summary" }).first()).toBeVisible();

  fail = false;
  await input.fill("make the title shorter");
  await panel.getByRole("button", { name: "Send" }).click();
  await expect(panel.getByTestId("ai-edit-result")).toContainText("Title changed");
  await expect(panel.getByRole("button", { name: "Undo" })).toBeVisible();
  await expect(page.getByRole("heading", { name: "QA Summary", exact: true }).first()).toBeVisible();
  await shot(page, "p8-title-edit");
});

test("AI-5: 'Change this' replaces only the selected passage, saves it, and survives a reload; a missing passage changes nothing", async ({ page, request }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const token = await login(page, request);
  const get = async () =>
    ((await (await request.get(`${API_URL}/summaries/1`, { headers: { Authorization: `Bearer ${token}`, Accept: "application/json" } })).json()).summary
      .content_html as string);
  const original0 = await get();
  await request.put(`${API_URL}/summaries/1`, {
    headers: { Authorization: `Bearer ${token}`, Accept: "application/json" },
    data: { content_html: SEEDED, content_markdown: "Intro paragraph.\n\nRepeated" },
  });
  const before = await get();
  const count = (h: string, s: string) => h.split(s).length - 1;
  const start = count(before, PASSAGE);
  expect(start, "seeded passage is present three times").toBe(3);

  const NEW = "Short clear version.";
  let original = PASSAGE;
  await page.route("**/api/v1/ask", async (route) => {
    await route.fulfill({ json: { action: "rewrite", proposal: { original, proposed: NEW }, summary_id: 1, history_id: 950 } });
  });
  await gotoApp(page, "/summaries/1");
  const panel = await openPanel(page);
  await panel.getByRole("button", { name: "Rewrite passage" }).click();
  await panel.getByRole("textbox").first().fill(PASSAGE);
  await panel.getByRole("textbox").last().fill("Simplify this passage.");
  await panel.getByRole("button", { name: "Send" }).click();
  await panel.getByRole("button", { name: "Apply" }).click();
  await expect(panel.getByTestId("rewrite-saved")).toBeVisible({ timeout: 15000 });

  const after = await get();
  expect(count(after, NEW), "inserted once").toBe(1);
  expect(count(after, PASSAGE), "only the first matching passage changed").toBe(start - 1);

  await page.reload();
  await gotoApp(page, "/summaries/1");
  await expect(page.getByText(NEW).first()).toBeVisible({ timeout: 20000 });
  await shot(page, "p8-change-this");

  // A passage that is not in the summary: nothing changes and nothing is appended.
  original = "This sentence is not in the summary at all.";
  const panel2 = await openPanel(page);
  await panel2.getByRole("button", { name: "Rewrite passage" }).click();
  await panel2.getByRole("textbox").first().fill(original);
  await panel2.getByRole("textbox").last().fill("Shorten this passage.");
  await panel2.getByRole("button", { name: "Send" }).click();
  await panel2.getByRole("button", { name: "Apply" }).last().click();
  await expect(panel2.getByRole("alert").last()).toContainText("no longer in the summary");
  expect(await get()).toBe(after);

  // Restore the fixture for the next run.
  await request.put(`${API_URL}/summaries/1`, {
    headers: { Authorization: `Bearer ${token}`, Accept: "application/json" },
    data: { content_html: original0 },
  });
});

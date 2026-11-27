import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { API_URL } from "../support/env";
import { expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";
import { VIEWPORTS } from "../support/lang";

/**
 * Summary display regressions found on live staging:
 *  - the summary body could be blank after a hard reload,
 *  - the summaries list showed every summary as "Processing" and "0 min",
 *  - LaTeX-style chemistry ($H_2O$) and markdown tables rendered badly.
 *
 * The summary is seeded straight into the DISPOSABLE sqlite DB (ai-seed.php); no AI
 * provider is called.
 */

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");

function seed(userId: number, kind: "table" | "math" | "en") {
  const out = execFileSync(
    "php",
    [path.join(root, "e2e/support/ai-seed.php"), backendDir, String(userId), kind, ""],
    { encoding: "utf8" },
  );
  return JSON.parse(out.trim().split("\n").pop() as string) as { summary_id: number };
}

test.describe("Summary display regressions", () => {
  test("hard reloads never leave the summary body blank (10 reloads, desktop)", async ({ page }) => {
    // Each hard load makes ~9 API calls and the API allows 60 per minute, so reloads are paced.
    test.setTimeout(240_000);
    const user = await registerUser(page.request, "SumReload");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);

    for (let i = 0; i < 10; i += 1) {
      if (i > 0) await page.waitForTimeout(7_000);
      await gotoApp(page, `/summaries/${summary_id}`);
      await expect(
        page.locator("[contenteditable]").first(),
        `reload ${i + 1}: body is filled`,
      ).toContainText("Cell biology", { timeout: 15_000 });
    }
  });

  test("a throttled or unavailable summary request is retried instead of leaving the page empty", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "SumRetry");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    let calls = 0;
    await page.route(new RegExp(`${API_URL}/summaries/${summary_id}$`), (route) => {
      calls += 1;
      if (calls <= 2) {
        return route.fulfill({
          status: calls === 1 ? 429 : 503,
          contentType: "application/json",
          headers: { "access-control-allow-origin": "*", "retry-after": "1" },
          body: JSON.stringify({ message: "Try again." }),
        });
      }
      return route.fallback();
    });
    await gotoApp(page, `/summaries/${summary_id}`);
    await expect(page.locator("[contenteditable]").first()).toContainText("Cell biology", {
      timeout: 20_000,
    });
    expect(calls).toBeGreaterThanOrEqual(3);
  });

  test("the WhatsApp page shows no sample cards and a malformed summary id never hits the API", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "SumWhatsapp");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);

    const summaryCalls: string[] = [];
    page.on("request", (request) => {
      if (request.url().startsWith(API_URL) && /\/summaries\/ws-\d+/.test(request.url())) {
        summaryCalls.push(request.url());
      }
    });

    await gotoApp(page, "/whatsapp-summaries");
    // No mock cards: the page is either the honest "not live / no groups" state or real data.
    await expect(
      page.getByTestId("whatsapp-disabled").or(page.getByTestId("whatsapp-no-groups")),
    ).toBeVisible();
    await expect(page.getByTestId("whatsapp-sample-open")).toHaveCount(0);

    // Even if someone opens the sample id directly, the page shows its error state locally.
    await gotoApp(page, "/summaries/ws-2");
    await expect(page.getByRole("alert")).toBeVisible();
    expect(summaryCalls, "no API request for a non-numeric summary id").toEqual([]);
  });

  test("the quiz list shows the real question count the API sends", async ({ page }) => {
    const user = await registerUser(page.request, "QuizCount");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await page.route(new RegExp(`${API_URL}/quizzes$`), (route) =>
      route.fulfill({
        status: 200,
        contentType: "application/json",
        headers: { "access-control-allow-origin": "*" },
        body: JSON.stringify({
          data: [
            { id: 1, title: "Counted quiz", status: "ready", summary_id: null, questions_count: 3, attempts_count: 0 },
          ],
        }),
      }),
    );
    await gotoApp(page, "/study");
    await page.getByRole("tab", { name: "Quiz" }).click();
    await expect(page.getByText("Counted quiz")).toBeVisible();
    await expect(page.getByText("3 questions")).toBeVisible();
    await expect(page.getByText("0 questions")).toHaveCount(0);
  });

  test("hard reloads keep the body on a phone viewport too", async ({ page }) => {
    const user = await registerUser(page.request, "SumReloadPhone");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.mobile);
    await signInWithToken(page, user.token);

    for (let i = 0; i < 4; i += 1) {
      await gotoApp(page, `/summaries/${summary_id}`);
      await expect(page.locator("[contenteditable]").first()).toContainText("Cell biology", {
        timeout: 15_000,
      });
    }
    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth > document.documentElement.clientWidth,
    );
    expect(overflow, "no horizontal page scroll at 390px").toBe(false);
  });

  test("the list shows a ready summary as Completed with its real duration", async ({ page }) => {
    const user = await registerUser(page.request, "SumList");
    seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, "/summaries");

    const card = page.getByText("Cell biology").first();
    await expect(card).toBeVisible();
    await expect(page.getByText(/Completed/i).first()).toBeVisible();
    await expect(page.getByText(/Processing/i)).toHaveCount(0);
    await expect(page.getByText(/27 min/)).toBeVisible();
    await expect(page.getByText(/\b0 min/)).toHaveCount(0);
  });

  test("markdown tables and chemistry notation render as real elements", async ({ page }) => {
    const user = await registerUser(page.request, "SumMath");
    const table = seed(user.id, "table");
    const math = seed(user.id, "math");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);

    await gotoApp(page, `/summaries/${table.summary_id}`);
    const body = page.locator("[contenteditable]").first();
    await expect(body.locator("table")).toHaveCount(1);
    await expect(body.locator("td")).toHaveCount(4);

    await gotoApp(page, `/summaries/${math.summary_id}`);
    const text = page.locator("[contenteditable]").first();
    await expect(text.locator("sub").first()).toBeVisible();
    await expect(text).not.toContainText("$H_2O$");
    await expect(text).toContainText("→");
    // Nested LaTeX with underscores must render as subscripts, never as raw or garbled text.
    await expect(text).not.toContainText("\\text");
    await expect(text).toContainText("C6H12O6");
    expect(await text.locator("sub").count()).toBeGreaterThanOrEqual(6);
    // A plain price is left exactly as written.
    await expect(text).toContainText("$5 or $6");
  });
});

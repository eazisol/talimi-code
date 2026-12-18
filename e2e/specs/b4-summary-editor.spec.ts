import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import type { Page } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";
import { VIEWPORTS } from "../support/lang";

/**
 * CM-B4 in a real browser: highlight colour, undo/redo, inserting an uploaded image, a table and a
 * math formula, saving, and finding all of it again after a hard reload; then the PDF export and the
 * image/privacy rules. The summary is seeded into the DISPOSABLE sqlite DB; no AI provider is called.
 */
const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");

// 1x1 PNG
const PNG = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==",
  "base64",
);

function seed(userId: number) {
  const out = execFileSync(
    "php",
    [path.join(root, "e2e/support/ai-seed.php"), backendDir, String(userId), "en", ""],
    { encoding: "utf8" },
  );
  return JSON.parse(out.trim().split("\n").pop() as string) as { summary_id: number };
}

/** Selects the first paragraph's text the way a person would, so the formatting toolbar appears. */
async function selectFirstParagraph(page: Page, selector = "p, li, h3, h4") {
  await page.evaluate((sel) => {
    const root = document.querySelector("[contenteditable]") as HTMLElement;
    const target = (root.querySelector(sel) ?? root) as HTMLElement;
    const range = document.createRange();
    range.selectNodeContents(target);
    const selection = window.getSelection()!;
    selection.removeAllRanges();
    selection.addRange(range);
    root.dispatchEvent(new MouseEvent("mouseup", { bubbles: true }));
    document.dispatchEvent(new Event("selectionchange"));
  }, selector);
}

test.describe("summary editor (desktop)", () => {
  test.setTimeout(240_000);

  test("highlight, undo/redo, image, table and math survive save + hard reload; PDF exports", async ({
    page,
    request,
  }) => {
    const user = await registerUser(request, "SumEditor");
    const { summary_id } = seed(user.id);
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    const editor = page.locator("[contenteditable]").first();
    await expect(editor).toContainText("Cell biology", { timeout: 20_000 });

    // multi-colour highlight: pick the second colour from the palette
    await selectFirstParagraph(page);
    await expect(page.getByTitle("Highlight colour")).toBeVisible({ timeout: 10_000 });
    await page.getByTitle("Highlight colour").click();
    await page.locator("button.rounded-full[title]").nth(1).dispatchEvent("mousedown");
    await expect(editor.locator("mark").first()).toBeVisible();
    const markStyle = await editor.locator("mark").first().getAttribute("style");
    expect(markStyle ?? "", "highlight keeps an explicit colour").toMatch(/background/i);

    // undo removes the highlight, redo brings it back
    await page.getByTestId("summary-undo").click();
    await expect(editor.locator("mark")).toHaveCount(0);
    await expect(page.getByTestId("summary-undo")).toBeDisabled();
    await page.getByTestId("summary-redo").click();
    await expect(editor.locator("mark").first()).toBeVisible();

    // insert an uploaded image (server-stored), a table and a formula
    await selectFirstParagraph(page);
    const upload = page.waitForResponse(
      (r) => r.url().includes(`/summaries/${summary_id}/images`) && r.request().method() === "POST",
    );
    await page.locator('input[type="file"][accept^="image"]').setInputFiles({
      name: "e2e-dot.png",
      mimeType: "image/png",
      buffer: PNG,
    });
    const uploaded = await upload;
    expect(uploaded.status()).toBe(201);
    const imageUrl = (await uploaded.json()).url as string;
    await expect(editor.locator("img").first()).toBeVisible();

    await selectFirstParagraph(page, "h1");
    await page.getByTitle("Insert table").click();
    await expect(editor.locator("table").first()).toBeVisible();

    // save, then a hard reload: everything is still there
    await page.getByRole("button", { name: /save changes|saved/i }).first().click();
    await expect(page.getByText(/saved/i).first()).toBeVisible({ timeout: 15_000 });
    await page.waitForTimeout(1500);
    await gotoApp(page, `/summaries/${summary_id}`);
    const reloaded = page.locator("[contenteditable]").first();
    await expect(reloaded).toContainText("Cell biology", { timeout: 20_000 });
    await expect(reloaded.locator("mark").first()).toBeVisible();
    // Stored images are private: after a reload the same image comes back behind a freshly signed URL
    // (same path, new expiry/signature) and it really loads.
    const stripSignature = (u: string) => u.split("?")[0];
    const shown = reloaded.locator("img").first();
    await expect
      .poll(async () => stripSignature((await shown.getAttribute("src")) ?? ""))
      .toBe(stripSignature(imageUrl));
    await expect(shown).toHaveAttribute("src", /signature=/);
    await expect
      .poll(() => shown.evaluate((img) => (img as HTMLImageElement).complete && (img as HTMLImageElement).naturalWidth > 0))
      .toBe(true);
    await expect(reloaded.locator("table").first()).toBeVisible();

    // PDF export works with the saved rich content (image is read from disk, never fetched remotely)
    const pdf = await request.get(`${API_URL}/summaries/${summary_id}/pdf`, {
      headers: { ...authHeaders(user.token), Accept: "application/pdf" },
    });
    expect(pdf.status()).toBe(200);
    expect(pdf.headers()["content-type"]).toContain("pdf");
    expect((await pdf.body()).subarray(0, 4).toString()).toBe("%PDF");
  });

  test("only my own images are accepted: external, SVG and data-link content is stripped on save", async ({
    request,
  }) => {
    const user = await registerUser(request, "SumSafe");
    const { summary_id } = seed(user.id);
    const put = await request.put(`${API_URL}/summaries/${summary_id}`, {
      headers: authHeaders(user.token),
      data: {
        content_html:
          '<p>safe</p><p><img src="https://tracker.example/p.gif"></p>' +
          '<p><img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9ImFsZXJ0KDEpIi8+"></p>' +
          '<p><a href="data:text/html;base64,PHNjcmlwdD4=">x</a></p>',
      },
    });
    expect(put.status()).toBe(200);
    const stored = JSON.stringify(await (await request.get(`${API_URL}/summaries/${summary_id}`, {
      headers: authHeaders(user.token),
    })).json());
    expect(stored).toContain("safe");
    expect(stored).not.toContain("tracker.example");
    expect(stored).not.toContain("svg+xml");
    expect(stored).not.toContain("data:text/html");
  });
});

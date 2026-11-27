// e2e-phase: base
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  signInWithToken,
  test,
} from "../support/fixtures";
import { LANGS, VIEWPORTS, horizontalOverflow, setAccountLocale } from "../support/lang";
import { phpEval, seedReadyLecture } from "../support/roles";

/**
 * Client decision 2026-11-27 (#10): "Beautify" is standard (client-side) formatting. It must not call any AI
 * endpoint, must not claim to be AI, and must keep tables, images, formulas and right-to-left text intact
 * through save, reload and PDF export.
 */
const MESSY = [
  "<p>## Cell structure</p>",
  "<p>- the nucleus</p>",
  "<p>- the membrane</p>",
  "<p>This is **important** and *subtle* text.</p>",
  "<table><thead><tr><th>Part</th><th>Role</th></tr></thead><tbody><tr><td>Nucleus</td><td>DNA</td></tr></tbody></table>",
  "<p>Water is $H_2O$ and a product $a*b*c$ stays.</p>",
  "<p>الخلية هي وحدة الحياة الأساسية</p>",
].join("");

for (const lang of LANGS) {
  test(`${lang.code}: Beautify cleans formatting without any AI call and survives save, reload and PDF`, async ({
    page,
    request,
  }) => {
    test.setTimeout(180_000);
    const user = await registerUser(request, `Beautify${lang.code}`);
    await setAccountLocale(request, user.token, lang.code);
    const seeded = seedReadyLecture(user.id, { title: `Beautify ${lang.code}`, markdown: "# Beautify\n\nx" });
    phpEval(
      `App\\Models\\Summary::whereKey($args['id'])->update(['content_html' => $args['html']]); echo json_encode(true);`,
      { id: seeded.summaryId, html: MESSY },
    );

    const calls: string[] = [];
    page.on("request", (r) => {
      if (r.url().startsWith(API_URL)) calls.push(`${r.method()} ${r.url().slice(API_URL.length)}`);
    });

    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, `/summaries/${seeded.summaryId}`);
    const editor = page.locator("[contenteditable]").first();
    await expect(editor).toContainText("Cell structure", { timeout: 20_000 });

    const button = page.getByTestId("summary-beautify");
    await expect(button).toBeVisible();
    const label = await button.innerText();
    expect(label, "the button itself makes no AI claim").not.toMatch(/AI|GPT|artificial|ذكاء|בינה/i);
    // the hint states plainly that no AI is involved
    const hint = (await button.getAttribute("title")) ?? "";
    expect(hint).toMatch(
      { en: /No AI is used/, ar: /لا يُستخدم الذكاء الاصطناعي/, he: /לא נעשה שימוש בבינה מלאכותית/ }[lang.code],
    );

    calls.length = 0;
    await button.click();

    // converted to real semantic markup
    await expect(editor.locator("ul li")).toHaveCount(2);
    await expect(editor.locator("h3, h4").first()).toContainText("Cell structure");
    await expect(editor.locator("strong")).toContainText("important");
    await expect(editor.locator("em")).toContainText("subtle");
    // untouched: table, formula, RTL text
    await expect(editor.locator("table tbody td").first()).toHaveText("Nucleus");
    await expect(editor.locator("sub").first()).toHaveText("2"); // $H_2O$ shown as H2O with a subscript
    await expect(editor).toContainText("a*b*c"); // the asterisks inside a formula are not turned into italics
    const rtl = editor.locator("p, li, div").filter({ hasText: "الخلية" }).first();
    await expect(rtl).toHaveCSS("direction", "rtl");
    await expect(editor.locator("li").first()).toHaveCSS("direction", "ltr");

    // Beautify alone talks to no server at all
    expect(calls.filter((c) => !c.startsWith("GET")), `no write/AI call from Beautify: ${calls}`).toEqual([]);
    expect(calls.join(" ")).not.toMatch(/ai|assistant|gemini|openai|ask/i);

    // save, then hard reload
    await page.getByRole("button", { name: /./ }).filter({ has: page.locator("svg.lucide-save") }).first().click();
    await expect.poll(async () => (await request.get(`${API_URL}/summaries/${seeded.summaryId}`, { headers: authHeaders(user.token) })).status()).toBe(200);
    await page.waitForTimeout(1500);
    await gotoApp(page, `/summaries/${seeded.summaryId}`);
    const reloaded = page.locator("[contenteditable]").first();
    await expect(reloaded.locator("ul li")).toHaveCount(2, { timeout: 20_000 });
    await expect(reloaded.locator("table tbody td").first()).toHaveText("Nucleus");
    await expect(reloaded.locator("sub").first()).toHaveText("2");
    await expect(reloaded).toContainText("a*b*c");
    await expect(reloaded.locator("strong")).toContainText("important");

    // the stored copy has it too, and PDF export still works
    const stored = await (await request.get(`${API_URL}/summaries/${seeded.summaryId}`, { headers: authHeaders(user.token) })).json();
    const html = JSON.stringify(stored);
    expect(html).toContain("<table");
    expect(html).toMatch(/<sub>2<\/sub>|H_2O/);
    const pdf = await request.get(`${API_URL}/summaries/${seeded.summaryId}/pdf`, { headers: { ...authHeaders(user.token), Accept: "application/pdf" } });
    expect(pdf.status()).toBe(200);
    expect(pdf.headers()["content-type"]).toContain("pdf");
    expect((await pdf.body()).subarray(0, 4).toString()).toBe("%PDF");

    // phone layout of the toolbar
    await page.setViewportSize(VIEWPORTS.mobile);
    await gotoApp(page, `/summaries/${seeded.summaryId}`);
    await expect(page.getByTestId("summary-beautify")).toBeVisible({ timeout: 20_000 });
    expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
    await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
  });
}

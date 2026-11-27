// e2e-phase: base
import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { LANGS, setAccountLocale } from "../support/lang";
import { createAdmin, createStudent, phpEval } from "../support/roles";

/**
 * The admin dashboard's moderation queue shows the report type, status and age. Those used to be the
 * backend's English strings (e.g. "Thread", "open", "2 minutes ago") in every language.
 */
const EXPECT = {
  en: { type: "Thread", status: "Open", age: /ago|just now/i },
  ar: { type: "موضوع", status: "مفتوح", age: /قبل|الآن/ },
  he: { type: "דיון", status: "פתוח", age: /לפני|הרגע/ },
} as const;

for (const lang of LANGS) {
  test(`moderation queue type, status and age are translated (${lang.code})`, async ({ request, page }) => {
    const admin = await createAdmin(request, `Mod-${lang.code}`);
    const reporter = await createStudent(request, `ModRep-${lang.code}`);
    phpEval(
      `App\\Models\\ForumReport::create(['user_id' => $args['u'], 'target_type' => 'thread', 'target_id' => 910000, 'target_title' => 'E2E mod report', 'reason' => 'spam', 'status' => 'open']); echo json_encode(true);`,
      { u: reporter.id },
    );
    await setAccountLocale(request, admin.token, lang.code);
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin");
    const card = page.locator("div.space-y-3 > div", { hasText: "E2E mod report" }).first();
    await expect(card).toBeVisible();
    const text = await card.innerText();
    expect(text).toContain(EXPECT[lang.code].type);
    expect(text).toContain(EXPECT[lang.code].status);
    expect(text).toMatch(EXPECT[lang.code].age);
    if (lang.code !== "en") {
      expect(text).not.toMatch(/\bThread\b|\bopen\b|minutes? ago/i);
    }
  });
}

// e2e-phase: base
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, registerUser, shot, signInWithToken, test, uniqueSuffix } from "../support/fixtures";
import { LANGS, horizontalOverflow, setAccountLocale } from "../support/lang";

/**
 * Feature #55 (dashboard layout & cards): the dashboard must not scroll sideways on phones in
 * any language. Checks 375/390/768/desktop x en/ar/he with real data on the page, and names the
 * offending element when it fails.
 */
const WIDTHS = [
  { name: "375", width: 375, height: 812 },
  { name: "390", width: 390, height: 844 },
  { name: "768", width: 768, height: 1024 },
  { name: "desktop", width: 1280, height: 800 },
] as const;

async function offenders(page: import("@playwright/test").Page) {
  return page.evaluate(() => {
    const vw = window.innerWidth;
    const out: string[] = [];
    for (const el of Array.from(document.querySelectorAll<HTMLElement>("body *"))) {
      const r = el.getBoundingClientRect();
      if (r.width === 0 || r.height === 0) continue;
      if (r.right > vw + 0.5 || r.left < -0.5) {
        out.push(`${el.tagName.toLowerCase()}.${String(el.className).slice(0, 80)} L${r.left.toFixed(1)} R${r.right.toFixed(1)} "${(el.textContent ?? "").trim().slice(0, 30)}"`);
      }
    }
    return out.slice(0, 15);
  });
}

for (const lang of LANGS) {
  for (const vp of WIDTHS) {
    test(`dashboard ${lang.code} @ ${vp.name}: no horizontal overflow`, async ({ page, request }) => {
      await page.setViewportSize({ width: vp.width, height: vp.height });
      const user = await registerUser(request, `Dash-${lang.code}-${vp.name}`);
      await setAccountLocale(request, user.token, lang.code);
      const s = uniqueSuffix();
      await request.post(`${API_URL}/courses`, { headers: authHeaders(user.token), data: { name: `Dash Course ${s}` } });
      await request.post(`${API_URL}/decks`, { headers: authHeaders(user.token), data: { name: `Dash Deck ${s}` } });
      // Rich data (long titles/names, sessions, full week) so every card is at its widest.
      // Only the browser's view of GET /dashboard and GET /sessions is replaced; nothing is stored.
      const long = lang.code === "en" ? "Introduction to Molecular Biology and Genetics, Lecture 12: Transcription Regulation" : lang.code === "ar" ? "مقدمة في علم الأحياء الجزيئي والوراثة المحاضرة الثانية عشرة تنظيم النسخ الجيني" : "מבוא לביולוגיה מולקולרית וגנטיקה הרצאה שתים עשרה ויסות שעתוק גנטי";
      await page.route(/\/api\/v1\/dashboard(\?.*)?$/, async (route) => {
        const days = ["a", "b", "c", "d", "e", "f", "g"].map((l, i) => ({ label: l, date: `2026-11-0${i + 1}`, done: i % 2 === 0 }));
        await route.fulfill({
          json: {
            data: {
              greeting_name: long, streak: 12, streak_longest: 40, week_days: days,
              weekly_goal: { target_minutes: 120, completed_minutes: 45 },
              counts: { summaries: 123, flashcards_due: 4567, quizzes: 89, upcoming_sessions: 12 },
              recent_summaries: [1, 2, 3].map((n) => ({ id: n, title: `${long} ${n}`, course: { id: 1, name: long } })),
              courses: [1, 2, 3].map((n) => ({ id: n, name: `${long} ${n}`, summaries_count: 1234 })),
            },
          },
        });
      });
      await signInWithToken(page, user.token);
      await gotoApp(page, "/dashboard");
      await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
      await expect(page.locator("main [aria-busy='true']")).toHaveCount(0);
      const overflow = await horizontalOverflow(page);
      const bad = overflow > 0 ? await offenders(page) : [];
      await shot(page, `dashboard-${lang.code}-${vp.name}`);
      expect(overflow, `overflow ${overflow}px; offenders:\n${bad.join("\n")}`).toBeLessThanOrEqual(0);
    });
  }
}

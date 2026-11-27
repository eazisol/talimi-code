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
import {
  loadDictionaries,
  seedLecture,
  seedSummary,
  setUploadsUsed,
  wav,
  type Dicts,
} from "../support/b5-ai-helpers";

/**
 * Batch 5 (Agent A): friendly lecture-failure messages from the stable failure_code, retry UI,
 * and the quota / limiter messages. Local AI stub + disposable DB only.
 */

let dict: Dicts;
test.beforeAll(async () => {
  dict = await loadDictionaries();
});

const RAW_500 = "Gemini summarization failed (HTTP 500)";
const LANGS: LangCode[] = ["en", "ar", "he"];

async function lectureApi(page: Page, token: string, id: number) {
  const res = await page.request.get(`${API_URL}/lectures/${id}`, { headers: authHeaders(token) });
  expect(res.status()).toBe(200);
  return (await res.json()).lecture as { failure_code: string | null; failure_reason: string };
}

test.describe("API: failure_code is additive and the raw text is kept", () => {
  test("each known category maps to a stable code", async ({ page }) => {
    const user = await registerUser(page.request, "B5Codes");
    const cases: Array<[string, string]> = [
      ["Processing took too long and was stopped. You can retry this lecture.", "timeout"],
      [RAW_500, "provider_unavailable"],
      ["Gemini returned an empty summary", "provider_blocked"],
      ["Gemini daily quota reached for this project", "quota"],
      ["Gemini transcription failed (HTTP 400): Invalid argument", "invalid_file"],
      ["Something unexpected", "processing_failed"],
    ];
    for (const [reason, code] of cases) {
      const id = seedLecture(user.id, { status: "failed", title: "L", failure: reason });
      const lecture = await lectureApi(page, user.token, id);
      expect(lecture.failure_code, reason).toBe(code);
      expect(lecture.failure_reason).toBe(reason);
    }
  });
});

for (const lang of LANGS) {
  for (const viewport of ["desktop", "mobile"] as const) {
    test.describe(`Failed lecture shows a translated friendly message (${lang}, ${viewport})`, () => {
      test.use({ viewport: VIEWPORTS[viewport] });

      test("no raw provider text, Continue puts it back in the queue", async ({ page }) => {
        const user = await registerUser(page.request, `B5Fail-${lang}-${viewport}`);
        const id = seedLecture(user.id, {
          status: "failed",
          title: "Failed one",
          failure: RAW_500,
        });
        await setAccountLocale(page.request, user.token, lang);
        await setGuestLang(page, lang);
        await signInWithToken(page, user.token);
        await gotoApp(page, "/summaries");

        const t = dict[lang];
        const region = page.getByRole("region", { name: t.pending.ariaLabel });
        await expect(region).toBeVisible();
        const friendly = t.lectureErrors.provider_unavailable as string;
        await expect(region.getByText(friendly)).toBeVisible();
        await expect(region).not.toContainText("Gemini");
        await expect(region).not.toContainText("HTTP 500");
        const overflow = await page.evaluate(
          () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);
        await shot(page, `b5-ai-failed-${lang}-${viewport}`);

        await region.getByRole("button", { name: t.pending.continue }).click();
        await expect
          .poll(async () => {
            const res = await page.request.get(`${API_URL}/lectures/${id}`, {
              headers: authHeaders(user.token),
            });
            return (await res.json()).lecture.processing_state as string;
          })
          .not.toBe("failed");
      });
    });
  }
}

test.describe("Quota and limiter messages", () => {
  for (const lang of LANGS) {
    test(`${lang.toUpperCase()}: free-plan upload cap shows the limit-reached text and the API refuses with QUOTA_EXCEEDED`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `B5Quota-${lang}`);
      setUploadsUsed(user.id, 3);
      await setAccountLocale(page.request, user.token, lang);
      await setGuestLang(page, lang);
      await signInWithToken(page, user.token);
      await page.setViewportSize(VIEWPORTS.desktop);
      await gotoApp(page, "/record");

      // Free plan = weekly allowance (client decision 2026-11-27): the page says all 3 lectures of the week are used and
      // when the allowance renews, in the account's language.
      const used = {
        en: /You have used all 3 lectures this week/,
        ar: /لقد استخدمت جميع محاضراتك الـ 3 هذا الأسبوع/,
        he: /ניצלתם את כל 3 ההרצאות השבוע/,
      }[lang];
      await expect(page.getByText(used).first()).toBeVisible();
      await shot(page, `b5-ai-quota-${lang}`);

      const res = await page.request.post(`${API_URL}/lectures`, {
        headers: authHeaders(user.token),
        multipart: {
          lecture_no: "1",
          audio: { name: "a.wav", mimeType: "audio/wav", buffer: wav(2) },
        },
      });
      expect(res.status(), await res.text()).toBe(403);
      expect((await res.json()).code).toBe("QUOTA_EXCEEDED");
    });
  }

  for (const lang of LANGS) {
    test(`${lang.toUpperCase()}: the per-user AI limiter shows a wait message in Ask AI`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `B5Limit-${lang}`);
      await setAccountLocale(page.request, user.token, lang);
      const { summary_id } = seedSummary(user.id, lang);
      // Use up the 10 calls/minute the AI limiter allows, straight over HTTP.
      for (let i = 0; i < 10; i++) {
        const ok = await page.request.post(`${API_URL}/ask`, {
          headers: authHeaders(user.token),
          data: { summary_id, question: `Q${i}` },
        });
        expect(ok.status(), `call ${i}`).toBe(200);
      }
      await setGuestLang(page, lang);
      await signInWithToken(page, user.token);
      await page.setViewportSize(VIEWPORTS.desktop);
      await gotoApp(page, `/summaries/${summary_id}`);

      const t = dict[lang].summaryEditor;
      void t;
      // Ask AI is a persistent side panel (CM-B3-01): open it, send with Enter
      await page
        .getByRole("button", { name: dict[lang].aiPanel.openPanel, exact: true })
        .first()
        .click();
      const dialog = page.getByTestId("ask-ai-panel");
      await expect(dialog).toBeVisible();
      const input = dialog.getByRole("textbox").last();
      await input.fill(lang === "en" ? "Explain" : lang === "ar" ? "اشرح" : "הסבר");
      await input.press("Enter");
      const alert = dialog.getByRole("alert");
      await expect(alert).toBeVisible();
      await expect(alert).not.toContainText(/Too Many|throttle|429/i);
      await shot(page, `b5-ai-limiter-${lang}`);
    });
  }
});

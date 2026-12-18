// e2e-phase: base
import type { APIRequestContext, Page } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, test } from "../support/fixtures";
import { createMentor, createStudent } from "../support/roles";
import { LANGS, horizontalOverflow, type LangCode } from "../support/lang";
import { closeOpenedContexts, openAs } from "../support/b5-mentor-helpers";
import { loadAppDict, type AppDictAny } from "../support/app-dict";

/**
 * The chat screens (student /messages, provider /mentor/messages) must never scroll sideways on a phone or
 * tablet, even with a very long provider name, a very long unbroken word and a long link in the thread.
 * Names the offending element when it fails.
 */
const WIDTHS = [375, 390, 768] as const;
const LONG_LABEL = "VeryLongProviderNameThatKeepsGoingAndGoing";
const LONG_WORD = "Supercalifragilisticexpialidocious".repeat(4);
const LONG_LINK = "https://zoom.us/j/123456789012345678901234567890?pwd=abcdefghijklmnopqrstuvwxyz0123456789";

let dict: Record<"en" | "ar" | "he", AppDictAny>;
test.beforeAll(async () => {
  dict = await loadAppDict();
});
test.afterEach(() => closeOpenedContexts());

async function offenders(page: Page) {
  return page.evaluate(() => {
    const vw = window.innerWidth;
    const out: string[] = [];
    for (const el of Array.from(document.querySelectorAll<HTMLElement>("body *"))) {
      const r = el.getBoundingClientRect();
      if (r.width === 0 || r.height === 0 || !el.offsetParent) continue;
      if (r.right > vw + 0.5 || r.left < -0.5) {
        out.push(
          `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 70)} L${r.left.toFixed(1)} R${r.right.toFixed(1)} w${r.width.toFixed(1)} "${(el.textContent ?? "").trim().slice(0, 25)}"`,
        );
      }
    }
    return out.slice(0, 12);
  });
}

async function seedThread(request: APIRequestContext) {
  const mentor = await createMentor(request, { label: LONG_LABEL });
  const student = await createStudent(request, "ChatOverflowStudent");
  const start = await request.post(`${API_URL}/conversations`, {
    headers: authHeaders(student.token),
    data: { mentor: mentor.slug, subject: "A fairly long conversation subject line for the chat header", body: "Hello there" },
  });
  expect(start.status(), await start.text()).toBe(201);
  const id = (await start.json()).data.id as number;
  for (const body of [LONG_WORD, `Meeting link for our session: ${LONG_LINK}`, "short reply"]) {
    const res = await request.post(`${API_URL}/conversations/${id}/messages`, {
      headers: authHeaders(mentor.token),
      data: { body },
    });
    expect(res.status()).toBe(201);
  }
  return { mentor, student };
}

for (const lang of LANGS) {
  for (const width of WIDTHS) {
    test(`chat ${lang.code} @ ${width}: no horizontal overflow, input and navigation usable`, async ({
      browser,
      request,
    }) => {
      test.setTimeout(180_000);
      const { mentor, student } = await seedThread(request);
      const code = lang.code as LangCode;
      const t = dict[code];
      for (const who of ["student", "mentor"] as const) {
        const user = who === "student" ? student : mentor;
        const page = await openAs(browser, user, {
          lang: code,
          viewport: { width, height: 800 },
          request,
        });
        await page.goto(who === "student" ? "/messages" : "/mentor/messages");
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);

        // conversation list
        const counterpart = who === "student" ? mentor.name : student.name;
        await expect(page.getByText(counterpart).first()).toBeVisible();
        let overflow = await horizontalOverflow(page);
        expect(overflow, `${who} list: ${overflow}px\n${(await offenders(page)).join("\n")}`).toBeLessThanOrEqual(0);

        // open the thread
        await page.getByText(counterpart).first().click();
        // the thread bubbles (the list preview of the same text is hidden once a thread is open on a phone)
        const bubble = (text: string) => page.locator("p.whitespace-pre-wrap", { hasText: text });
        await expect(bubble("short reply")).toBeVisible();
        overflow = await horizontalOverflow(page);
        expect(overflow, `${who} thread: ${overflow}px\n${(await offenders(page)).join("\n")}`).toBeLessThanOrEqual(0);

        // the composer stays usable: type, send, the message shows up, and it fits
        const box = page.locator("main input").last();
        await expect(box).toBeVisible();
        const bounds = await box.boundingBox();
        expect(bounds!.x).toBeGreaterThanOrEqual(0);
        expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(width + 0.5);
        const text = `from ${who} ${width} ${lang.code}`;
        await box.fill(text);
        await box.press("Enter");
        await expect(bubble(text)).toBeVisible();
        overflow = await horizontalOverflow(page);
        expect(overflow, `${who} after send: ${overflow}px\n${(await offenders(page)).join("\n")}`).toBeLessThanOrEqual(0);

        // below the desktop breakpoint the back-to-list button is reachable and returns to the list
        if (width < 1024) {
          const back = page.getByRole("button", { name: t.messages.back });
          await expect(back).toBeVisible();
          const b = await back.boundingBox();
          expect(b!.x).toBeGreaterThanOrEqual(0);
          expect(b!.x + b!.width).toBeLessThanOrEqual(width + 0.5);
          await back.click();
          await expect(page.getByText(counterpart).first()).toBeVisible();
          expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
        }
        // This user is done: close their browser so its chat polling stops. The test API server is single-threaded
        // (`php artisan serve`); with two pages polling the second user's list request queued for more than 15 s
        // (traced on chat he @ 768: 2-8 s per trivial call, /conversations pending).
        await page.context().close();
      }
    });
  }
}

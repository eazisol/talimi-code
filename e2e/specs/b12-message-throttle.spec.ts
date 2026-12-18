// e2e-phase: base
import { API_URL } from "../support/env";
import { authHeaders, expect, test } from "../support/fixtures";
import { createMentor, createStudent } from "../support/roles";
import { closeOpenedContexts, openAs } from "../support/b5-mentor-helpers";

/** Batch 12: 20 chat sends / minute / user; 429 is translated, keeps the draft, chat recovers. */
test.afterEach(() => closeOpenedContexts());

async function seed(request: import("@playwright/test").APIRequestContext, label: string) {
  const mentor = await createMentor(request, { label: `${label}Mentor` });
  const student = await createStudent(request, `${label}Student`);
  const start = await request.post(`${API_URL}/conversations`, {
    headers: authHeaders(student.token),
    data: { mentor: mentor.slug, body: "Hello there" },
  });
  expect(start.status(), await start.text()).toBe(201);
  const id = (await start.json()).data.id as number;
  return { mentor, student, id };
}

test("API: 20 sends pass, 21st is 429 with Retry-After and code; polling unaffected", async ({ request }) => {
  const { student, id } = await seed(request, "ThrottleApi");
  const url = `${API_URL}/conversations/${id}/messages`;
  // The conversation-start message does not go through the send route.
  for (let i = 1; i <= 20; i++) {
    const res = await request.post(url, { headers: authHeaders(student.token), data: { body: `m${i}` } });
    expect(res.status(), `send ${i}`).toBe(201);
  }
  const blocked = await request.post(url, { headers: authHeaders(student.token), data: { body: "m21" } });
  expect(blocked.status()).toBe(429);
  expect(Number(blocked.headers()["retry-after"])).toBeGreaterThan(0);
  expect((await blocked.json()).code).toBe("MESSAGE_RATE_LIMITED");
  const poll = await request.get(`${API_URL}/conversations/${id}/poll`, { headers: authHeaders(student.token) });
  expect(poll.status()).toBe(200);
});

const cases = [
  { lang: "en", text: /sending messages too fast\. Wait 7 seconds/ },
  { lang: "ar", text: /ترسل الرسائل بسرعة كبيرة\. انتظر 7 ثانية/ },
] as const;

for (const c of cases) {
  test(`UI (${c.lang}): 429 shows translated message, keeps draft, chat works afterwards`, async ({ browser, request }) => {
    const { mentor, student } = await seed(request, `ThrottleUi${c.lang}`);
    const page = await openAs(browser, student, { lang: c.lang, viewport: { width: 1280, height: 800 }, request });
    let blockOnce = true;
    await page.route("**/conversations/*/messages", async (route) => {
      if (route.request().method() === "POST" && blockOnce) {
        blockOnce = false;
        return route.fulfill({
          status: 429,
          headers: { "retry-after": "7", "access-control-allow-origin": "*", "access-control-expose-headers": "Retry-After" },
          json: { message: "You are sending messages too fast. Wait 7 seconds and try again.", code: "MESSAGE_RATE_LIMITED", retry_after: 7 },
        });
      }
      return route.continue();
    });
    await page.goto("/messages");
    await page.getByText(mentor.name).first().click();
    const box = page.locator("main input").last();
    await box.fill("keep-this-draft");
    await box.press("Enter");
    await expect(page.getByText(c.text).first()).toBeVisible();
    await expect(page.getByText(/question generator/i)).toHaveCount(0);
    await expect(box).toHaveValue("keep-this-draft");
    await box.press("Enter");
    await expect(page.locator("p.whitespace-pre-wrap", { hasText: "keep-this-draft" })).toHaveCount(1);
  });
}

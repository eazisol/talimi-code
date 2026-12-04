// e2e-phase: base
import { expect, test } from "../support/fixtures";
import { createMentor, createStudent, phpEval } from "../support/roles";
import { DESKTOP, PHONE, closeOpenedContexts, openAs } from "../support/b5-mentor-helpers";
import { zoomMeetingsSections } from "../../frontend/src/lib/i18n/zoom-meetings";
import { horizontalOverflow } from "../support/lang";

/**
 * Zoom video meetings in chat. No real Zoom: Zoom is NOT configured in the disposable backend, so this proves the
 * honest "configuration required" state, and a seeded meeting row proves the card, the status, the join gating and
 * that no Zoom link ever reaches the browser through the chat list. Mocked/seeded: never live Zoom verification.
 */
const SECRET_JOIN = "https://zoom.us/j/555000111?pwd=NEVERINCHAT";

test.afterEach(() => closeOpenedContexts());

async function seed(request: Parameters<typeof createStudent>[0], status: string) {
  const mentor = await createMentor(request, { label: "ZoomMentor" });
  const student = await createStudent(request, "ZoomStudent");
  phpEval(
    `$c = App\\Models\\Conversation::create(['student_id' => $args['s'], 'mentor_id' => $args['m'], 'mentor_profile_id' => $args['p']]);
     $z = App\\Models\\ZoomMeeting::create(['public_id' => (string) Illuminate\\Support\\Str::ulid(), 'conversation_id' => $c->id, 'provider_id' => $args['m'], 'student_id' => $args['s'], 'created_by' => $args['m'], 'kind' => 'scheduled', 'status' => $args['status'], 'topic' => 'Seeded e2e meeting', 'scheduled_at' => now()->addDays(2), 'duration_minutes' => 30, 'timezone' => 'UTC', 'zoom_meeting_id' => (string) random_int(100000000, 999999999), 'join_url' => $args['url']]);
     App\\Models\\ConversationMessage::create(['conversation_id' => $c->id, 'sender_id' => $args['m'], 'body' => 'Video meeting', 'zoom_meeting_id' => $z->id]);
     echo json_encode(true);`,
    { s: student.id, m: mentor.id, p: mentor.profileId, status, url: SECRET_JOIN },
  );
  return { mentor, student };
}

test("chat shows the meeting card; the join link is never in the chat payload; future meeting cannot be joined", async ({
  browser,
  request,
}) => {
  const { mentor, student } = await seed(request, "scheduled");
  const t = zoomMeetingsSections.en.zoomMeetings;
  const page = await openAs(browser, student, { lang: "en", viewport: DESKTOP, request });
  const bodies: string[] = [];
  page.on("response", async (r) => {
    if (/\/conversations/.test(r.url())) bodies.push(await r.text().catch(() => ""));
  });
  await page.goto("/messages");
  await page.getByText(mentor.name).first().click();
  const card = page.getByTestId("zoom-meeting-card");
  await expect(card).toBeVisible();
  await expect(page.getByTestId("zoom-meeting-status")).toHaveText(t.status.scheduled);
  await expect(card.getByText("Seeded e2e meeting")).toBeVisible();
  await expect(page.getByTestId("zoom-join")).toBeDisabled(); // scheduled in 2 days: join window not open
  expect(bodies.join("\n")).not.toContain("NEVERINCHAT");
  expect(bodies.join("\n")).not.toContain("start_url");
});

test("provider sees the video button; with Zoom unconfigured the dialog says so and creates nothing", async ({
  browser,
  request,
}) => {
  const { mentor } = await seed(request, "scheduled");
  const t = zoomMeetingsSections.en.zoomMeetings;
  const page = await openAs(browser, mentor, { lang: "en", viewport: DESKTOP, request });
  await page.goto("/mentor/messages");
  await page.getByText("ZoomStudent", { exact: false }).first().click();
  await page.getByTestId("chat-video-button").click();
  await expect(page.getByTestId("zoom-not-configured")).toContainText(t.notConfigured);
  await expect(page.getByTestId("zoom-create")).toBeDisabled();
});

for (const lang of ["ar", "he"] as const) {
  test(`meeting card renders in ${lang} (RTL) on a phone without horizontal overflow`, async ({ browser, request }) => {
    const { mentor, student } = await seed(request, "scheduled");
    const t = zoomMeetingsSections[lang].zoomMeetings;
    const page = await openAs(browser, student, { lang, viewport: PHONE, request });
    await page.goto("/messages");
    await page.getByText(mentor.name).first().click();
    await expect(page.getByTestId("zoom-meeting-status")).toHaveText(t.status.scheduled);
    expect(await horizontalOverflow(page)).toBe(0);
  });
}

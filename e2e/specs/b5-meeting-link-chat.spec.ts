// e2e-phase: base
import type { APIRequestContext } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, note, test } from "../support/fixtures";
import { createMentor, createStudent } from "../support/roles";
import { mentorPagesSections } from "../../frontend/src/lib/i18n/mentor-pages";
import { socialSections } from "../../frontend/src/lib/i18n/social";
import { horizontalOverflow } from "../support/lang";
import {
  PHONE,
  bookViaApi,
  closeOpenedContexts,
  openAs,
  sessionAction,
  slotDays,
} from "../support/b5-mentor-helpers";

/**
 * G1: the provider manually shares a session's meeting link with the student in the internal chat.
 * Nothing is sent automatically; the student gets a clickable link.
 */
const LINK = "https://zoom.us/j/987654321?pwd=talimi";
const mp = mentorPagesSections.en.mentorSessions;
const ss = socialSections.en.sessions;

test.afterEach(() => closeOpenedContexts());

async function acceptedSession(request: APIRequestContext) {
  const mentor = await createMentor(request, { label: "LinkMentor" });
  const student = await createStudent(request, "LinkStudent");
  const day = (await slotDays(request, mentor.slug, 14)).find((d) => d.slots.length > 0)!;
  const book = await bookViaApi(request, student.token, mentor.slug, day.date, day.slots[0], {
    topic: "Link topic",
  });
  expect(book.status(), await book.text()).toBeLessThan(300);
  const id = (await book.json()).data.id as number;
  expect((await sessionAction(request, mentor.token, id, "accept")).status()).toBeLessThan(300);
  return { mentor, student, id };
}

const chatBodies = async (request: APIRequestContext, token: string) => {
  const list = (await (await request.get(`${API_URL}/conversations`, { headers: authHeaders(token) })).json()).data as {
    id: number;
  }[];
  const bodies: string[] = [];
  for (const c of list) {
    const thread = await (await request.get(`${API_URL}/conversations/${c.id}`, { headers: authHeaders(token) })).json();
    for (const m of thread.data.messages) bodies.push(m.body as string);
  }
  return bodies;
};

test("provider shares a pasted https link; the student sees a working clickable link", async ({
  browser,
  request,
}) => {
  const { mentor, student } = await acceptedSession(request);

  // accepting posted nothing into the chat and made up no link
  expect(await chatBodies(request, student.token)).toEqual([]);
  const sessions = (await (await request.get(`${API_URL}/sessions?scope=mentor`, { headers: authHeaders(mentor.token) })).json()).data;
  expect(sessions[0].meeting_url).toBeNull();

  // the student sees "pending" instead of a broken Join button
  const studentPage = await openAs(browser, student, { request });
  await studentPage.goto("/sessions");
  await expect(studentPage.getByText(ss.meetingPending)).toBeVisible();
  await expect(studentPage.getByRole("link", { name: ss.join })).toHaveCount(0);

  const page = await openAs(browser, mentor, { request });
  await page.goto("/mentor/sessions");
  // no real link yet: a clear pending state, no Join button
  await expect(page.getByText(mp.meetingPending)).toBeVisible();
  await expect(page.getByRole("link", { name: mp.join })).toHaveCount(0);
  await page.getByRole("button", { name: mp.shareLink }).click();
  const dialog = page.getByRole("dialog");
  await expect(dialog.getByText(mp.shareTitle)).toBeVisible();
  await expect(dialog.getByLabel(mp.linkLabel)).toHaveValue("");

  // not https: refused, nothing sent
  await dialog.getByLabel(mp.linkLabel).fill("http://zoom.us/j/1");
  await dialog.getByRole("button", { name: mp.shareSend }).click();
  await expect(dialog.getByText(mp.linkInvalid)).toBeVisible();
  expect(await chatBodies(request, student.token)).toEqual([]);

  await dialog.getByLabel(mp.linkLabel).fill(LINK);
  await dialog.getByRole("button", { name: mp.shareSend }).click();
  await expect(page.getByText(mp.linkShared.replace("{name}", student.name))).toBeVisible();
  await expect(dialog).toHaveCount(0);

  // exactly one message, written by the provider, in the student's thread
  const bodies = await chatBodies(request, student.token);
  expect(bodies).toHaveLength(1);
  expect(bodies[0]).toContain(LINK);

  // the student opens the chat and gets a clickable link
  await studentPage.goto("/messages");
  await studentPage.getByText(mentor.name).first().click();
  const link = studentPage.locator(`a[href="${LINK}"]`);
  await expect(link).toBeVisible();
  await expect(link).toHaveAttribute("target", "_blank");
  await expect(link).toHaveAttribute("rel", /noopener/);
  await expect(link).toHaveText(LINK);

  // the session itself now carries the real link (student's Join button) and the pending badge is gone
  await studentPage.goto("/sessions");
  await expect(studentPage.locator(`a[href="${LINK}"]`).first()).toBeVisible();
  await expect(studentPage.getByText(ss.meetingPending)).toHaveCount(0);
});

test("only the session's provider can share; the API refuses everyone else", async ({ request }) => {
  const { mentor, student, id } = await acceptedSession(request);
  const other = await createMentor(request, { label: "LinkOther" });
  const outsider = await createStudent(request, "LinkOutsider");
  const post = (token: string, data: Record<string, unknown> = { meeting_url: LINK }) =>
    request.post(`${API_URL}/sessions/${id}/share-link`, { headers: authHeaders(token), data });

  expect((await post(student.token)).status()).toBe(403);
  expect((await post(other.token)).status()).toBe(403);
  expect((await post(outsider.token)).status()).toBe(403);
  expect((await request.post(`${API_URL}/sessions/${id}/share-link`, { data: {} })).status()).toBe(401);
  expect((await post(mentor.token, { meeting_url: "javascript:alert(1)" })).status()).toBe(422);
  expect((await post(mentor.token, { meeting_url: "http://zoom.us/j/1" })).status()).toBe(422);
  expect((await post(mentor.token, {})).status()).toBe(422); // the session has no link yet
  expect(await chatBodies(request, student.token)).toEqual([]);
  expect((await post(mentor.token)).status()).toBe(201);
});

for (const lang of ["ar", "he"] as const) {
  test(`${lang} phone: the share dialog is translated and the student's chat shows the link`, async ({
    browser,
    request,
  }) => {
    const t = mentorPagesSections[lang].mentorSessions;
    const { mentor, student } = await acceptedSession(request);
    // the student's chat screen before any link: its own overflow (if any) is not caused by this feature
    const studentPage = await openAs(browser, student, { lang, viewport: PHONE, request });
    await studentPage.goto("/messages");
    await studentPage.getByText(mentor.name).first().click();
    await expect(studentPage.getByText(t.shareLink)).toHaveCount(0);
    const overflowBefore = await horizontalOverflow(studentPage);
    if (overflowBefore > 0) note("chat-phone-overflow-before-link", `${lang}: ${overflowBefore}px`);

    const page = await openAs(browser, mentor, { lang, viewport: PHONE, request });
    await page.goto("/mentor/sessions");
    await page.getByRole("button", { name: t.shareLink }).click();
    const dialog = page.getByRole("dialog");
    await expect(dialog.getByText(t.shareTitle)).toBeVisible();
    await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
    expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
    await dialog.getByLabel(t.linkLabel).fill(LINK);
    await dialog.getByRole("button", { name: t.shareSend }).click();
    await expect(page.getByText(t.linkShared.replace("{name}", student.name))).toBeVisible();

    await expect(studentPage.locator(`a[href="${LINK}"]`)).toBeVisible({ timeout: 30_000 });
    // the link must not make the screen wider than it already was
    expect(await horizontalOverflow(studentPage)).toBeLessThanOrEqual(overflowBefore);
  });
}

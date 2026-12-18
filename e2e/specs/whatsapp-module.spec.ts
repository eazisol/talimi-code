// e2e-phase: fake
import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { apiAs, expectJson, runQueue, type Json } from "../support/flow-helpers";
import { ensureStub, stopStubs, stubBackendEnv, stubReset } from "../support/flow-stubs";
import { API_URL } from "../support/env";
import { createAdmin, createStudent, phpEval } from "../support/roles";

/**
 * WhatsApp module end to end against the disposable backend: no Green API call is made. The webhook is
 * posted exactly as Green API would (Bearer token), the admin approves the group and authorizes a
 * student in the browser, and the student's summary is written by fake Gemini through the real queue worker.
 */
const TOKEN = "e2e-webhook-token";
const WORKER_ENV = {
  ...stubBackendEnv(),
  WHATSAPP_INTEGRATION_ENABLED: "true",
  GREEN_API_ID_INSTANCE: "1100000000",
  GREEN_API_TOKEN: "e2e-not-a-real-token",
  GREEN_API_WEBHOOK_SECRET: TOKEN,
};

function webhook(chatId: string, id: string, text: string) {
  return {
    typeWebhook: "incomingMessageReceived",
    timestamp: Math.floor(Date.now() / 1000),
    idMessage: id,
    senderData: { chatId, sender: "15550001111@c.us", senderName: "Private Person" },
    messageData: { typeMessage: "textMessage", textMessageData: { textMessage: text } },
  };
}

test.describe("WhatsApp module", () => {
  test.setTimeout(300_000);
  test.beforeAll(async () => {
    await ensureStub("gemini");
  });
  test.afterAll(() => stopStubs());
  test.beforeEach(async () => {
    await stubReset("gemini");
  });

  test("webhook auth, admin approval, authorized student and summary", async ({ page, request, browser }) => {
    const admin = await createAdmin(request, "WaAdmin");
    const student = await createStudent(request, "WaStudent");
    const outsider = await createStudent(request, "WaOutsider");
    const chatId = `e2e${Date.now()}@g.us`;
    phpEval(
      `App\\Models\\WhatsAppGroup::create(['chat_id' => $args['chat'], 'name' => 'E2E Biology Group', 'member_count' => 3, 'admin_approved' => false, 'active' => false]); echo json_encode(true);`,
      { chat: chatId },
    );

    // Webhook: wrong or missing token is refused, an unapproved group is not stored.
    const hook = `${API_URL}/webhooks/whatsapp`;
    expect((await request.post(hook, { data: webhook(chatId, "m0", "x") })).status()).toBe(401);
    expect(
      (await request.post(hook, { data: webhook(chatId, "m0", "x"), headers: { Authorization: "Bearer wrong" } })).status(),
    ).toBe(401);
    const early = await expectJson(
      await request.post(hook, { data: webhook(chatId, "m1", "too early"), headers: { Authorization: `Bearer ${TOKEN}` } }),
      200,
    );
    expect(early.reason).toBe("group_not_approved");

    // Admin approves in the UI.
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/whatsapp");
    await expect(page.getByTestId("whatsapp-admin")).toBeVisible();
    await page.getByTestId("wa-tab-groups").click();
    const card = page.locator('[data-testid^="wa-group-"]', { hasText: "E2E Biology Group" }).first();
    await expect(card).toBeVisible();
    await card.getByRole("button", { name: /approve/i }).click();
    await expect(card.locator('[data-testid^="wa-group-status-"]')).toHaveText(/approved/i);

    // Now messages are accepted; a duplicate is ignored.
    const auth = { Authorization: `Bearer ${TOKEN}` };
    for (const [id, text] of [
      ["m2", "Reminder: the osmosis quiz is on Thursday."],
      ["m3", "Chapter 4 covers diffusion and active transport."],
    ]) {
      const r = await expectJson(await request.post(hook, { data: webhook(chatId, id, text), headers: auth }), 200);
      expect(r.ok).toBe(true);
    }
    const dup = await expectJson(await request.post(hook, { data: webhook(chatId, "m2", "again"), headers: auth }), 200);
    expect(dup.duplicate).toBe(true);

    // Admin authorizes the student in the UI.
    await card.getByTestId(/wa-manage-/).click();
    await page.getByTestId("wa-member-email").fill(student.email);
    await page.getByTestId("wa-member-add").click();
    await expect(page.locator('[data-testid^="wa-member-"]', { hasText: student.email })).toBeVisible();

    // The outsider sees nothing and cannot request a summary.
    const outsiderApi = apiAs(request, outsider.token);
    const outsiderGroups = await expectJson(await outsiderApi.get("/student/whatsapp/groups"), 200);
    expect(outsiderGroups.data).toEqual([]);
    const groupId = phpEval<number>(`echo json_encode(App\\Models\\WhatsAppGroup::where('chat_id', $args['chat'])->value('id'));`, { chat: chatId });
    const today = new Date().toISOString().slice(0, 10);
    expect((await outsiderApi.post("/student/whatsapp/summaries", { group_id: groupId, from: today, to: today })).status()).toBe(403);

    // The student generates a summary in the UI.
    const studentContext = await browser.newContext();
    const studentPage = await studentContext.newPage();
    await signInWithToken(studentPage, student.token);
    await gotoApp(studentPage, "/whatsapp-summaries");
    await expect(studentPage.getByTestId("whatsapp-study")).toBeVisible();
    await expect(studentPage.getByText("Private Person")).toHaveCount(0);
    await studentPage.getByTestId("whatsapp-generate").click();
    const run = studentPage.locator('[data-testid^="whatsapp-run-"]').first();
    await expect(run).toBeVisible();

    runQueue(WORKER_ENV); // GenerateWhatsAppSummaryJob -> lecture
    runQueue(WORKER_ENV); // ProcessLectureJob -> summary (fake Gemini)
    await expect
      .poll(
        async () => {
          const h = (await expectJson(await apiAs(request, student.token).get("/student/whatsapp/summaries"), 200)) as Json;
          return (h.data as Json[])[0]?.status;
        },
        { timeout: 90_000 },
      )
      .toBe("ready");
    await studentPage.reload();
    await expect(studentPage.getByRole("link", { name: /open summary/i }).first()).toBeVisible();
    await studentContext.close();
  });
});

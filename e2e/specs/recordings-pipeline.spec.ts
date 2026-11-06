import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
  authHeaders,
  createCourseViaApi,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
  uniqueSuffix,
} from "../support/fixtures";
import { API_URL } from "../support/env";
import { setAccountLocale, setGuestLang, VIEWPORTS, type LangCode } from "../support/lang";

/**
 * Recordings and upload pipeline (batch 4, agent A).
 *
 * No AI is involved: processing states are simulated by writing lecture rows into the
 * disposable DB with `artisan tinker`, because no queue worker / provider is running.
 */

const BACKEND = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..", "backend");

function tinker(code: string): string {
  return execFileSync("php", ["artisan", "tinker", `--execute=${code}`], {
    cwd: BACKEND,
    encoding: "utf8",
  });
}

function seedLecture(
  userId: number,
  courseId: number,
  fields: { status: string; title: string; heartbeatMinutesAgo?: number; failure?: string },
) {
  const heartbeat =
    fields.heartbeatMinutesAgo === undefined
      ? "null"
      : `now()->subMinutes(${fields.heartbeatMinutesAgo})`;
  const out = tinker(
    `$l = App\\Models\\Lecture::create(['user_id'=>${userId},'course_id'=>${courseId},'title'=>'${fields.title}','lecture_no'=>1,'language'=>'en','audio_path'=>'lectures/e2e-missing.wav','audio_mime'=>'audio/wav','audio_size'=>10,'status'=>'${fields.status}','failure_reason'=>${fields.failure ? `'${fields.failure}'` : "null"},'heartbeat_at'=>${heartbeat},'processing_started_at'=>now()]); echo 'ID='.$l->id;`,
  );
  const match = /ID=(\d+)/.exec(out);
  if (!match) throw new Error(`seed failed: ${out}`);
  return Number(match[1]);
}

/** Minimal valid PCM WAV (8 kHz mono 16-bit) of the given length in seconds. */
function wav(seconds: number): Buffer {
  const data = Buffer.alloc(16000 * seconds);
  const header = Buffer.alloc(44);
  header.write("RIFF", 0);
  header.writeUInt32LE(36 + data.length, 4);
  header.write("WAVEfmt ", 8);
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(1, 22);
  header.writeUInt32LE(8000, 24);
  header.writeUInt32LE(16000, 28);
  header.writeUInt16LE(2, 32);
  header.writeUInt16LE(16, 34);
  header.write("data", 36);
  header.writeUInt32LE(data.length, 40);
  return Buffer.concat([header, data]);
}

// Strings copied from src/lib/i18n/record.ts (record + pending sections).
const TEXT: Record<
  LangCode,
  {
    submit: string;
    cancelUpload: string;
    keepWorking: string;
    stalled: string;
    failed: string;
    waiting: string;
    running: string;
    cont: string;
    restarted: string;
    listLabel: string;
  }
> = {
  en: {
    submit: "Transcribe & summarize",
    cancelUpload: "Cancel upload",
    keepWorking: "Keep working",
    stalled: "Stalled",
    failed: "Failed",
    waiting: "Waiting for a worker",
    running: "Running",
    cont: "Continue",
    restarted: "Processing restarted. This can take a few minutes.",
    listLabel: "Recordings still processing",
  },
  ar: {
    submit: "تفريغ وتلخيص",
    cancelUpload: "إلغاء الرفع",
    keepWorking: "",
    stalled: "متوقف",
    failed: "فشل",
    waiting: "في انتظار المعالجة",
    running: "قيد التنفيذ",
    cont: "متابعة",
    restarted: "أُعيد تشغيل المعالجة. قد يستغرق ذلك بضع دقائق.",
    listLabel: "تسجيلات ما زالت قيد المعالجة",
  },
  he: {
    submit: "תמלול וסיכום",
    cancelUpload: "ביטול ההעלאה",
    keepWorking: "",
    stalled: "נתקע",
    failed: "נכשל",
    waiting: "ממתין לעיבוד",
    running: "פועל",
    cont: "המשך",
    restarted: "העיבוד הופעל מחדש. זה עשוי להימשך כמה דקות.",
    listLabel: "הקלטות שעדיין בעיבוד",
  },
};

async function lectures(request: import("@playwright/test").APIRequestContext, token: string) {
  const res = await request.get(`${API_URL}/lectures`, { headers: authHeaders(token) });
  expect(res.status()).toBe(200);
  return (await res.json()).data as Array<{
    id: number;
    status: string;
    processing_state: string;
    can_retry: boolean;
    duration_seconds: number | null;
  }>;
}

/** Fires beforeunload the way the browser does and reports whether it asked to block. */
async function unloadIsBlocked(page: import("@playwright/test").Page) {
  return page.evaluate(() => {
    const event = new Event("beforeunload", { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
  });
}

test.describe("Recordings - upload, progress, cancel, warnings (EN)", () => {
  test("a small WAV uploads, the recording is queued and listed without a manual reload", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "RecUpload");
    await createCourseViaApi(page.request, user.token, `Rec Course ${uniqueSuffix()}`);
    await signInWithToken(page, user.token);
    await gotoApp(page, "/record");

    await page
      .locator('input[type="file"]')
      .first()
      .setInputFiles({ name: "lecture.wav", mimeType: "audio/wav", buffer: wav(3) });
    await expect(page.getByText("lecture.wav")).toBeVisible();
    await page.getByRole("button", { name: TEXT.en.submit }).click();

    await expect.poll(async () => (await lectures(page.request, user.token)).length).toBe(1);
    const [lecture] = await lectures(page.request, user.token);
    expect(lecture.status).toBe("queued");
    // The server measured the real length (3 s), not the client.
    expect(lecture.duration_seconds).toBe(3);

    // After the upload nothing is in flight any more, so closing the tab is not blocked.
    await expect.poll(() => unloadIsBlocked(page)).toBe(false);

    await gotoApp(page, "/summaries");
    const region = page.getByRole("region", { name: TEXT.en.listLabel });
    await expect(region).toBeVisible();
    await expect(region.getByText(TEXT.en.waiting)).toBeVisible();
    await shot(page, "recordings-01-queued-listed");
  });

  test("tab-close and logout warn only while an upload is really in flight; cancel stops it and discards staged parts", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "RecWarn");
    await createCourseViaApi(page.request, user.token, `Rec Course ${uniqueSuffix()}`);
    await signInWithToken(page, user.token);

    // Hold every part for a while so the transfer stays visibly in flight.
    let released = false;
    await page.route("**/lectures/uploads/*/chunks", async (route) => {
      while (!released) await new Promise((r) => setTimeout(r, 100));
      await route.continue();
    });
    let deleteCalls = 0;
    page.on("request", (req) => {
      if (req.method() === "DELETE" && /\/lectures\/uploads\//.test(req.url())) deleteCalls++;
    });

    await gotoApp(page, "/record");
    // Nothing uploading: no warning.
    expect(await unloadIsBlocked(page)).toBe(false);

    await page
      .locator('input[type="file"]')
      .first()
      .setInputFiles({ name: "slow.wav", mimeType: "audio/wav", buffer: wav(2) });
    await page.getByRole("button", { name: TEXT.en.submit }).click();

    const cancel = page.getByRole("button", { name: TEXT.en.cancelUpload });
    await expect(cancel).toBeVisible();
    expect(await unloadIsBlocked(page)).toBe(true);
    await shot(page, "recordings-02-uploading");

    // Logging out mid-upload asks first (AppShell dialog) instead of silently dropping it.
    await page.getByRole("button", { name: "Keep working" }).click();
    await page.getByRole("button", { name: "Log out" }).first().click();
    await expect(page.getByRole("alertdialog")).toBeVisible();
    await shot(page, "recordings-03-logout-warning");
    await page.getByRole("alertdialog").getByRole("button").first().click();
    await expect(page.getByRole("alertdialog")).toBeHidden();

    // Declining keeps the user signed in and the upload running; once it lands the
    // warning is gone again.
    released = true;
    await expect.poll(async () => (await lectures(page.request, user.token)).length).toBe(1);
    await expect.poll(() => unloadIsBlocked(page)).toBe(false);
    expect(deleteCalls).toBe(0);
  });

  test("cancelling an upload creates no lecture and removes the staged parts on the server", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "RecCancel");
    await createCourseViaApi(page.request, user.token, `Rec Course ${uniqueSuffix()}`);
    await signInWithToken(page, user.token);

    let released = false;
    let chunkSeen = false;
    await page.route("**/lectures/uploads/*/chunks", async (route) => {
      chunkSeen = true;
      while (!released) await new Promise((r) => setTimeout(r, 100));
      await route.abort();
    });
    const deletes: string[] = [];
    page.on("response", (res) => {
      if (res.request().method() === "DELETE" && /\/lectures\/uploads\//.test(res.url()))
        deletes.push(`${res.status()}`);
    });

    await gotoApp(page, "/record");
    await page
      .locator('input[type="file"]')
      .first()
      .setInputFiles({ name: "cancel.wav", mimeType: "audio/wav", buffer: wav(2) });
    await page.getByRole("button", { name: TEXT.en.submit }).click();
    // Cancel only once the upload session exists server-side and a part is in flight.
    await expect.poll(() => chunkSeen).toBe(true);
    await page.getByRole("button", { name: TEXT.en.cancelUpload }).click();
    released = true;

    await expect.poll(() => deletes.length).toBe(1);
    expect(deletes[0]).toBe("200");
    expect(await unloadIsBlocked(page)).toBe(false);
    expect((await lectures(page.request, user.token)).length).toBe(0);
  });
});

for (const lang of ["en", "ar", "he"] as const) {
  for (const viewport of ["desktop", "mobile"] as const) {
    test.describe(`Recordings - processing states and retry (${lang}, ${viewport})`, () => {
      test.use({ viewport: VIEWPORTS[viewport] });

      test("failed, stalled, running and waiting recordings render, and a failed one can be continued", async ({
        page,
      }) => {
        const t = TEXT[lang];
        const user = await registerUser(page.request, `RecStates-${lang}-${viewport}`);
        const course = await createCourseViaApi(
          page.request,
          user.token,
          `States ${uniqueSuffix()}`,
        );
        const failedId = seedLecture(user.id, course.id, {
          status: "failed",
          title: "Failed one",
          failure: "Transcription failed: simulated",
        });
        seedLecture(user.id, course.id, {
          status: "transcribing",
          title: "Stalled one",
          heartbeatMinutesAgo: 30,
        });
        seedLecture(user.id, course.id, {
          status: "transcribing",
          title: "Running one",
          heartbeatMinutesAgo: 0,
        });
        seedLecture(user.id, course.id, { status: "queued", title: "Waiting one" });

        const states = Object.fromEntries(
          (await lectures(page.request, user.token)).map((l) => [l.id, l.processing_state]),
        );
        expect(Object.values(states).sort()).toEqual(["failed", "running", "stalled", "waiting"]);

        await setAccountLocale(page.request, user.token, lang);
        await setGuestLang(page, lang);
        await signInWithToken(page, user.token);
        await gotoApp(page, "/summaries");

        const region = page.getByRole("region", { name: t.listLabel });
        await expect(region).toBeVisible();
        await expect(region.getByText(t.failed, { exact: true })).toBeVisible();
        await expect(region.getByText(t.stalled, { exact: true })).toBeVisible();
        await expect(region.getByText(t.running, { exact: true })).toBeVisible();
        await expect(region.getByText(t.waiting, { exact: true })).toBeVisible();

        // No horizontal overflow on the phone viewport.
        const overflow = await page.evaluate(
          () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);
        await shot(page, `recordings-states-${lang}-${viewport}`);

        // Continue the failed one: it goes back into the queue.
        const failedCard = region.locator("div.p-4", { hasText: "Failed one" }).first();
        await failedCard.getByRole("button", { name: t.cont }).click();
        await expect
          .poll(
            async () =>
              (await lectures(page.request, user.token)).find((l) => l.id === failedId)
                ?.processing_state,
          )
          .toBe("waiting");
      });
    });
  }
}

test.describe("Recordings - cross-user access over HTTP", () => {
  test("another student cannot read, retry, archive or complete someone else's lecture or upload", async ({
    request,
  }) => {
    const owner = await registerUser(request, "RecOwner");
    const other = await registerUser(request, "RecOther");
    const course = await createCourseViaApi(request, owner.token, `Own ${uniqueSuffix()}`);
    const id = seedLecture(owner.id, course.id, { status: "failed", title: "Mine", failure: "x" });

    for (const [method, url] of [
      ["get", `${API_URL}/lectures/${id}`],
      ["delete", `${API_URL}/lectures/${id}`],
      ["post", `${API_URL}/lectures/${id}/retry`],
    ] as const) {
      const res = await request[method](url, { headers: authHeaders(other.token) });
      expect(res.status(), `${method} ${url}`).toBe(404);
    }

    const open = await request.post(`${API_URL}/lectures/uploads`, {
      headers: authHeaders(owner.token),
      data: { file_name: "a.wav", size: 4096, mime: "audio/wav" },
    });
    expect(open.status()).toBe(201);
    const uploadId = (await open.json()).upload_id as string;
    for (const [method, url] of [
      ["get", `${API_URL}/lectures/uploads/${uploadId}`],
      ["delete", `${API_URL}/lectures/uploads/${uploadId}`],
      ["post", `${API_URL}/lectures/uploads/${uploadId}/complete`],
    ] as const) {
      const res = await request[method](url, { headers: authHeaders(other.token) });
      expect(res.status(), `${method} ${url}`).toBe(404);
    }

    const anon = await request.get(`${API_URL}/lectures/${id}`, {
      headers: { Accept: "application/json" },
    });
    expect(anon.status()).toBe(401);
  });
});

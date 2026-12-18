import { BASE_URL } from "../support/env";
import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import {
  apiAs,
  expectJson,
  futureSlot,
  unwrap,
  waitForSessionStatus,
  type Json,
} from "../support/flow-helpers";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
} from "../support/lang";
import { createMentor, createStudent, freshToken } from "../support/roles";

/**
 * Flow d: Mentor availability -> student booking -> mentor accepts -> session; double booking
 * by a second student is rejected; decline frees the slot.
 */

async function bookable(request: Parameters<typeof createStudent>[0], label: string) {
  const mentor = await createMentor(request, { label });
  const guest = apiAs(request, null);
  const slots = await expectJson(await guest.get(`/mentors/${mentor.slug}/slots?days=10`), 200);
  const days = (slots.data as Array<{ date: string; slots: string[] }>).filter(
    (d) => d.slots.length > 1,
  );
  expect(days.length, "mentor exposes bookable days from the availability rules").toBeGreaterThan(
    2,
  );
  const day = days[2];
  return {
    mentor,
    date: day.date,
    time: day.slots.includes("10:00") ? "10:00" : day.slots[0],
    slots: day,
  };
}

test.describe("availability -> booking -> acceptance", () => {
  test("slot is bookable, mentor accepts, slot disappears for everyone else", async ({
    request,
  }) => {
    const { mentor, date, time } = await bookable(request, "BookMentor");
    const s1 = await createStudent(request, "BookStudent1");
    const s2 = await createStudent(request, "BookStudent2");
    const api1 = apiAs(request, s1.token);
    const api2 = apiAs(request, s2.token);
    const mentorApi = apiAs(request, await freshToken(request, mentor));
    const guest = apiAs(request, null);

    const booked = unwrap<Json>(
      await expectJson(
        await api1.post("/sessions", {
          mentor: mentor.slug,
          date,
          time,
          type: "chat",
          topic: "Booking topic one",
        }),
        201,
      ),
    );
    expect(booked.status).toBe("pending");
    expect(booked.date).toBe(date);

    // The pending request holds the slot: a second student cannot take it.
    const clash = await api2.post("/sessions", {
      mentor: mentor.slug,
      date,
      time,
      type: "chat",
      topic: "Booking topic two",
    });
    expect(clash.status()).toBe(422);
    expect(JSON.stringify(await clash.json())).toContain("time");
    const after = await expectJson(await guest.get(`/mentors/${mentor.slug}/slots?days=10`), 200);
    const day = (after.data as Array<{ date: string; slots: string[] }>).find(
      (d) => d.date === date,
    );
    expect(day?.slots ?? []).not.toContain(time);

    // Mentor sees the request (student details), student 2 sees nothing of it.
    const mentorList = await expectJson(await mentorApi.get("/sessions"), 200);
    expect(JSON.stringify(mentorList)).toContain("Booking topic one");
    expect(JSON.stringify(await expectJson(await api2.get("/sessions"), 200))).not.toContain(
      "Booking topic one",
    );

    // Only the mentor may accept; the student gets 403, the outsider 403.
    expect((await api1.post(`/sessions/${booked.id}`, { action: "accept" })).status()).toBe(403);
    expect((await api2.post(`/sessions/${booked.id}`, { action: "accept" })).status()).toBe(403);
    const accepted = unwrap<Json>(
      await expectJson(await mentorApi.post(`/sessions/${booked.id}`, { action: "accept" }), 200),
    );
    expect(accepted.status).toBe("upcoming");
    // accepting without a link no longer invents one: the link stays pending until the provider adds a real one
    expect(accepted.meeting_url ?? null).toBeNull();
    await waitForSessionStatus(api1, Number(booked.id), "upcoming");

    // Booking the same slot again after acceptance is still rejected.
    expect(
      (await api2.post("/sessions", { mentor: mentor.slug, date, time, type: "zoom" })).status(),
    ).toBe(422);

    // Student 1 can see the accepted session with the mentor's name.
    expect(
      JSON.stringify(await expectJson(await api1.get(`/sessions/${booked.id}`), 200)),
    ).toContain(mentor.name);
  });

  test("declined and cancelled bookings free the slot for the next student", async ({
    request,
  }) => {
    // Fixed in batch 4: the slot is held only while a booking is pending/upcoming (slot_lock).
    const { mentor, date, time } = await bookable(request, "FreeMentor");
    const s1 = await createStudent(request, "FreeStudent1");
    const s2 = await createStudent(request, "FreeStudent2");
    const api1 = apiAs(request, s1.token);
    const api2 = apiAs(request, s2.token);
    const mentorApi = apiAs(request, await freshToken(request, mentor));

    const first = unwrap<Json>(
      await expectJson(
        await api1.post("/sessions", { mentor: mentor.slug, date, time, type: "chat" }),
        201,
      ),
    );
    await expectJson(
      await mentorApi.post(`/sessions/${first.id}`, { action: "decline", reason: "Busy" }),
      200,
    );
    const second = unwrap<Json>(
      await expectJson(
        await api2.post("/sessions", { mentor: mentor.slug, date, time, type: "chat" }),
        201,
      ),
    );
    await expectJson(
      await api2.post(`/sessions/${second.id}`, { action: "cancel", reason: "Changed mind" }),
      200,
    );
    await waitForSessionStatus(mentorApi, Number(second.id), "cancelled");
    const third = await api1.post("/sessions", { mentor: mentor.slug, date, time, type: "chat" });
    expect(third.status()).toBe(201);
  });

  test("validation: self booking, past slot, unknown slot, bad payload, guest", async ({
    request,
  }) => {
    const { mentor, date } = await bookable(request, "ValMentor");
    const student = await createStudent(request, "ValStudent");
    const api = apiAs(request, student.token);
    const mentorApi = apiAs(request, await freshToken(request, mentor));
    expect(
      (
        await apiAs(request, null).post("/sessions", {
          mentor: mentor.slug,
          date,
          time: "10:00",
          type: "chat",
        })
      ).status(),
    ).toBe(401);
    expect(
      (
        await mentorApi.post("/sessions", {
          mentor: mentor.slug,
          date,
          time: "10:00",
          type: "chat",
        })
      ).status(),
      "cannot book yourself",
    ).toBe(422);
    expect(
      (
        await api.post("/sessions", {
          mentor: mentor.slug,
          date: "2020-01-01",
          time: "10:00",
          type: "chat",
        })
      ).status(),
      "past",
    ).toBe(422);
    expect(
      (
        await api.post("/sessions", { mentor: mentor.slug, date, time: "10:07", type: "chat" })
      ).status(),
      "off-grid time",
    ).toBe(422);
    expect(
      (
        await api.post("/sessions", { mentor: mentor.slug, date, time: "10:00", type: "phone" })
      ).status(),
      "bad type",
    ).toBe(422);
    expect((await api.post("/sessions", { mentor: mentor.slug })).status(), "missing fields").toBe(
      422,
    );
    expect(
      (
        await api.post("/sessions", { mentor: "no-such-mentor", date, time: "10:00", type: "chat" })
      ).status(),
    ).toBe(404);
    expect((await api.post(`/sessions/99999999`, { action: "cancel" })).status()).toBe(404);
  });

  test("mentor availability edits change what students can book", async ({ request }) => {
    const { mentor } = await bookable(request, "EditMentor");
    const mentorApi = apiAs(request, await freshToken(request, mentor));
    const guest = apiAs(request, null);
    await expectJson(
      await mentorApi.put("/mentor/availability", {
        rules: [{ weekday: 1, start_time: "09:00", end_time: "10:00", slot_minutes: 30 }],
      }),
      200,
    );
    const slots = await expectJson(await guest.get(`/mentors/${mentor.slug}/slots?days=14`), 200);
    const days = slots.data as Array<{ date: string; weekday: number; slots: string[] }>;
    expect(
      days.every((d) => d.weekday === 1),
      "only Mondays are offered",
    ).toBe(true);
    expect(days.flatMap((d) => d.slots).every((t) => ["09:00", "09:30"].includes(t))).toBe(true);
    // Invalid rule is rejected.
    expect(
      (
        await mentorApi.put("/mentor/availability", {
          rules: [{ weekday: 1, start_time: "10:00", end_time: "09:00" }],
        })
      ).status(),
    ).toBe(422);
    // A blocked date removes that day.
    const monday = days[0];
    if (monday) {
      await expectJson(
        await mentorApi.post("/mentor/availability/exceptions", {
          date: monday.date,
          is_blocked: true,
        }),
        [200, 201],
      );
      const again = await expectJson(await guest.get(`/mentors/${mentor.slug}/slots?days=14`), 200);
      expect((again.data as Array<{ date: string }>).map((d) => d.date)).not.toContain(monday.date);
    }
  });
});

test.describe("booking UI", () => {
  for (const lang of LANGS) {
    test(`${lang.code}: student and mentor see the session in their own pages (desktop + phone)`, async ({
      page,
      request,
      browser,
    }) => {
      const { mentor, date, time } = await bookable(request, `UiBook${lang.code}`);
      const student = await createStudent(request, `UiBookStudent-${lang.code}`);
      await setAccountLocale(request, student.token, lang.code);
      const topic = `Topic ${lang.code} ${Date.now().toString(36)}`;
      const api = apiAs(request, student.token);
      await expectJson(
        await api.post("/sessions", { mentor: mentor.slug, date, time, type: "chat", topic }),
        201,
      );
      const probe = probeErrors(page);

      await signInWithToken(page, student.token);
      for (const [name, size] of Object.entries(VIEWPORTS)) {
        await page.setViewportSize(size);
        await gotoApp(page, "/sessions");
        await expect(page.getByText(mentor.name).first()).toBeVisible();
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
        expect(await horizontalOverflow(page), `${lang.code}/${name} overflow`).toBeLessThanOrEqual(
          0,
        );
      }
      await expectHealthyPage(page, lang.code, `student sessions ${lang.code}`, probe.errors);

      // Second, independent browser context: the mentor.
      const ctx = await browser.newContext({ baseURL: BASE_URL, viewport: VIEWPORTS.desktop });
      const mentorPage = await ctx.newPage();
      await signInWithToken(mentorPage, await freshToken(request, mentor));
      await gotoApp(mentorPage, "/mentor/sessions");
      await expect(mentorPage.getByText(student.name).first()).toBeVisible();
      await ctx.close();
    });
  }
});

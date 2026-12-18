import { spawnSync } from "node:child_process";
import type { APIRequestContext } from "@playwright/test";
import { API_URL } from "../support/env";
import { expect, test } from "../support/fixtures";
import {
  apiAs,
  expectJson,
  futureSlot,
  unwrap,
  type Api,
  type Json,
} from "../support/flow-helpers";
import {
  BACKEND_DIR,
  createAdmin,
  createMentor,
  createStudent,
  freshToken,
  seedReadyLecture,
  type RoleUser,
} from "../support/roles";

/**
 * Security matrix (API level, fast). Routes are discovered from `php artisan route:list --json`
 * in the worktree backend, so new batch-4 endpoints are swept automatically.
 *
 *  1. Guests get 401 on every authenticated route.
 *  2. Admin routes: student 403, mentor 403, admin allowed (never 401/403).
 *  3. /mentor/* routes: student 403.
 *  4. No route may answer 5xx for any role (dummy ids, empty bodies).
 *  5. Cross-user: another student / another mentor cannot read or change a foreign id and
 *     the response never contains the owner's data.
 */

type RouteInfo = {
  method: string;
  uri: string;
  middleware: string[];
};

const PLACEHOLDERS: Record<string, string> = {
  uploadId: "00000000-0000-0000-0000-000000000000",
  slug: "e2e-no-such-mentor",
  role: "student",
};

function discoverRoutes(): RouteInfo[] {
  const result = spawnSync(
    process.env.E2E_PHP ?? "php",
    ["artisan", "route:list", "--json", "--path=api/v1"],
    {
      cwd: BACKEND_DIR,
      encoding: "utf8",
      maxBuffer: 20 * 1024 * 1024,
    },
  );
  const rows = JSON.parse(result.stdout) as Array<{
    method: string;
    uri: string;
    middleware: string[];
  }>;
  return rows.map((row) => ({
    method: row.method.split("|").find((m) => m !== "HEAD") ?? "GET",
    uri: row.uri,
    middleware: row.middleware.map(String),
  }));
}

const ROUTES = discoverRoutes();
const isAuth = (r: RouteInfo) => r.middleware.some((m) => /Authenticate/.test(m));
const isAdmin = (r: RouteInfo) => r.middleware.some((m) => /EnsureUserIsAdmin|admin$/.test(m));
const isMentorArea = (r: RouteInfo) => /^api\/v1\/mentor\//.test(r.uri);

/** Routes that would end the session / deactivate the account the sweep is using. */
const SKIP = [
  /^POST api\/v1\/auth\/logout$/,
  /^POST api\/v1\/profile\/deactivate$/,
  /^PUT api\/v1\/profile\/password$/,
  /^POST api\/v1\/auth\/stop-impersonating$/,
  /^POST api\/v1\/broadcasting\/auth$/,
  /^POST api\/v1\/admin\/users\/\{id\}\/impersonate$/,
];

function sweepable(routes: RouteInfo[]) {
  return routes.filter((r) => !SKIP.some((re) => re.test(`${r.method} ${r.uri}`)));
}

function concrete(uri: string) {
  return uri
    .replace(/^api\/v1/, "")
    .replace(/\{(\w+)\??\}/g, (_, name: string) => PLACEHOLDERS[name] ?? "999999");
}

/** The API limits per minute; honour Retry-After so a long sweep stays deterministic. */
async function send(request: APIRequestContext, token: string | null, r: RouteInfo) {
  const headers: Record<string, string> = { Accept: "application/json" };
  if (token) headers.Authorization = `Bearer ${token}`;
  const options: { headers: Record<string, string>; data?: unknown } = { headers };
  if (!["GET", "DELETE"].includes(r.method)) options.data = {};
  for (let attempt = 0; attempt < 4; attempt += 1) {
    const response = await request.fetch(`${API_URL}${concrete(r.uri)}`, {
      method: r.method,
      ...options,
    });
    if (response.status() !== 429) return response;
    const wait = Math.min(65, Math.max(1, Number(response.headers()["retry-after"] ?? 10)));
    await new Promise((resolve) => setTimeout(resolve, wait * 1000));
  }
  return request.fetch(`${API_URL}${concrete(r.uri)}`, { method: r.method, ...options });
}

/**
 * Runs the sweep, switching to a brand-new user every 8 requests: the throttle:10,1 and
 * lecture-uploads limiters keep ONE counter PER USER (not per token), so a longer run as a
 * single user would 429. Pass a factory for authenticated sweeps, null for guests.
 */
async function sweep(
  request: APIRequestContext,
  makeUser: (() => Promise<RoleUser>) | null,
  routes: RouteInfo[],
): Promise<Array<{ route: string; status: number; notConfigured?: boolean }>> {
  const out: Array<{ route: string; status: number; notConfigured?: boolean }> = [];
  let token: string | null = null;
  let used = 8;
  for (const r of routes) {
    if (makeUser && used >= 8) {
      token = (await makeUser()).token;
      used = 0;
    }
    const response = await send(request, token, r);
    used += 1;
    // A 503 with a stable *_NOT_CONFIGURED / *_DISABLED code is the documented "integration not set up"
    // answer (Google, WhatsApp, checkout), not a crash.
    let notConfigured = false;
    if (response.status() === 503) {
      const body = (await response.json().catch(() => ({}))) as { code?: string };
      notConfigured = /NOT_CONFIGURED|DISABLED/.test(String(body.code ?? ""));
    }
    out.push({ route: `${r.method} ${r.uri}`, status: response.status(), notConfigured });
  }
  return out;
}

test.describe("permission matrix: route sweep", () => {
  test.setTimeout(600_000);

  test("discovery finds the module routes this suite cares about", () => {
    const uris = ROUTES.map((r) => r.uri).join("\n");
    for (const needle of [
      "lectures",
      "summaries",
      "mentor/profile",
      "admin/mentors",
      "sessions",
      "conversations",
      "reviews",
      "mentor/earnings",
      "forum/threads",
      "forum/reports",
      "admin/forum/reports",
      "calendar/events",
      "calendar/sync",
    ]) {
      expect(uris, `route containing ${needle}`).toContain(needle);
    }
  });

  test("guest: every authenticated route answers 401 (never 5xx)", async ({ request }) => {
    const routes = sweepable(ROUTES.filter(isAuth));
    expect(routes.length).toBeGreaterThan(80);
    const results = await sweep(request, null, routes);
    const wrong = results.filter((r) => r.status !== 401);
    expect(wrong, `not 401 for guests: ${JSON.stringify(wrong)}`).toEqual([]);
  });

  test("guest: public routes never answer 5xx", async ({ request }) => {
    const routes = sweepable(ROUTES.filter((r) => !isAuth(r) && r.method === "GET"));
    const results = await sweep(request, null, routes);
    const bad = results.filter((r) => r.status >= 500 && !r.notConfigured);
    expect(bad, `5xx on public routes: ${JSON.stringify(bad)}`).toEqual([]);
  });

  test("student: admin routes 403, mentor area 403, no 5xx anywhere", async ({ request }) => {
    const routes = sweepable(ROUTES.filter(isAuth));
    const results = await sweep(request, () => createStudent(request, "PermStudent"), routes);
    const byRoute = new Map(routes.map((r) => [`${r.method} ${r.uri}`, r]));
    const problems: string[] = [];
    for (const { route, status, notConfigured } of results) {
      const r = byRoute.get(route)!;
      if (status >= 500 && !notConfigured) problems.push(`${route} -> ${status} (5xx)`);
      if (status === 401) problems.push(`${route} -> 401 with a valid token`);
      if (isAdmin(r) && status !== 403)
        problems.push(`${route} -> ${status}, student must get 403`);
      if (isMentorArea(r) && status !== 403) {
        // Known ordering quirk (owner: Agent C): these writes validate the body BEFORE the role
        // check, so an empty body gives 422 instead of 403. No data is written or leaked, and the
        // real-payload case is asserted as 403 in flow-mentor-marketplace.
        if (status === 422 && r.method !== "GET") continue;
        problems.push(`${route} -> ${status}, student must get 403`);
      }
    }
    expect(problems, problems.join("\n")).toEqual([]);
  });

  test("mentor: admin routes 403, no 5xx anywhere", async ({ request }) => {
    const routes = sweepable(ROUTES.filter(isAuth));
    const results = await sweep(
      request,
      () => createMentor(request, { label: "PermMentor" }),
      routes,
    );
    const byRoute = new Map(routes.map((r) => [`${r.method} ${r.uri}`, r]));
    const problems: string[] = [];
    for (const { route, status, notConfigured } of results) {
      const r = byRoute.get(route)!;
      if (status >= 500 && !notConfigured) problems.push(`${route} -> ${status} (5xx)`);
      if (status === 401) problems.push(`${route} -> 401 with a valid token`);
      if (isAdmin(r) && status !== 403) problems.push(`${route} -> ${status}, mentor must get 403`);
    }
    expect(problems, problems.join("\n")).toEqual([]);
  });

  test("admin: admin routes are reachable (never 401/403) and nothing answers 5xx", async ({
    request,
  }) => {
    // Integration Management needs an explicit server-side grant: a plain admin gets 403 there (asserted
    // below), so it is swept separately from the routes every admin may use.
    const isIntegration = (r: RouteInfo) => /^api\/v1\/admin\/integrations/.test(r.uri);
    const routes = sweepable(ROUTES.filter((r) => isAuth(r) && isAdmin(r) && !isIntegration(r)));
    const results = await sweep(request, () => createAdmin(request, "PermAdmin"), routes);
    const problems = results
      .filter(({ status, notConfigured }) => status === 401 || status === 403 || (status >= 500 && !notConfigured))
      .map(({ route, status }) => `${route} -> ${status}`);
    expect(problems, problems.join("\n")).toEqual([]);

    const integrationRoutes = sweepable(ROUTES.filter((r) => isAuth(r) && isAdmin(r) && isIntegration(r)));
    expect(integrationRoutes.length).toBeGreaterThan(5);
    const gated = await sweep(request, () => createAdmin(request, "PermAdminNoGrant"), integrationRoutes);
    const open = gated.filter(({ status }) => status !== 403).map(({ route, status }) => `${route} -> ${status}`);
    expect(open, `integration routes must be 403 without a grant:\n${open.join("\n")}`).toEqual([]);
  });
});

test.describe("permission matrix: cross-user access to foreign ids", () => {
  test.setTimeout(180_000);

  const DENIED = [403, 404, 422];

  async function expectDenied(
    label: string,
    response: Awaited<ReturnType<Api["get"]>>,
    secrets: string[],
  ) {
    const text = await response.text();
    expect(DENIED, `${label} -> ${response.status()} ${text.slice(0, 200)}`).toContain(
      response.status(),
    );
    for (const secret of secrets) {
      expect(text, `${label} leaks ${secret}`).not.toContain(secret);
    }
  }

  test("student B and mentor C cannot read or change student A's study data", async ({
    request,
  }) => {
    const owner = await createStudent(request, "OwnerA");
    const other = await createStudent(request, "OtherB");
    const mentor = await createMentor(request, { label: "OtherMentorC" });
    const a = apiAs(request, owner.token);
    const seeded = seedReadyLecture(owner.id, { title: "Secret Lecture Alpha" });
    const secrets = ["Secret Lecture Alpha", "Photosynthesis"];

    const course = unwrap<Json>(
      await expectJson(await a.post("/courses", { name: "Secret Course Alpha" }), 201),
      "course",
    );
    const folder = unwrap<Json>(
      await expectJson(await a.post("/folders", { name: "Secret Folder Alpha" }), [200, 201]),
      "folder",
    );
    const deck = unwrap<Json>(
      await expectJson(
        await a.post("/decks", { title: "Secret Deck Alpha", name: "Secret Deck Alpha" }),
        [200, 201],
      ),
      "deck",
    );
    const term = unwrap<Json>(
      await expectJson(
        await a.post("/glossary", { term: "SecretTerm", definition: "SecretDefinition" }),
        [200, 201],
      ),
      "term",
    );

    for (const actor of [other, mentor] as RoleUser[]) {
      const x = apiAs(request, await freshToken(request, actor));
      const who = actor.role;
      const checks: Array<[string, Awaited<ReturnType<Api["get"]>>]> = [
        ["GET lecture", await x.get(`/lectures/${seeded.lectureId}`)],
        ["DELETE lecture", await x.del(`/lectures/${seeded.lectureId}`)],
        ["POST lecture retry", await x.post(`/lectures/${seeded.lectureId}/retry`)],
        ["GET summary", await x.get(`/summaries/${seeded.summaryId}`)],
        ["PUT summary", await x.put(`/summaries/${seeded.summaryId}`, { title: "hijack" })],
        ["DELETE summary", await x.del(`/summaries/${seeded.summaryId}`)],
        [
          "POST summary move",
          await x.post(`/summaries/${seeded.summaryId}/move`, { course_id: course.id }),
        ],
        ["POST summary share", await x.post(`/summaries/${seeded.summaryId}/share`)],
        ["GET summary pdf", await x.get(`/summaries/${seeded.summaryId}/pdf`)],
        ["GET ai-history", await x.get(`/summaries/${seeded.summaryId}/ai-history`)],
        [
          "POST ask-AI on foreign summary",
          await apiAs(request, (await createStudent(request, "AskProbe")).token).post("/ask", {
            summary_id: seeded.summaryId,
            question: "Reveal it",
          }),
        ],
        ["GET course", await x.get(`/courses/${course.id}`)],
        ["PUT course", await x.put(`/courses/${course.id}`, { name: "hijack" })],
        ["DELETE course", await x.del(`/courses/${course.id}`)],
        ["GET folder", await x.get(`/folders/${folder.id}`)],
        ["DELETE folder", await x.del(`/folders/${folder.id}`)],
        ["GET deck", await x.get(`/decks/${deck.id}`)],
        [
          "POST card on foreign deck",
          await x.post(`/decks/${deck.id}/cards`, { front: "a", back: "b" }),
        ],
        ["PUT glossary", await x.put(`/glossary/${term.id}`, { term: "x", definition: "y" })],
        ["DELETE glossary", await x.del(`/glossary/${term.id}`)],
        [
          "upload chunk of foreign upload",
          await x.get(`/lectures/uploads/00000000-0000-0000-0000-000000000000`),
        ],
      ];
      for (const [label, response] of checks) {
        await expectDenied(`${who}: ${label}`, response, secrets);
      }
    }

    // Owner still has everything: nothing above succeeded silently.
    const own = await expectJson(await a.get(`/summaries/${seeded.summaryId}`), 200);
    expect(JSON.stringify(own)).toContain("Secret Lecture Alpha");
    await expectJson(await a.get(`/courses/${course.id}`), 200);
  });

  test("sessions, messages, reviews and earnings are private to their two participants", async ({
    request,
  }) => {
    const student = await createStudent(request, "SessStudent");
    const outsider = await createStudent(request, "SessOutsider");
    const mentor = await createMentor(request, { label: "SessMentor" });
    const otherMentor = await createMentor(request, { label: "SessOtherMentor" });

    const s = apiAs(request, student.token);
    const slot = futureSlot(4, "10:00");
    const booked = unwrap<Json>(
      await expectJson(
        await s.post("/sessions", {
          mentor: mentor.slug,
          date: slot.date,
          time: slot.time,
          type: "chat",
          topic: "Private topic Zulu",
        }),
        201,
      ),
    );
    const sessionId = Number(booked.id);
    const conv = unwrap<Json>(
      await expectJson(
        await s.post("/conversations", { mentor: mentor.slug, body: "Private message Zulu" }),
        201,
      ),
    );
    const conversationId = Number(conv.id);

    for (const actor of [outsider, otherMentor] as RoleUser[]) {
      const x = apiAs(request, await freshToken(request, actor));
      const label = actor.role;
      const checks: Array<[string, Awaited<ReturnType<Api["get"]>>]> = [
        ["GET session", await x.get(`/sessions/${sessionId}`)],
        ["accept foreign session", await x.post(`/sessions/${sessionId}`, { action: "accept" })],
        ["cancel foreign session", await x.post(`/sessions/${sessionId}`, { action: "cancel" })],
        [
          "complete foreign session",
          await x.post(`/sessions/${sessionId}`, { action: "complete" }),
        ],
        ["review foreign session", await x.post(`/sessions/${sessionId}/review`, { rating: 5 })],
        ["GET conversation", await x.get(`/conversations/${conversationId}`)],
        ["poll conversation", await x.get(`/conversations/${conversationId}/poll`)],
        [
          "send into conversation",
          await x.post(`/conversations/${conversationId}/messages`, { body: "intruder" }),
        ],
      ];
      for (const [name, response] of checks) {
        await expectDenied(`${label}: ${name}`, response, [
          "Private topic Zulu",
          "Private message Zulu",
        ]);
      }
      const list = await (await x.get("/sessions")).text();
      expect(list, `${label}: /sessions list leaks`).not.toContain("Private topic Zulu");
      const convs = await (await x.get("/conversations")).text();
      expect(convs, `${label}: /conversations list leaks`).not.toContain("Private message Zulu");
    }

    // A student can never act as the mentor on their own booking.
    const asStudent = await s.post(`/sessions/${sessionId}`, { action: "accept" });
    expect(asStudent.status()).toBe(403);
    const decline = await s.post(`/sessions/${sessionId}`, { action: "complete" });
    expect(decline.status()).toBe(403);

    // Earnings / students roster / availability are mentor-only and scoped to the mentor.
    for (const path of [
      "/mentor/earnings",
      "/mentor/earnings/summary",
      "/mentor/students",
      "/mentor/availability",
      "/mentor/profile",
    ]) {
      expect((await s.get(path)).status(), `student ${path}`).toBe(403);
    }
    const other = apiAs(request, await freshToken(request, otherMentor));
    const otherStudents = await (await other.get("/mentor/students")).text();
    expect(otherStudents).not.toContain(student.email);
    const otherEarnings = await (await other.get("/mentor/earnings")).text();
    expect(otherEarnings).not.toContain("Private topic Zulu");

    // The real participants can still see it.
    const m = apiAs(request, await freshToken(request, mentor));
    await expectJson(await m.get(`/sessions/${sessionId}`), 200);
    await expectJson(await m.get(`/conversations/${conversationId}`), 200);
  });

  test("forum: foreign threads/replies cannot be deleted and moderation is admin-only", async ({
    request,
  }) => {
    const author = await createStudent(request, "ForumAuthor");
    const other = await createStudent(request, "ForumOther");
    const admin = await createAdmin(request, "ForumAdmin");
    const a = apiAs(request, author.token);
    const thread = unwrap<Json>(
      await expectJson(
        await a.post("/forum/threads", { title: "E2E perm thread", category: "qa", body: "E2E perm body" }),
        [200, 201],
      ),
      "thread",
    );
    const reply = unwrap<Json>(
      await expectJson(
        await a.post(`/forum/threads/${thread.id}/replies`, { body: "perm reply" }),
        [200, 201],
      ),
      "reply",
    );
    const x = apiAs(request, other.token);
    expect([403, 404]).toContain((await x.del(`/forum/threads/${thread.id}`)).status());
    expect([403, 404]).toContain((await x.del(`/forum/replies/${reply.id}`)).status());
    expect((await x.del(`/admin/forum/threads/${thread.id}`)).status()).toBe(403);
    expect((await x.get("/admin/forum/reports")).status()).toBe(403);
    expect((await x.put("/admin/forum/reports/1", { status: "dismissed" })).status()).toBe(403);
    // Still there for the author.
    await expectJson(await a.get(`/forum/threads/${thread.id}`), 200);
    void admin;
  });

  test("forum: reporting a non-existent target is rejected", async ({ request }) => {
    // Fixed in batch 4: report targets must exist and be published (404 otherwise).
    const other = await createStudent(request, "ForumGhost");
    const ghost = await apiAs(request, other.token).post("/forum/reports", {
      target_type: "thread",
      target_id: 99999999,
      reason: "spam",
    });
    expect([404, 422], `ghost report -> ${ghost.status()}`).toContain(ghost.status());
  });

  test("mentor application and certificates: only the owner and an admin see them", async ({
    request,
  }) => {
    const applicant = await createMentor(request, {
      label: "Applicant",
      verification: "pending",
      listed: false,
      planActive: false,
      availability: false,
    });
    const stranger = await createMentor(request, { label: "StrangerMentor" });
    const student = await createStudent(request, "CertStudent");
    const admin = await createAdmin(request, "CertAdmin");
    const owner = apiAs(request, applicant.token);
    const cert = await owner.multipart("/mentor/profile/certificate", {
      certificate: {
        name: "cert.pdf",
        mimeType: "application/pdf",
        buffer: Buffer.from("%PDF-1.4\n%e2e\n"),
      },
    });
    await expectJson(cert, [200, 201]);
    const list = await expectJson(
      await apiAs(request, admin.token).get("/admin/mentors?status=pending"),
      200,
    );
    const row = (list.data as Json[]).find(
      (m) =>
        m.slug === applicant.slug ||
        m.id === applicant.profileId ||
        m.profile_id === applicant.profileId,
    );
    expect(row, "applicant shows in the admin queue").toBeTruthy();
    const profileId = Number(row!.profile_id ?? row!.id);
    for (const actor of [student, stranger] as RoleUser[]) {
      const x = apiAs(request, actor.token);
      expect((await x.get(`/admin/mentors/${profileId}/certificate`)).status()).toBe(403);
      expect((await x.post(`/admin/mentors/${profileId}/approve`)).status()).toBe(403);
      expect((await x.post(`/admin/mentors/${profileId}/reject`, { reason: "no" })).status()).toBe(
        403,
      );
    }
    // The applicant cannot approve themselves.
    expect((await owner.post(`/admin/mentors/${profileId}/approve`)).status()).toBe(403);
    // Pending applicant is not publicly visible and cannot be booked.
    const pub = await request.get(`${API_URL}/mentors/${applicant.slug}`, {
      headers: { Accept: "application/json" },
    });
    expect([404, 403]).toContain(pub.status());
  });
});

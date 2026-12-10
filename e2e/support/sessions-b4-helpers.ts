import { postRegister } from "./register-retry";
import { spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import type { APIRequestContext } from "@playwright/test";
import { API_URL, DEFAULT_PASSWORD } from "./env";
import { expect, uniqueSuffix, type TestUser } from "./fixtures";

const BACKEND_DIR =
  process.env.E2E_BACKEND_DIR ??
  path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..", "backend");

export type TestMentor = TestUser & { slug: string };

/**
 * Registers a mentor through the public API, then makes the account bookable by writing
 * the admin-controlled flags (approved, listed, provider plan, weekly availability)
 * straight into the DISPOSABLE test database with tinker. Product rules are not touched.
 */
export async function createEligibleMentor(
  request: APIRequestContext,
  label: string,
  opts: { plan?: boolean } = {},
): Promise<TestMentor> {
  const suffix = uniqueSuffix();
  const email = `e2e-${label.toLowerCase().replace(/[^a-z0-9]+/g, "-")}-${suffix}@example.test`;
  const name = `E2E ${label} ${suffix}`;
  const res = await postRegister(request, {
    headers: { Accept: "application/json" },
    data: {
      name,
      email,
      password: DEFAULT_PASSWORD,
      password_confirmation: DEFAULT_PASSWORD,
      age_confirmed: true,
      role: "mentor",
      locale: "en",
    },
  });
  expect(res.status(), await res.text()).toBe(201);
  const body = await res.json();
  const slug = `e2e-${suffix}`;
  const plan = opts.plan === false ? "false" : "true";

  const code = `
    $u = \\App\\Models\\User::where('email', '${email}')->firstOrFail();
    $u->forceFill(['provider_plan_active' => ${plan}, 'provider_plan_activated_at' => now()])->save();
    $p = \\App\\Models\\MentorProfile::updateOrCreate(['user_id' => $u->id], [
      'slug' => '${slug}', 'profession' => 'E2E Tutor', 'field' => 'Testing', 'bio' => 'E2E mentor',
      'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'Asia/Jerusalem',
      'chat_price_cents' => 1000, 'zoom_price_cents' => 2000,
    ]);
    $p->availability()->delete();
    foreach (range(0, 6) as $d) {
      $p->availability()->create(['weekday' => $d, 'start_time' => '09:00', 'end_time' => '21:00', 'slot_minutes' => 60]);
    }
    echo 'ok';
  `;
  const run = spawnSync("php", ["artisan", "tinker", `--execute=${code}`], {
    cwd: BACKEND_DIR,
    encoding: "utf8",
  });
  expect(run.stdout + run.stderr, "tinker seeding").toContain("ok");

  return { id: body.user.id, name, email, password: DEFAULT_PASSWORD, token: body.token, slug };
}

/** First bookable slot offered by the public slots endpoint. */
export async function firstSlot(request: APIRequestContext, slug: string, skip = 0) {
  const res = await request.get(`${API_URL}/mentors/${slug}/slots?days=14`);
  expect(res.status(), await res.text()).toBe(200);
  const days = (await res.json()).data as Array<{ date: string; slots: string[] }>;
  const all = days.flatMap((d) => d.slots.map((time) => ({ date: d.date, time })));
  expect(all.length).toBeGreaterThan(skip);
  return all[skip];
}

/**
 * Moves a booked session one hour into the past in the DISPOSABLE database. A session can only be
 * completed once it has started, and the e2e server cannot travel in time.
 */
export function startSessionNow(sessionId: number) {
  const run = spawnSync(
    "php",
    [
      "artisan",
      "tinker",
      `--execute=\\App\\Models\\MentorSession::whereKey(${sessionId})->update(['scheduled_at' => now()->subHour()]); echo 'ok';`,
    ],
    { cwd: BACKEND_DIR, encoding: "utf8" },
  );
  expect(run.stdout + run.stderr, "tinker: start session").toContain("ok");
}


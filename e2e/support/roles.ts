import { postRegister } from "./register-retry";
import { spawnSync } from "node:child_process";
import path from "node:path";
import process from "node:process";
import { fileURLToPath } from "node:url";
import type { APIRequestContext } from "@playwright/test";
import { API_URL, DEFAULT_PASSWORD } from "./env";
import { expect, registerUser, uniqueSuffix, type TestUser } from "./fixtures";

/**
 * Disposable users with every role, for cross-module flows.
 *
 * Accounts are registered through the PUBLIC API (so passwords, tokens and defaults are the
 * real ones) and are then elevated straight in the worktree's own database with a PHP CLI
 * one-liner (`php artisan tinker --execute`). Nothing here uses a product endpoint to gain
 * a role and nothing touches any database except the one the backend dir's `.env` points at.
 *
 * Configure with:
 *   E2E_BACKEND_DIR  directory holding `artisan` + `.env` (default: <repo>/backend)
 *   E2E_PHP          php binary (default: "php")
 */

const here = path.dirname(fileURLToPath(import.meta.url));

export const BACKEND_DIR = path.resolve(
  process.env.E2E_BACKEND_DIR ?? path.resolve(here, "..", "..", "backend"),
);

export type Role = "student" | "mentor" | "admin";

export type RoleUser = TestUser & { role: Role };

export type MentorUser = RoleUser & {
  role: "mentor";
  profileId: number;
  slug: string;
};

const MARK = "@@E2E@@";

/** Environment variables forwarded to artisan child processes (workers, tinker). */
export type ArtisanEnv = Record<string, string | undefined>;

/**
 * Runs PHP code inside the Laravel app (tinker). The code receives its arguments as
 * `$args` (decoded from JSON) and must `echo json_encode(...)` its result.
 */
export function phpEval<T = unknown>(
  code: string,
  args: Record<string, unknown> = {},
  env: ArtisanEnv = {},
): T {
  const wrapped = `$args = json_decode(getenv('E2E_ARGS') ?: '{}', true); ${code}`;
  const result = spawnSync(
    process.env.E2E_PHP ?? "php",
    [
      "artisan",
      "tinker",
      `--execute=echo "${MARK}"; ${wrapped.replace(/\r?\n/g, " ")}; echo "${MARK}";`,
    ],
    {
      cwd: BACKEND_DIR,
      env: { ...process.env, ...env, E2E_ARGS: JSON.stringify(args) },
      encoding: "utf8",
      timeout: 60_000,
    },
  );
  const out = `${result.stdout ?? ""}`;
  const start = out.indexOf(MARK);
  const end = out.lastIndexOf(MARK);
  if (start < 0 || end <= start) {
    throw new Error(
      `phpEval failed (exit ${result.status}): ${out.slice(-800)} ${result.stderr ?? ""}`.trim(),
    );
  }
  return JSON.parse(out.slice(start + MARK.length, end)) as T;
}

/** Runs `php artisan <args...>` in the backend dir; returns exit status and output. */
export function artisan(args: string[], env: ArtisanEnv = {}, timeoutMs = 180_000) {
  const result = spawnSync(process.env.E2E_PHP ?? "php", ["artisan", ...args], {
    cwd: BACKEND_DIR,
    env: { ...process.env, ...env },
    encoding: "utf8",
    timeout: timeoutMs,
  });
  return {
    status: result.status,
    stdout: result.stdout ?? "",
    stderr: result.stderr ?? "",
  };
}

export async function createStudent(
  request: APIRequestContext,
  label = "Student",
): Promise<RoleUser> {
  const user = await registerUser(request, label);
  return { ...user, role: "student" };
}

/** Sets `users.role` for a user created through the public API. */
function setRole(userId: number, role: Role) {
  phpEval(
    `App\\Models\\User::whereKey($args['id'])->update(['role' => $args['role'], 'email_verified_at' => now()]); echo json_encode(true);`,
    { id: userId, role },
  );
}

export async function createAdmin(request: APIRequestContext, label = "Admin"): Promise<RoleUser> {
  const user = await registerUser(request, label);
  setRole(user.id, "admin");
  return { ...user, role: "admin" };
}

export type CreateMentorOptions = {
  label?: string;
  /** verification_status; default "approved". */
  verification?: "pending" | "approved" | "rejected";
  /** users.provider_plan_active; default true. */
  planActive?: boolean;
  /** listed in the public marketplace; default true when approved. */
  listed?: boolean;
  /** weekly availability on every weekday (UTC profile timezone); default true. */
  availability?: boolean;
  chatPriceCents?: number;
  zoomPriceCents?: number;
};

/**
 * A mentor registered with `role: "mentor"` through the public API, then given an approved,
 * listed profile, an active provider plan and (optionally) all-week availability in the DB.
 */
export async function createMentor(
  request: APIRequestContext,
  options: CreateMentorOptions = {},
): Promise<MentorUser> {
  const label = options.label ?? "Mentor";
  const suffix = uniqueSuffix();
  const email = `e2e-${label.toLowerCase().replace(/[^a-z0-9]+/g, "-")}-${suffix}@example.test`;
  const name = `E2E ${label} ${suffix}`;
  const response = await postRegister(request, {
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
  expect(response.status(), await response.text()).toBe(201);
  const body = await response.json();
  const verification = options.verification ?? "approved";
  const seeded = phpEval<{ profileId: number; slug: string }>(
    `
    $user = App\\Models\\User::findOrFail($args['id']);
    $user->forceFill(['role' => 'mentor', 'email_verified_at' => now(), 'provider_plan_active' => $args['planActive'], 'provider_plan_activated_at' => $args['planActive'] ? now() : null])->save();
    $profile = App\\Models\\MentorProfile::firstOrCreate(['user_id' => $user->id], ['slug' => App\\Models\\MentorProfile::uniqueSlug($user->name), 'timezone' => 'UTC']);
    $profile->forceFill(['profession' => 'Tutor', 'field' => 'Computer Science', 'university' => 'E2E University', 'bio' => 'Disposable e2e mentor', 'timezone' => 'UTC', 'languages' => ['en'], 'tags' => ['e2e'], 'chat_price_cents' => $args['chat'], 'zoom_price_cents' => $args['zoom'], 'verification_status' => $args['verification'], 'verified_at' => $args['verification'] === 'approved' ? now() : null, 'is_listed' => $args['listed']])->save();
    $profile->availability()->delete();
    if ($args['availability']) { foreach (range(0, 6) as $d) { App\\Models\\MentorAvailability::create(['mentor_profile_id' => $profile->id, 'weekday' => $d, 'start_time' => '00:00', 'end_time' => '23:30', 'slot_minutes' => 30]); } }
    echo json_encode(['profileId' => $profile->id, 'slug' => $profile->slug]);
    `,
    {
      id: body.user.id,
      planActive: options.planActive ?? true,
      verification,
      listed: options.listed ?? verification === "approved",
      availability: options.availability ?? true,
      chat: options.chatPriceCents ?? 2000,
      zoom: options.zoomPriceCents ?? 3000,
    },
  );
  return {
    id: body.user.id,
    name,
    email,
    password: DEFAULT_PASSWORD,
    token: body.token,
    role: "mentor",
    profileId: seeded.profileId,
    slug: seeded.slug,
  };
}

/** Fresh API token for an existing user (new token = new throttle bucket per test). */
export async function freshToken(request: APIRequestContext, user: TestUser): Promise<string> {
  // Login is throttled per IP (60/min, shared with every guest call); wait it out if needed.
  for (let attempt = 0; attempt < 4; attempt += 1) {
    const response = await request.post(`${API_URL}/auth/login`, {
      headers: { Accept: "application/json" },
      data: { email: user.email, password: user.password },
    });
    if (response.status() === 429) {
      const wait = Math.min(65, Math.max(1, Number(response.headers()["retry-after"] ?? 10)));
      await new Promise((resolve) => setTimeout(resolve, wait * 1000));
      continue;
    }
    expect(response.status(), await response.text()).toBe(200);
    return (await response.json()).token as string;
  }
  throw new Error("login stayed throttled");
}

export type SeededLecture = {
  courseId: number;
  lectureId: number;
  summaryId: number;
  title: string;
  markdown: string;
};

/**
 * A finished lecture + summary (status "ready"), for flows that start after processing.
 * The audio file itself is a placeholder row value; nothing re-reads it.
 */
export function seedReadyLecture(
  userId: number,
  options: { title?: string; markdown?: string; transcript?: string; language?: string } = {},
): SeededLecture {
  const suffix = uniqueSuffix();
  const title = options.title ?? `E2E Lecture ${suffix}`;
  const markdown =
    options.markdown ?? `# ${title}\n\nPhotosynthesis converts light into chemical energy.\n`;
  const ids = phpEval<{ courseId: number; lectureId: number; summaryId: number }>(
    `
    $course = App\\Models\\Course::create(['user_id' => $args['user'], 'name' => 'E2E Course ' . $args['suffix']]);
    $lecture = App\\Models\\Lecture::create(['user_id' => $args['user'], 'course_id' => $course->id, 'title' => $args['title'], 'lecture_no' => 1, 'language' => $args['language'], 'use_course_context' => true, 'audio_path' => 'e2e/placeholder.wav', 'audio_mime' => 'audio/wav', 'audio_size' => 1, 'duration_seconds' => 5, 'status' => 'ready']);
    $summary = App\\Models\\Summary::create(['lecture_id' => $lecture->id, 'title' => $args['title'], 'content_markdown' => $args['markdown'], 'transcript' => $args['transcript'], 'language' => $args['language'], 'tokens_used' => 10, 'model' => 'e2e-seed']);
    echo json_encode(['courseId' => $course->id, 'lectureId' => $lecture->id, 'summaryId' => $summary->id]);
    `,
    {
      user: userId,
      suffix,
      title,
      markdown,
      transcript: options.transcript ?? "Photosynthesis converts light into chemical energy.",
      language: options.language ?? "en",
    },
  );
  return { ...ids, title, markdown };
}

/** Marks a booking session as completed directly (used when a flow starts after the session). */
export function forceSessionStatus(sessionId: number, status: string) {
  phpEval(
    `App\\Models\\MentorSession::whereKey($args['id'])->update(['status' => $args['status'], 'completed_at' => $args['status'] === 'completed' ? now() : null]); echo json_encode(true);`,
    { id: sessionId, status },
  );
}

import { spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import type { APIRequestContext } from "@playwright/test";
import { API_URL } from "./env";
import { authHeaders, expect, registerUser, type TestUser } from "./fixtures";

const backendDir = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  "..",
  "..",
  "backend",
);

/** Runs PHP in this worktree's disposable database (never any other DB). */
function tinker(code: string, attempt = 1): string {
  const result = spawnSync("php", ["artisan", "tinker", `--execute=${code}`], {
    cwd: backendDir,
    encoding: "utf8",
    input: "",
    timeout: 60_000,
  });
  if (result.status !== 0) {
    if (attempt < 3) return tinker(code, attempt + 1);
    throw new Error(`tinker failed: ${result.error ?? ""} ${result.stderr || result.stdout}`);
  }
  return result.stdout;
}

/** Registers a student through the API, then promotes the account directly in the DB copy. */
export async function registerAdmin(
  request: APIRequestContext,
  label = "Admin",
): Promise<TestUser> {
  const user = await registerUser(request, label);
  tinker(`\\App\\Models\\User::where('id', ${user.id})->update(['role' => 'admin']);`);
  return user;
}

/** `approved=false` leaves the mentor profile pending (no badge expected). */
export async function registerMentor(
  request: APIRequestContext,
  label = "Mentor",
  approved = true,
): Promise<TestUser> {
  const user = await registerUser(request, label);
  const status = approved ? "approved" : "pending";
  tinker(
    `\\App\\Models\\User::where('id', ${user.id})->update(['role' => 'mentor']);` +
      `\\App\\Models\\MentorProfile::updateOrCreate(['user_id' => ${user.id}], ['slug' => 'e2e-m-${user.id}', 'profession' => 'Tutor', 'field' => 'Biology', 'verification_status' => '${status}']);`,
  );
  return user;
}

export async function apiPost<T = unknown>(
  request: APIRequestContext,
  token: string,
  route: string,
  data: unknown,
  status = 201,
): Promise<T> {
  const response = await request.post(`${API_URL}${route}`, { headers: authHeaders(token), data });
  expect(response.status(), await response.text()).toBe(status);
  return (await response.json()) as T;
}

export async function createThreadViaApi(
  request: APIRequestContext,
  token: string,
  title: string,
  body = "Body of the discussion",
  category = "qa",
): Promise<{ id: number; title: string }> {
  const json = await apiPost<{ thread: { id: number; title: string } }>(
    request,
    token,
    "/forum/threads",
    { title, body, category },
  );
  return json.thread;
}

import { postRegister } from "./register-retry";
import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import type { APIRequestContext } from "@playwright/test";
import { API_URL, DEFAULT_PASSWORD } from "./env";
import { authHeaders, expect, uniqueSuffix, type TestUser } from "./fixtures";

const HERE = path.dirname(fileURLToPath(import.meta.url));
const BACKEND_DIR = process.env.E2E_BACKEND_DIR ?? path.resolve(HERE, "../../backend");

/**
 * Runs one PHP statement against the DISPOSABLE test database of this worktree (never the
 * product API). Used only to grant roles / entitlements that the product intentionally
 * keeps admin-only.
 */
function tinker(code: string) {
  execFileSync("php", ["artisan", "tinker", `--execute=${code}`], {
    cwd: BACKEND_DIR,
    stdio: "pipe",
    env: { ...process.env },
  });
}

export function setRole(email: string, role: "student" | "mentor" | "admin") {
  tinker(`App\\Models\\User::where('email','${email}')->update(['role'=>'${role}']);`);
}

export function setProviderPlan(email: string, active: boolean) {
  const stamp = active ? "now()" : "null";
  tinker(
    `$u=App\\Models\\User::where('email','${email}')->first();` +
      `$u->forceFill(['provider_plan_active'=>${active ? "true" : "false"},'provider_plan_activated_at'=>${stamp}])->save();`,
  );
}

/** Bulk variant for the pagination test: every user whose email contains `fragment`. */
export function setProviderPlanLike(fragment: string, active: boolean) {
  tinker(
    `App\\Models\\User::where('email','like','%${fragment}%')->get()->each(fn($u)=>$u->forceFill(['provider_plan_active'=>${active ? "true" : "false"}])->save());`,
  );
}

async function register(
  request: APIRequestContext,
  label: string,
  role: "student" | "mentor",
): Promise<TestUser> {
  const suffix = uniqueSuffix();
  const email = `e2e-b4-${label}-${suffix}@example.test`;
  const name = `B4 ${label} ${suffix}`;
  const response = await postRegister(request, {
    headers: { Accept: "application/json" },
    data: {
      name,
      email,
      password: DEFAULT_PASSWORD,
      password_confirmation: DEFAULT_PASSWORD,
      age_confirmed: true,
      role,
      locale: "en",
    },
  });
  expect(response.status(), await response.text()).toBe(201);
  const body = await response.json();
  return { id: body.user.id, name, email, password: DEFAULT_PASSWORD, token: body.token };
}

export const registerStudent = (request: APIRequestContext, label = "student") =>
  register(request, label, "student");

/** Registers an account through the public API, then promotes it directly in the test DB. */
export async function createAdmin(request: APIRequestContext): Promise<TestUser> {
  const user = await register(request, "admin", "student");
  setRole(user.email, "admin");
  return user;
}

export type AppliedMentor = TestUser & { slug: string; profileId: number };

/** A mentor application exactly as the sign-up wizard submits it: profile PUT + certificate. */
export async function applyAsMentor(
  request: APIRequestContext,
  label: string,
  profile: Record<string, unknown> = {},
  withCertificate = true,
): Promise<AppliedMentor> {
  const user = await register(request, label, "mentor");
  const put = await request.put(`${API_URL}/mentor/profile`, {
    headers: authHeaders(user.token),
    data: {
      profession: "Tutor",
      field: "Physics",
      university: "Technion",
      degree: "MSc",
      languages: ["English"],
      tags: ["Mechanics"],
      bio: "Initial bio",
      chat_price: 5,
      zoom_price: 20,
      ...profile,
    },
  });
  expect(put.status(), await put.text()).toBe(200);
  if (withCertificate) {
    const upload = await request.post(`${API_URL}/mentor/profile/certificate`, {
      headers: authHeaders(user.token),
      multipart: {
        certificate: {
          name: "certificate.pdf",
          mimeType: "application/pdf",
          buffer: Buffer.from("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"),
        },
      },
    });
    expect(upload.status(), await upload.text()).toBe(201);
  }
  const mine = await request.get(`${API_URL}/mentor/profile`, { headers: authHeaders(user.token) });
  const dto = (await mine.json()).data;
  return { ...user, slug: dto.id, profileId: dto.profile_id };
}

export async function publicMentorSlugs(request: APIRequestContext, query = ""): Promise<string[]> {
  const res = await request.get(`${API_URL}/mentors?per_page=50${query}`);
  return ((await res.json()).data as { id: string }[]).map((m) => m.id);
}

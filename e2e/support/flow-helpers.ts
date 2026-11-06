import { existsSync, readFileSync } from "node:fs";
import process from "node:process";
import type { APIRequestContext, APIResponse } from "@playwright/test";
import { API_URL, MAIL_LOG } from "./env";
import { expect } from "./fixtures";
import { mailLogOffset } from "./mail-log";
import { artisan, type ArtisanEnv } from "./roles";

export { mailLogOffset };

/** Gate for steps that need Agent A-F work from batch 4 to be merged (E2E_BATCH4=1). */
export const BATCH4 = process.env.E2E_BATCH4 === "1";
/** Gate for specs that need the backend started with the stub base URLs (E2E_STUBS=1). */
export const STUBS = process.env.E2E_STUBS === "1";

export type Json = Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any

/** Tiny authenticated API client around Playwright's request context. */
export function apiAs(request: APIRequestContext, token: string | null) {
  const headers: Record<string, string> = { Accept: "application/json" };
  if (token) headers.Authorization = `Bearer ${token}`;
  const url = (p: string) => (p.startsWith("http") ? p : `${API_URL}${p}`);
  return {
    get: (p: string) => request.get(url(p), { headers }),
    post: (p: string, data?: unknown) => request.post(url(p), { headers, data }),
    put: (p: string, data?: unknown) => request.put(url(p), { headers, data }),
    patch: (p: string, data?: unknown) => request.patch(url(p), { headers, data }),
    del: (p: string) => request.delete(url(p), { headers }),
    multipart: (
      p: string,
      multipart: Record<
        string,
        string | number | boolean | { name: string; mimeType: string; buffer: Buffer }
      >,
    ) => request.post(url(p), { headers, multipart }),
  };
}
export type Api = ReturnType<typeof apiAs>;

/** Reads a JSON body and asserts the status first so a failure prints the response. */
export async function expectJson(response: APIResponse, status: number | number[]): Promise<Json> {
  const text = await response.text();
  const allowed = Array.isArray(status) ? status : [status];
  expect(allowed, `HTTP ${response.status()} ${response.url()}: ${text.slice(0, 400)}`).toContain(
    response.status(),
  );
  try {
    return text ? (JSON.parse(text) as Json) : {};
  } catch {
    return {};
  }
}

/** Unwraps `{data: ...}` / `{x: ...}` style envelopes. */
export function unwrap<T = Json>(body: Json, key?: string): T {
  return (key && body[key] !== undefined ? body[key] : (body.data ?? body)) as T;
}

/** A tiny valid mono 8 kHz PCM WAV (silence), `seconds` long. */
export function makeWav(seconds = 1): Buffer {
  const sampleRate = 8000;
  const samples = sampleRate * seconds;
  const data = Buffer.alloc(samples * 2);
  const header = Buffer.alloc(44);
  header.write("RIFF", 0);
  header.writeUInt32LE(36 + data.length, 4);
  header.write("WAVEfmt ", 8);
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20); // PCM
  header.writeUInt16LE(1, 22); // mono
  header.writeUInt32LE(sampleRate, 24);
  header.writeUInt32LE(sampleRate * 2, 28);
  header.writeUInt16LE(2, 32);
  header.writeUInt16LE(16, 34);
  header.write("data", 36);
  header.writeUInt32LE(data.length, 40);
  return Buffer.concat([header, data]);
}

/** Uploads a generated WAV through the public lecture API. */
export async function uploadLecture(
  api: Api,
  options: { title: string; courseName?: string; lectureNo?: number; language?: string },
): Promise<Json> {
  const response = await api.multipart("/lectures", {
    audio: { name: "e2e.wav", mimeType: "audio/wav", buffer: makeWav(1) },
    course_name: options.courseName ?? `E2E Course ${Date.now().toString(36)}`,
    lecture_no: options.lectureNo ?? 1,
    title: options.title,
    language: options.language ?? "en",
    duration_seconds: 1,
  });
  return expectJson(response, 201);
}

/** Runs queued jobs against the worktree DB until the queue is empty. */
export function runQueue(env: ArtisanEnv = {}) {
  const result = artisan(
    ["queue:work", "--stop-when-empty", "--tries=1", "--sleep=0", "--timeout=120"],
    env,
  );
  expect(result.status, `${result.stdout}\n${result.stderr}`).toBe(0);
  return result;
}

/** Polls a lecture until it reports one of the wanted statuses; returns the lecture. */
export async function waitForLectureStatus(
  api: Api,
  lectureId: number,
  wanted: string | string[],
  timeout = 60_000,
): Promise<Json> {
  const set = Array.isArray(wanted) ? wanted : [wanted];
  let last: Json = {};
  await expect
    .poll(
      async () => {
        const body = await expectJson(await api.get(`/lectures/${lectureId}`), 200);
        last = body;
        return String(body.status);
      },
      { timeout, message: `lecture ${lectureId} status in ${set.join("/")}` },
    )
    .toMatch(new RegExp(`^(${set.join("|")})$`));
  return last;
}

/** Polls a session until it has the wanted status. */
export async function waitForSessionStatus(
  api: Api,
  sessionId: number,
  wanted: string,
  timeout = 20_000,
) {
  await expect
    .poll(
      async () => {
        const body = await expectJson(await api.get(`/sessions/${sessionId}`), 200);
        return String(unwrap<Json>(body).status);
      },
      { timeout, message: `session ${sessionId} -> ${wanted}` },
    )
    .toBe(wanted);
}

/** Mail text appended to the log (MAIL_MAILER=log) after `offset`. */
export function mailSince(offset: number): string {
  if (!existsSync(MAIL_LOG)) return "";
  return readFileSync(MAIL_LOG).subarray(offset).toString("utf8");
}

/** Next date (YYYY-MM-DD) at least `days` ahead, in UTC, plus a slot time. */
export function futureSlot(days = 3, time = "10:00") {
  const d = new Date(Date.now() + days * 86_400_000);
  const date = d.toISOString().slice(0, 10);
  return { date, time, iso: `${date}T${time}:00.000Z` };
}

/** Plays down a non-2xx so the permission matrix can report instead of throwing. */
export function isServerError(status: number) {
  return status >= 500;
}

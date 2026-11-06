#!/usr/bin/env node
/**
 * Standalone contract check for the two stubs (no backend needed):
 *   node e2e/support/stubs/selfcheck.mjs
 * Starts both stubs on ephemeral ports and asserts the response shapes the current
 * GeminiService / GoogleService / GoogleCalendarService parse. Exits non-zero on failure.
 */
import assert from "node:assert/strict";
import process from "node:process";
import { createServer as gemini } from "./fake-gemini.mjs";
import { createServer as google } from "./fake-google.mjs";

function listen(server) {
  return new Promise((resolve) =>
    server.listen(0, "127.0.0.1", () => resolve(server.address().port)),
  );
}

let checks = 0;
const ok = (cond, msg) => {
  assert.ok(cond, msg);
  checks += 1;
};

async function req(base, method, path, { json, form, headers = {}, redirect = "manual" } = {}) {
  const init = { method, headers: { ...headers }, redirect };
  if (json !== undefined) {
    init.body = JSON.stringify(json);
    init.headers["content-type"] = "application/json";
  }
  if (form) {
    init.body = new URLSearchParams(form).toString();
    init.headers["content-type"] = "application/x-www-form-urlencoded";
  }
  const res = await fetch(base + path, init);
  const text = await res.text();
  let data = null;
  try {
    data = JSON.parse(text);
  } catch {
    data = null;
  }
  return { res, text, data };
}

/** Mirrors GeminiService::extractText(). */
function extractText(result) {
  const parts = result?.candidates?.[0]?.content?.parts ?? [];
  return parts
    .filter((p) => p.thought !== true)
    .map((p) => p.text ?? "")
    .join("");
}

const sys = (text) => ({
  systemInstruction: { parts: [{ text }] },
  contents: [{ parts: [{ text: "Title: Cell Biology\n\nStudent question:\nWhy?" }] }],
});

async function geminiChecks() {
  const server = gemini(0);
  const port = await listen(server);
  const base = `http://127.0.0.1:${port}`;

  // Resumable upload, exactly as uploadAudio() does it.
  const start = await req(base, "POST", "/upload/v1beta/files", {
    json: { file: { display_name: "a.wav" } },
    headers: { "x-goog-api-key": "stub", "x-goog-upload-header-content-type": "audio/wav" },
  });
  ok(start.res.status === 200, "upload start 200");
  const uploadUrl = start.res.headers.get("x-goog-upload-url");
  ok(uploadUrl?.startsWith(base), "X-Goog-Upload-URL header present");
  const fin = await fetch(uploadUrl, { method: "POST", body: "RIFFxxxx" });
  const finJson = await fin.json();
  ok(
    finJson.file.name.startsWith("files/") &&
      finJson.file.uri &&
      finJson.file.mimeType === "audio/wav",
    "file handle",
  );
  ok(finJson.file.state === "ACTIVE", "file ACTIVE");

  // PROCESSING -> ACTIVE polling.
  await req(base, "POST", "/__control", { json: { processingPolls: 2 } });
  const s2 = await req(base, "POST", "/upload/v1beta/files", { json: {} });
  const f2 = await (
    await fetch(s2.res.headers.get("x-goog-upload-url"), { method: "POST", body: "x" })
  ).json();
  ok(f2.file.state === "PROCESSING", "PROCESSING after upload");
  const poll1 = await req(base, "GET", `/v1beta/${f2.file.name}`);
  const poll2 = await req(base, "GET", `/v1beta/${f2.file.name}`);
  ok(poll1.data.state === "PROCESSING" && poll2.data.state === "ACTIVE", "poll flips to ACTIVE");
  const del = await req(base, "DELETE", `/v1beta/${f2.file.name}`);
  ok(del.res.status === 200, "file delete");
  await req(base, "POST", "/__reset");

  // Transcribe via interactions (default transcribe model).
  const inter = await req(base, "POST", "/v1beta/interactions", {
    json: { model: "gemini-3.5-transcribe", input: [] },
  });
  ok(
    typeof inter.data.output_text === "string" &&
      inter.data.output_text.includes("STUB-TRANSCRIPT"),
    "interactions output_text",
  );

  const gen = async (system) =>
    (
      await req(base, "POST", "/v1beta/models/gemini-3.6-flash:generateContent", {
        json: sys(system),
      })
    ).data;
  ok(
    extractText(await gen("You transcribe university lecture recordings verbatim.")).includes(
      "STUB-TRANSCRIPT",
    ),
    "fallback transcript",
  );
  const summary = extractText(await gen("You are an expert educational content summarizer."));
  ok(
    summary.includes("STUB-SUMMARY") && summary.includes("Cell Biology"),
    "summary markdown echoes title",
  );
  const cards = JSON.parse(
    extractText(await gen("You are an expert at creating educational flashcards.")),
  );
  ok(cards.length >= 2 && cards.every((c) => c.front && c.back), "flashcards JSON");
  const quiz = JSON.parse(
    extractText(
      await gen(
        "You are an expert at writing university-level multiple-choice assessment questions.",
      ),
    ),
  );
  ok(
    quiz.length === 8 &&
      quiz.every((q) => q.options.length === 4 && Number.isInteger(q.correct_index)),
    "quiz JSON",
  );
  const gloss = JSON.parse(
    extractText(await gen("You build concise study glossaries from university lecture material.")),
  );
  ok(
    gloss.every((g) => g.term && g.definition),
    "glossary JSON",
  );
  const ask = extractText(await gen("You are a patient study tutor."));
  ok(ask === "STUB-ANSWER: Why?", `ask echoes the question (${ask})`);
  const usage = (await gen("x")).usageMetadata.totalTokenCount;
  ok(usage > 0, "usageMetadata.totalTokenCount");

  // Failure modes: control (counted) and per-request marker.
  await req(base, "POST", "/__control", { json: { mode: "500", stage: "summarize", times: 1 } });
  const fail = await req(base, "POST", "/v1beta/models/m:generateContent", {
    json: sys("You are an expert educational content summarizer."),
  });
  ok(fail.res.status === 500, "controlled 500");
  const after = await req(base, "POST", "/v1beta/models/m:generateContent", {
    json: sys("You are an expert educational content summarizer."),
  });
  ok(after.res.status === 200, "recovers after `times`");
  const limited = {
    ...sys("You are a patient study tutor."),
    contents: [{ parts: [{ text: "E2E_FAIL_429" }] }],
  };
  const r429 = await req(base, "POST", "/v1beta/models/m:generateContent", { json: limited });
  ok(r429.res.status === 429, "marker 429");
  const malformed = await req(base, "POST", "/v1beta/models/m:generateContent", {
    json: { ...limited, contents: [{ parts: [{ text: "E2E_FAIL_MALFORMED" }] }] },
  });
  ok(malformed.data === null && malformed.res.status === 200, "malformed JSON body");
  const empty = await req(base, "POST", "/v1beta/models/m:generateContent", {
    json: { ...limited, contents: [{ parts: [{ text: "E2E_FAIL_EMPTY" }] }] },
  });
  ok(extractText(empty.data) === "", "empty text");
  const log = await req(base, "GET", "/__requests");
  ok(
    log.data.data.some((r) => r.stage === "summarize"),
    "requests recorded",
  );
  server.close();
}

async function googleChecks() {
  const server = google(0);
  const port = await listen(server);
  const base = `http://127.0.0.1:${port}`;

  // Consent redirect carries code + state back to redirect_uri.
  const consent = await req(
    base,
    "GET",
    "/o/oauth2/v2/auth?redirect_uri=http%3A%2F%2Fapp.test%2Fcb&state=S1&scope=a+b&login_hint=u1%40example.test",
  );
  ok(consent.res.status === 302, "consent 302");
  const loc = new URL(consent.res.headers.get("location"));
  ok(
    loc.origin === "http://app.test" &&
      loc.searchParams.get("state") === "S1" &&
      loc.searchParams.get("scope") === "a b",
    "redirect params",
  );
  const code = loc.searchParams.get("code");

  const tok = await req(base, "POST", "/token", {
    form: { grant_type: "authorization_code", code },
  });
  ok(
    tok.data.access_token && tok.data.refresh_token && tok.data.expires_in === 3600,
    "token exchange",
  );
  const info = await req(base, "GET", "/oauth2/v3/userinfo", {
    headers: { authorization: `Bearer ${tok.data.access_token}` },
  });
  ok(info.data.email === "u1@example.test" && info.data.sub, "userinfo");
  const refreshed = await req(base, "POST", "/token", {
    form: { grant_type: "refresh_token", refresh_token: tok.data.refresh_token },
  });
  ok(
    refreshed.data.access_token && refreshed.data.access_token !== tok.data.access_token,
    "refresh issues a new access token",
  );
  await req(base, "POST", "/__control", { json: { refreshFails: true } });
  const dead = await req(base, "POST", "/token", {
    form: { grant_type: "refresh_token", refresh_token: tok.data.refresh_token },
  });
  ok(
    dead.res.status === 400 && dead.data.error === "invalid_grant",
    "invalid_grant (GoogleService forgets credentials on this)",
  );
  await req(base, "POST", "/__control", { json: { refreshFails: false } });
  const revoke = await req(base, "POST", "/revoke", { form: { token: tok.data.access_token } });
  ok(revoke.res.status === 200, "revoke");

  // Calendar: insert / list / patch / delete / 410.
  const auth = { authorization: `Bearer ${refreshed.data.access_token}` };
  const events = "/calendar/v3/calendars/primary/events";
  const start = new Date(Date.now() + 3_600_000).toISOString();
  const end = new Date(Date.now() + 7_200_000).toISOString();
  const none = await req(base, "GET", events, { headers: auth });
  ok(
    Array.isArray(none.data.items) && none.data.items.length === 0 && none.data.nextSyncToken,
    "empty list shape",
  );
  const created = await req(base, "POST", events, {
    headers: auth,
    json: { summary: "Talimi", start: { dateTime: start }, end: { dateTime: end } },
  });
  ok(created.data.id && created.data.status === "confirmed", "insert returns id");
  const list = await req(
    base,
    "GET",
    `${events}?timeMin=${encodeURIComponent(new Date().toISOString())}&timeMax=${encodeURIComponent(new Date(Date.now() + 86_400_000).toISOString())}`,
    { headers: auth },
  );
  ok(
    list.data.items.length === 1 && list.data.items[0].summary === "Talimi",
    "list returns the event",
  );
  const patched = await req(base, "PATCH", `${events}/${created.data.id}`, {
    headers: auth,
    json: { summary: "Renamed" },
  });
  ok(patched.data.summary === "Renamed" && patched.data.start.dateTime === start, "patch merges");
  const missing = await req(base, "PATCH", `${events}/nope`, {
    headers: auth,
    json: { summary: "x" },
  });
  ok(missing.res.status === 404, "patch unknown -> 404 (updateCalendarEvent returns false)");
  const del = await req(base, "DELETE", `${events}/${created.data.id}`, { headers: auth });
  ok(del.res.status === 204, "delete 204");
  const del2 = await req(base, "DELETE", `${events}/${created.data.id}`, { headers: auth });
  ok(del2.res.status === 410, "delete again -> 410 (allowed by deleteCalendarEvent)");
  const gone = await req(base, "GET", events, { headers: auth });
  ok(gone.data.items.length === 0, "deleted events are hidden");

  // Sync tokens + forced 410.
  const sync1 = await req(base, "GET", events, { headers: auth });
  await req(base, "POST", "/__seed", {
    json: { user: "u1@example.test", summary: "Ext", start, end },
  });
  const delta = await req(base, "GET", `${events}?syncToken=${sync1.data.nextSyncToken}`, {
    headers: auth,
  });
  ok(
    delta.data.items.length === 1 && delta.data.items[0].summary === "Ext",
    "syncToken returns only changes",
  );
  await req(base, "POST", "/__control", { json: { expireSync: true } });
  const expired = await req(base, "GET", `${events}?syncToken=${delta.data.nextSyncToken}`, {
    headers: auth,
  });
  ok(
    expired.res.status === 410 && expired.data.error.errors[0].reason === "fullSyncRequired",
    "410 fullSyncRequired",
  );
  await req(base, "POST", "/__control", {
    json: { expireSync: false, failNext: { status: 429, times: 1, reason: "rateLimitExceeded" } },
  });
  const limited = await req(base, "GET", events, { headers: auth });
  ok(
    limited.res.status === 429 && limited.data.error.errors[0].reason === "rateLimitExceeded",
    "forced 429",
  );
  const unauth = await req(base, "GET", events, { headers: { authorization: "Bearer bogus" } });
  ok(unauth.res.status === 401, "bad token -> 401");
  const drive = await req(base, "GET", "/drive/v3/files", { headers: auth });
  ok(Array.isArray(drive.data.files), "drive files");
  server.close();
}

await geminiChecks();
await googleChecks();
console.log(`stub selfcheck passed (${checks} assertions)`);
process.exit(0);

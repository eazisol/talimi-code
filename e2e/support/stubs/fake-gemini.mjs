#!/usr/bin/env node
/**
 * Fake Gemini API for local E2E runs. Plain node, no dependencies.
 *
 *   node e2e/support/stubs/fake-gemini.mjs [--port 8497]      (or STUB_PORT / PORT)
 *
 * Mirrors exactly the calls backend/app/Services/GeminiService.php makes:
 *   POST   /upload/v1beta/files                    resumable upload start  -> X-Goog-Upload-URL header
 *   POST   /upload-session/{id}                    upload + finalize       -> {file:{name,uri,mimeType,state}}
 *   GET    /v1beta/files/{id}                      state poll              -> {name,state}
 *   DELETE /v1beta/files/{id}                      cleanup                 -> {}
 *   POST   /v1beta/interactions                    *-transcribe models     -> {output_text}
 *   POST   /v1beta/models/{model}:generateContent  transcription fallback, summary, flashcards,
 *                                                  quiz, glossary, ask-AI  -> {candidates:[{content:{parts:[{text}]}}], usageMetadata}
 *
 * Control surface (never called by the backend):
 *   GET  /__health                    -> {ok:true}
 *   GET  /__requests                  -> recorded requests (newest last)
 *   POST /__reset                     -> clears requests + failure rules
 *   POST /__control {mode, stage, times, processingPolls}
 *        mode   : ok | 500 | 429 | 400 | malformed | empty | blocked
 *        stage  : transcribe | summarize | flashcards | quiz | glossary | ask | any   (default any)
 *        times  : how many matching calls fail before behaving again (0 = until reset)
 *        processingPolls : uploaded files report PROCESSING for N polls before ACTIVE
 *
 * Per-request failure markers (no control call needed, safe with many users in parallel):
 * if the request body contains the text E2E_FAIL_500 / E2E_FAIL_429 / E2E_FAIL_MALFORMED /
 * E2E_FAIL_EMPTY the matching failure is returned. Lecture titles and ask-AI questions end up
 * in the summarise / ask prompts, so put the marker there.
 */
import http from "node:http";
import process from "node:process";

function argPort() {
  const i = process.argv.indexOf("--port");
  if (i >= 0) return Number(process.argv[i + 1]);
  return Number(process.env.STUB_PORT ?? process.env.PORT ?? 8497);
}

const state = {
  requests: [],
  rules: [], // {mode, stage, remaining}
  processingPolls: 0,
  files: new Map(), // id -> {mime, polls}
  seq: 0,
};

const MARKERS = {
  E2E_FAIL_500: "500",
  E2E_FAIL_429: "429",
  E2E_FAIL_MALFORMED: "malformed",
  E2E_FAIL_EMPTY: "empty",
};

export function classify(url, body) {
  if (url.startsWith("/v1beta/interactions")) return "transcribe";
  const system = JSON.stringify(body?.systemInstruction ?? "");
  if (/transcribe university lecture/i.test(system)) return "transcribe";
  if (/educational content summarizer/i.test(system)) return "summarize";
  if (/educational flashcards/i.test(system)) return "flashcards";
  if (/multiple-choice assessment/i.test(system)) return "quiz";
  if (/study glossaries/i.test(system)) return "glossary";
  if (/study tutor/i.test(system)) return "ask";
  return "other";
}

function textOf(body) {
  return JSON.stringify(body ?? {});
}

function lastUserText(body) {
  const parts = body?.contents?.[0]?.parts ?? [];
  return parts.map((p) => p.text ?? "").join("\n");
}

function pickFailure(stage, raw) {
  for (const [marker, mode] of Object.entries(MARKERS)) {
    if (raw.includes(marker)) return mode;
  }
  for (const rule of state.rules) {
    if (rule.stage !== "any" && rule.stage !== stage) continue;
    if (rule.mode === "ok") continue;
    if (rule.remaining === 0) continue; // exhausted
    if (rule.remaining > 0) rule.remaining -= 1;
    return rule.mode;
  }
  return null;
}

function candidates(text, tokens = 42) {
  return {
    candidates: [{ content: { role: "model", parts: [{ text }] }, finishReason: "STOP" }],
    usageMetadata: {
      promptTokenCount: 10,
      candidatesTokenCount: tokens - 10,
      totalTokenCount: tokens,
    },
  };
}

export function successFor(stage, body) {
  const prompt = lastUserText(body);
  switch (stage) {
    case "transcribe":
      return "STUB-TRANSCRIPT: Photosynthesis converts light energy into chemical energy stored in glucose.";
    case "summarize": {
      const title = /Title: (.*)/.exec(prompt)?.[1]?.trim() || "Lecture";
      return `# Summary: ${title}\n\nSTUB-SUMMARY\n\n## Key points\n\n- Photosynthesis converts light energy into chemical energy.\n- Chlorophyll absorbs light.\n\n## Key terms\n\n- **Glucose**: the sugar produced.\n`;
    }
    case "flashcards":
      return JSON.stringify([
        { front: "What does photosynthesis convert?", back: "Light energy into chemical energy." },
        { front: "Which pigment absorbs light?", back: "Chlorophyll." },
      ]);
    case "quiz":
      return JSON.stringify(
        Array.from({ length: 8 }, (_, i) => ({
          question: `Stub question ${i + 1}?`,
          options: ["Alpha", "Beta", "Gamma", "Delta"],
          correct_index: i % 4,
          explanation: "Because the stub says so.",
        })),
      );
    case "glossary":
      return JSON.stringify([
        { term: "Photosynthesis", definition: "Conversion of light into chemical energy." },
        { term: "Chlorophyll", definition: "The pigment that absorbs light." },
      ]);
    case "ask": {
      const question = /Student question:\n([\s\S]*)$/.exec(prompt)?.[1]?.trim() ?? "";
      return `STUB-ANSWER: ${question.slice(0, 200)}`;
    }
    default:
      return "STUB-OK";
  }
}

function readBody(req) {
  return new Promise((resolve) => {
    const chunks = [];
    req.on("data", (c) => chunks.push(c));
    req.on("end", () => resolve(Buffer.concat(chunks)));
  });
}

function send(res, status, payload, headers = {}) {
  const body = typeof payload === "string" ? payload : JSON.stringify(payload);
  res.writeHead(status, { "content-type": "application/json", ...headers });
  res.end(body);
}

function failure(res, mode, stage) {
  switch (mode) {
    case "500":
      return send(res, 500, {
        error: { code: 500, status: "INTERNAL", message: `stub ${stage} failure` },
      });
    case "429":
      return send(
        res,
        429,
        { error: { code: 429, status: "RESOURCE_EXHAUSTED", message: "stub quota exceeded" } },
        { "retry-after": "1" },
      );
    case "400":
      return send(res, 400, {
        error: { code: 400, status: "INVALID_ARGUMENT", message: "Invalid input received" },
      });
    case "blocked":
      return send(res, 200, { promptFeedback: { blockReason: "SAFETY" } });
    case "malformed":
      return send(res, 200, "this is { not json");
    case "empty":
      return send(res, 200, candidates(""));
    default:
      return send(res, 500, { error: { message: "unknown stub mode" } });
  }
}

export function createServer(port) {
  return http.createServer(async (req, res) => {
    const url = new URL(req.url ?? "/", `http://${req.headers.host ?? "127.0.0.1"}`);
    const pathname = url.pathname;
    const origin = `http://${req.headers.host}`;
    const raw = (await readBody(req)).toString("utf8");
    let json = null;
    try {
      json = raw && raw.trim().startsWith("{") ? JSON.parse(raw) : null;
    } catch {
      json = null;
    }

    if (pathname === "/__health") return send(res, 200, { ok: true, port });
    if (pathname === "/__requests") return send(res, 200, { data: state.requests });
    if (pathname === "/__reset") {
      state.requests = [];
      state.rules = [];
      state.processingPolls = 0;
      state.files.clear();
      return send(res, 200, { ok: true });
    }
    if (pathname === "/__control" && req.method === "POST") {
      const c = json ?? {};
      if (c.processingPolls !== undefined) state.processingPolls = Number(c.processingPolls);
      if (c.mode) {
        const times = Number(c.times ?? 0);
        state.rules.push({
          mode: String(c.mode),
          stage: c.stage ?? "any",
          remaining: times > 0 ? times : -1,
        });
      }
      return send(res, 200, { ok: true, rules: state.rules });
    }

    const record = {
      method: req.method,
      path: pathname,
      key: req.headers["x-goog-api-key"] ?? null,
    };

    // --- Files API ---------------------------------------------------------------------
    if (req.method === "POST" && pathname === "/upload/v1beta/files") {
      const id = `stub${++state.seq}`;
      state.files.set(id, {
        mime: req.headers["x-goog-upload-header-content-type"] ?? "audio/wav",
        polls: 0,
      });
      state.requests.push({ ...record, stage: "upload-start" });
      return send(res, 200, {}, { "x-goog-upload-url": `${origin}/upload-session/${id}` });
    }
    const session = /^\/upload-session\/([^/]+)$/.exec(pathname);
    if (req.method === "POST" && session) {
      const id = session[1];
      const file = state.files.get(id) ?? { mime: "audio/wav", polls: 0 };
      state.files.set(id, file);
      state.requests.push({ ...record, stage: "upload-finalize", bytes: raw.length });
      return send(res, 200, {
        file: {
          name: `files/${id}`,
          uri: `${origin}/v1beta/files/${id}`,
          mimeType: file.mime,
          state: state.processingPolls > 0 ? "PROCESSING" : "ACTIVE",
        },
      });
    }
    const fileMatch = /^\/v1beta\/files\/([^/]+)$/.exec(pathname);
    if (fileMatch) {
      const id = fileMatch[1];
      const file = state.files.get(id);
      if (req.method === "DELETE") {
        state.files.delete(id);
        state.requests.push({ ...record, stage: "file-delete" });
        return send(res, 200, {});
      }
      if (req.method === "GET") {
        if (!file) return send(res, 404, { error: { code: 404, message: "file not found" } });
        file.polls += 1;
        state.requests.push({ ...record, stage: "file-poll" });
        return send(res, 200, {
          name: `files/${id}`,
          state: file.polls >= state.processingPolls ? "ACTIVE" : "PROCESSING",
        });
      }
    }

    // --- Transcription via interactions ------------------------------------------------
    if (req.method === "POST" && pathname === "/v1beta/interactions") {
      const stage = "transcribe";
      state.requests.push({ ...record, stage, model: json?.model ?? null });
      const mode = pickFailure(stage, raw);
      if (mode === "empty") return send(res, 200, { output_text: "" });
      if (mode) return failure(res, mode, stage);
      return send(res, 200, {
        output_text: successFor(stage, json),
        usageMetadata: { totalTokenCount: 30 },
      });
    }

    // --- generateContent ---------------------------------------------------------------
    const gen = /^\/v1beta\/models\/([^/:]+):generateContent$/.exec(pathname);
    if (req.method === "POST" && gen) {
      const stage = classify(pathname, json);
      state.requests.push({ ...record, stage, model: gen[1] });
      const mode = pickFailure(stage, textOf(json));
      if (mode) return failure(res, mode, stage);
      return send(res, 200, candidates(successFor(stage, json)));
    }

    state.requests.push({ ...record, stage: "unknown" });
    return send(res, 404, {
      error: { code: 404, message: `stub: no route ${req.method} ${pathname}` },
    });
  });
}

if (process.argv[1]?.endsWith("fake-gemini.mjs")) {
  const port = argPort();
  createServer(port).listen(port, "127.0.0.1", () => {
    console.log(`fake-gemini listening on http://127.0.0.1:${port}`);
  });
}

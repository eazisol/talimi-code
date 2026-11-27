#!/usr/bin/env node
/**
 * Minimal local stand-in for Gemini's generateContent (batch 4, Agent B). No network, no keys.
 * Contract: audit/remediation/ai-provider-contract-batch4.md
 *
 *   AI_STUB_PORT=8492 node e2e/support/ai-stub.mjs
 *   backend .env: GEMINI_BASE_URL=http://127.0.0.1:8492  GEMINI_API_KEY=stub-key
 *
 * Behaviour is keyed off markers inside the prompt text (so tests stay deterministic and
 * parallel-safe): [[500]] -> HTTP 500, [[429]] -> HTTP 429, [[503]] -> HTTP 503,
 * [[safety]] -> SAFETY finish, [[empty]] -> empty text, [[badjson]] -> unparseable JSON,
 * [[slow]] -> answers after 6s (for client-timeout tests). Otherwise a good answer.
 * GET /__requests returns the number of generateContent calls seen (for assertions).
 */
import { createServer } from "node:http";

const port = Number(process.env.AI_STUB_PORT ?? 8492);
let calls = 0;

function readBody(req) {
  return new Promise((resolve) => {
    const chunks = [];
    req.on("data", (c) => chunks.push(c));
    req.on("end", () => resolve(Buffer.concat(chunks).toString("utf8")));
  });
}

function send(res, status, body) {
  res.writeHead(status, { "content-type": "application/json" });
  res.end(JSON.stringify(body));
}

function candidate(text) {
  return {
    candidates: [{ content: { role: "model", parts: [{ text }] }, finishReason: "STOP", index: 0 }],
    usageMetadata: { promptTokenCount: 10, candidatesTokenCount: 10, totalTokenCount: 20 },
  };
}

createServer(async (req, res) => {
  const url = new URL(req.url, "http://stub");
  if (url.pathname === "/__requests") return send(res, 200, { calls });
  const match = /^\/v1beta\/models\/([^:]+):generateContent$/.exec(url.pathname);
  if (req.method !== "POST" || !match)
    return send(res, 404, { error: { code: 404, message: "stub: not found" } });

  calls += 1;
  const raw = await readBody(req);
  let payload = {};
  try {
    payload = JSON.parse(raw);
  } catch {
    return send(res, 400, { error: { code: 400, message: "stub: bad JSON" } });
  }
  const prompt = JSON.stringify(payload.contents ?? "");
  const system = JSON.stringify(payload.systemInstruction ?? "");
  const schema = JSON.stringify(payload.generationConfig?.responseSchema ?? "");

  if (prompt.includes("[[500]]"))
    return send(res, 500, {
      error: { code: 500, message: "Internal error encountered.", status: "INTERNAL" },
    });
  if (prompt.includes("[[429]]"))
    return send(res, 429, {
      error: {
        code: 429,
        message: "Resource has been exhausted (e.g. check quota).",
        status: "RESOURCE_EXHAUSTED",
      },
    });
  if (prompt.includes("[[503]]"))
    return send(res, 503, {
      error: {
        code: 503,
        message: "The model is overloaded. Please try again later.",
        status: "UNAVAILABLE",
      },
    });
  if (prompt.includes("[[safety]]"))
    return send(res, 200, { candidates: [{ finishReason: "SAFETY", index: 0 }] });
  if (prompt.includes("[[slow]]")) await new Promise((r) => setTimeout(r, 6000));
  if (prompt.includes("[[empty]]")) return send(res, 200, candidate(""));
  if (prompt.includes("[[badjson]]")) return send(res, 200, candidate('[{"question": "cut off'));

  if (schema.includes('"term"')) {
    return send(
      res,
      200,
      candidate(
        JSON.stringify([
          { term: "Mitochondria", definition: "The organelle that produces ATP." },
          { term: "ATP", definition: "The cell's energy currency." },
        ]),
      ),
    );
  }
  if (schema.includes('"correct_index"')) {
    return send(
      res,
      200,
      candidate(
        JSON.stringify([
          {
            question: "What do mitochondria produce?",
            options: ["ATP", "DNA", "Lipids", "Water"],
            correct_index: 0,
            explanation: "They make ATP.",
          },
          {
            question: "Which organelle stores DNA?",
            options: ["Ribosome", "Nucleus", "Golgi", "Vacuole"],
            correct_index: 1,
            explanation: "The nucleus holds DNA.",
          },
          {
            question: "What is ATP?",
            options: ["A protein", "A sugar", "Energy currency", "A vitamin"],
            correct_index: 2,
            explanation: "It stores energy.",
          },
        ]),
      ),
    );
  }
  if (system.includes("study tutor")) {
    return send(res, 200, candidate("Mitochondria produce ATP, the cell's energy currency."));
  }
  if (system.includes("writing assistant")) {
    return send(
      res,
      200,
      candidate(JSON.stringify({ original: "ATP is stuff.", proposed: "ATP is the cell's primary energy currency." })),
    );
  }
  if (system.includes("data visualization")) {
    if (prompt.includes("[[no-graph]]")) {
      return send(res, 200, candidate(JSON.stringify({ type: null })));
    }
    return send(
      res,
      200,
      candidate(JSON.stringify({ type: "bar", title: "Cellular Efficiency", labels: ["Mitochondria", "Nucleus"], data: [95, 5] })),
    );
  }
  return send(res, 200, candidate("# Summary\n\nStub summary."));
}).listen(port, "127.0.0.1", () => console.log(`ai-stub listening on ${port}`));

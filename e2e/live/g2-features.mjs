// Gemini live verification: ONE call per AI feature on the synthetic 5-minute summary (no retries on success, no loops).
// Usage: node g2-features.mjs <account-tag> <summary-id>
import { accounts, post, get } from "./lib.mjs";
const [tag, summaryId] = process.argv.slice(2);
const a = accounts[tag];
const token = (await post("/auth/login", { email: a.email, password: a.password })).json.token;
const out = {};
const run = async (name, fn) => {
  const t0 = Date.now();
  const r = await fn();
  out[name] = { status: r.status, ms: Date.now() - t0, head: r.text.replace(/\s+/g, " ").slice(0, 260) };
  console.log(name, out[name].status, out[name].ms + "ms", out[name].head);
};
const id = Number(summaryId);
await run("quiz", () => post("/quizzes", { summary_id: id, count: 5 }, { token, timeout: 180000 }));
await run("glossary", () => post("/glossary/generate", { summary_id: id, count: 5 }, { token, timeout: 180000 }));
await run("ask", () => post("/ask", { summary_id: id, question: "What does chlorophyll do during photosynthesis?" }, { token, timeout: 180000 }));
await run("assistant", () => post("/assistant/chat", { message: "Give me a one-line plan to revise this week's lecture.", locale: "en" }, { token, timeout: 180000 }));
const decks = await get("/decks", { token });
console.log("decks", decks.status, decks.text.slice(0, 300));

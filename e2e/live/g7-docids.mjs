// Read-only: rebuilds .work/doc-ids.json for account h (summary ids used by s11): no AI call.
import { writeFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, get, post } from "./lib.mjs";
const a = accounts.h;
const t = (await post("/auth/login", { email: a.email, password: a.password })).json.token;
const r = (await get("/summaries?per_page=50", { token: t })).json;
const list = r?.data ?? r?.summaries ?? [];
console.log(list.map((s) => `${s.id}:${s.title}:${(s.language ?? "")}`).join("\n"));
const find = (re) => list.find((s) => re.test(`${s.title} ${s.content_markdown ?? ""}`));
const manual = find(/manual|notes/i), txt = find(/equilibrium|txt|text/i);
console.log("manual", manual?.id, "txt", txt?.id);
if (manual && txt) writeFileSync(path.join(WORK, "doc-ids.json"), JSON.stringify({ manual: { summary: manual.id }, txt: { summary: txt.id } }));

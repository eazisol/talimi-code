import { readFileSync } from "node:fs";
import { accounts, get, post } from "./lib.mjs";
const t = (await post("/auth/login", { email: accounts.h.email, password: accounts.h.password })).json.token;
const doc = JSON.parse(readFileSync(".work/doc-ids.json", "utf8"));
const r = (await get(`/summaries/${doc.txt.summary}`, { token: t })).json;
const h = String((r.summary ?? r.data ?? r).content_html ?? "");
console.log("len", h.length, "mark", /<mark/.test(h), "table", /<table/.test(h), "img", /<img/.test(h), "updated", (r.summary ?? r.data ?? r).updated_at);
console.log(h.slice(0, 400));

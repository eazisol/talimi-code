// Read-only: does a long synthetic transcript reach the LAST spoken section? (silent-truncation check, no AI calls)
import { accounts, get, post } from "./lib.mjs";
const ids = process.argv.slice(2).map(Number);
for (const [tag, a] of Object.entries(accounts)) {
  const t = (await post("/auth/login", { email: a.email, password: a.password })).json?.token;
  if (!t) continue;
  for (const id of ids) {
    const l = (await get(`/lectures/${id}`, { token: t })).json;
    const lec = l?.lecture ?? l?.data ?? l;
    if (!lec?.id) continue;
    const sid = lec.summary?.id ?? lec.summary_id;
    const s = sid ? (await get(`/summaries/${sid}`, { token: t })).json : null;
    const sum = s?.summary ?? s?.data ?? s;
    const tr = String(sum?.transcript ?? "");
    const nums = [...tr.matchAll(/section\s+(\d+)/gi)].map((m) => +m[1]);
    console.log(tag, id, "dur_s", lec.duration_seconds, "words", tr.split(/\s+/).filter(Boolean).length, "lastSection", Math.max(0, ...nums), "summaryId", sid);
  }
}

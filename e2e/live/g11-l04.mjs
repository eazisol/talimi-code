// Read-only: is the uploaded recording deleted once the summary is ready (L-04)? Looks at lecture fields only; no AI call.
import { accounts, get, post } from "./lib.mjs";
for (const [tag, ids] of [["g5", [38, 39, 40]], ["g8", [45]]]) {
  const a = accounts[tag];
  const t = (await post("/auth/login", { email: a.email, password: a.password })).json.token;
  for (const id of ids) {
    const l = (await get(`/lectures/${id}`, { token: t })).json; const lec = l.lecture ?? l.data ?? l;
    console.log(tag, id, lec.status, Object.entries(lec).filter(([k]) => /audio|file|deleted|recording|source/i.test(k)).map(([k, v]) => `${k}=${typeof v === "object" ? JSON.stringify(v) : v}`).join(" "));
  }
}

// Read-only: lists lectures + statuses of the QA accounts (no AI calls).
import { accounts, get, post } from "./lib.mjs";
for (const [tag, a] of Object.entries(accounts)) {
  const t = (await post("/auth/login", { email: a.email, password: a.password })).json?.token;
  if (!t) { console.log(tag, "login failed"); continue; }
  const r = (await get("/lectures", { token: t })).json;
  const list = r?.data ?? r?.lectures ?? [];
  console.log(tag, list.map((l) => `${l.id}:${l.status}${l.can_retry ? "(retry)" : ""}:${l.failure_code ?? ""}`).join(" | "));
}

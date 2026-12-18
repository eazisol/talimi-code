import { accounts, post, get } from "../lib.mjs";
const a = accounts.s ?? Object.values(accounts)[0];
const k = Object.keys(a);
const l = await post("/auth/login", { email: a.email, password: a.password });
const t = l.json?.token ?? l.json?.data?.token;
for (const id of [14,15,16,17]) { const r = await get(`/lectures/${id}`, { token: t }); const d = r.json?.data ?? r.json; console.log(id, r.status, d?.status, d?.progress_stage, d?.error_code ?? d?.error ?? ""); }

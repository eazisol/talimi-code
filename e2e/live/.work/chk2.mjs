import { accounts, post, get } from "../lib.mjs";
const a = accounts.s;
const l = await post("/auth/login", { email: a.email, password: a.password });
const t = l.json?.token ?? l.json?.data?.token;
for (const id of [14,15,16]) { const r = await get(`/lectures/${id}`, { token: t }); const d = r.json?.data ?? r.json; console.log(id, d?.status, "dur", d?.duration_seconds, "created", d?.created_at, "upd", d?.updated_at, JSON.stringify(d?.progress ?? d?.processing ?? {}).slice(0,200)); }

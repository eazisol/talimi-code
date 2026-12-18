import { post, get } from "../lib.mjs";
const l = await post("/auth/login", { email: process.env.A_EMAIL, password: process.env.A_PASS });
const t = l.json?.token ?? l.json?.data?.token;
const g = await get("/admin/integrations", { token: t });
const s = (g.json?.data ?? g.json).find((i) => i.key === "smtp");
console.log(JSON.stringify(Object.fromEntries(Object.entries(s).filter(([k]) => ["values","fields","config","health","status_detail"].includes(k))).slice?.(0) ?? "").slice(0,10));
const f = s.fields ?? s.schema?.fields ?? [];
for (const x of f) if (!x.sensitive && !x.secret) console.log(x.key ?? x.name, "=", JSON.stringify(x.value ?? s.values?.[x.key ?? x.name]));
console.log(JSON.stringify(s.health).slice(0,700));

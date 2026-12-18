import { post, get, accounts } from "../lib.mjs";
for (const [k, a] of Object.entries(accounts)) {
  const r = await post("/auth/login", { email: a.email, password: a.password });
  const t = r.json?.token;
  let me = "";
  if (t) { const m = await get("/auth/me", { token: t }); me = `me=${m.status} role=${m.json?.data?.role ?? m.json?.role ?? "?"}`; }
  console.log(k, a.role, "login", r.status, me);
}

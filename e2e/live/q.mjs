import { accounts, get, post } from "./lib.mjs";
const t = (await post("/auth/login", { email: accounts.h.email, password: accounts.h.password })).json.token;
for (const q of ["QA", "Live", "mitochondria", "Mitochondria"]) { const r = await get(`/search?q=${encodeURIComponent(q)}`, { token: t }); console.log(q, r.status, r.text.slice(0, 300)); }

import { accounts, post } from "../lib.mjs";
const a = accounts.h; const r = await post("/auth/login", { email: a.email, password: a.password });
console.log("suspended login ->", r.status, (r.text||"").slice(0,200));

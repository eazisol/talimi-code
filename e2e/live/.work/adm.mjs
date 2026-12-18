import { post, get } from "../lib.mjs";
const l = await post("/auth/login", { email: process.env.A_EMAIL, password: process.env.A_PASS });
console.log("login", l.status);
const t = l.json?.token ?? l.json?.data?.token;
const show = async (p) => { const r = await get(p, { token: t }); console.log("\n##", p, r.status); console.log(JSON.stringify(r.json?.data ?? r.json).slice(0, 1800)); };
await show("/admin/lectures/unprocessed");
await show("/admin/stats");
await show("/admin/contact-messages");
await show("/admin/integrations");

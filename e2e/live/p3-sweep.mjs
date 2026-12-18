// Phase 3: read-only GET sweep of every parameter-less API route as student and provider on the deployed staging build.
import { readFileSync, writeFileSync } from "node:fs";
import { get, post, accounts } from "./lib.mjs";
const L = async (a) => (await post("/auth/login", { email: a.email, password: a.password })).json?.token;
const s = await L(accounts.s), m = await L(accounts.p);
const routes = readFileSync(".work/getroutes.txt", "utf8").split("\n").filter(Boolean);
const rows = [];
for (const line of routes) {
  const [p, tag] = line.split("|");
  for (const [who, t] of [["student", s], ["provider", m]]) {
    const r = await get(p, { token: t });
    rows.push({ route: p, who, status: r.status, ms: r.ms });
  }
}
const bad = rows.filter((r) => r.status >= 500);
const byStatus = {}; rows.forEach((r) => (byStatus[r.status] = (byStatus[r.status] || 0) + 1));
console.log(JSON.stringify(byStatus), "5xx:", JSON.stringify(bad));
const slow = rows.filter((r) => r.ms > 4000); console.log("slow>4s:", JSON.stringify(slow));
writeFileSync("../../audit/remediation/live-acceptance-2026-12-14/api-sweep.json", JSON.stringify({ at: new Date().toISOString(), rows }, null, 2));

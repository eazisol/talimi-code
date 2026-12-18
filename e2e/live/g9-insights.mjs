// ONE read of the assistant insights (workload / plan / recommendations) for a QA student with real lectures. No retries.
import { accounts, get, post } from "./lib.mjs";
const a = accounts[process.argv[2] ?? "g5"];
const token = (await post("/auth/login", { email: a.email, password: a.password })).json.token;
const t = Date.now();
const r = await get("/assistant/insights", { token, timeout: 120000 });
console.log("insights", r.status, Date.now() - t, "ms", r.text.replace(/\s+/g, " ").slice(0, 900));

// Creates one exam + two tasks for a QA student, then reads insights once (workload, plan, time management, recommendations). QA data only.
import { accounts, get, post } from "./lib.mjs";
const a = accounts.g5;
const token = (await post("/auth/login", { email: a.email, password: a.password })).json.token;
const day = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 19).replace("T", " ");
console.log("exam", (await post("/assistant/exams", { title: "QA Biology midterm", exam_at: day(4) }, { token })).status);
console.log("task1", (await post("/assistant/assignments", { title: "QA lab report", due_at: day(2) }, { token })).status);
console.log("task2", (await post("/assistant/assignments", { title: "QA reading", due_at: day(3) }, { token })).status);
const r = await get("/assistant/insights", { token, timeout: 120000 });
console.log("insights", r.status, r.text.replace(/\s+/g, " ").slice(0, 1400));

import { accounts, del, expect, get, post, put, rec, test } from "./lib.mjs";
const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const tokS = await login("s"), tokH = await login("h");
const inDays = (d) => new Date(Date.now() + d * 86400000).toISOString();
await test("L-PLAN-EXAM", "Planner", "Exam: create with date, list, update, delete", async () => {
  const c = await post("/assistant/exams", { title: "QA midterm", exam_at: inDays(10), subject: "Biology" }, { token: tokS });
  expect([200, 201].includes(c.status), `create ${c.status} ${c.text.slice(0, 220)}`);
  const e = c.json.exam ?? c.json.data ?? c.json;
  const l = await get("/assistant/exams", { token: tokS });
  expect(JSON.stringify(l.json).includes("QA midterm"), "exam not listed");
  const u = await put(`/assistant/exams/${e.id}`, { title: "QA midterm edited", exam_at: inDays(11), subject: "Biology" }, { token: tokS });
  expect(u.status === 200, `update ${u.status} ${u.text.slice(0, 200)}`);
  const d = await del(`/assistant/exams/${e.id}`, { token: tokS });
  expect([200, 204].includes(d.status), `delete ${d.status}`);
  return `exam ${e.id} created, listed, updated, deleted`;
});
await test("L-PAY-1", "Payments", "Real payments are disabled: checkout cannot take a payment; unsigned webhook is refused", async () => {
  const plans = (await get("/plans")).json.data;
  const student = plans.find((p) => p.code === "student");
  const c = await post("/checkout", { plan_id: student.id, interval: "monthly" }, { token: tokH });
  const w = await post("/public/webhooks/payments", { type: "payment.succeeded", id: "evt_qa" });
  const me = (await get("/auth/me", { token: tokH })).json;
  const order = c.json?.order;
  const evidence = `POST /checkout -> ${c.status} ${c.json?.code ?? ""} ${String(c.json?.message ?? "").slice(0, 100)}${order ? ` order status=${order.status} provider=${order.provider}` : ""}; unsigned webhook ${w.status}; account plan afterwards: ${me.plan?.name ?? "?"}`;
  expect(!(order && order.provider === "fake"), `FAKE payments appear enabled on staging: ${evidence}`);
  expect(!me.plan || /free/i.test(me.plan.name), `plan changed to ${me.plan?.name}`);
  return evidence;
});
rec("L-DRIVE-1", "Drive", "Drive import (client-approved, ON by default)", "FAIL",
  "POST /api/v1/drive/import on staging answers 503 DRIVE_IMPORT_DISABLED ('Google Drive import is not enabled yet'). The release default is ON (DRIVE_IMPORT_ENABLED unset = true), so the staging server .env must contain DRIVE_IMPORT_ENABLED=false (copied from the old .env.example). Fix = server env (administrator): set DRIVE_IMPORT_ENABLED=true or delete the line, then php artisan config:cache. Verified refusal path when connected state is false: files 409/401, consent URL to accounts.google.com is generated. Real consent + import: BLOCKED (account holder). Bug LB-03.");

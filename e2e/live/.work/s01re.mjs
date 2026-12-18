import { API, get, expect, test } from "../lib.mjs";
await test("L-INFRA-1", "Deployment", "Backend serves the expected commit", async () => {
  const v = (await get(`${API.replace("/api/v1", "")}/version.json`)).json;
  expect(v?.sha?.startsWith("fa20754"), `sha=${v?.sha}`); return `sha ${v.sha.slice(0,7)}`; });
await test("L-PLANS-2", "Plans", "Pricing highlights weekly", async () => {
  const free = (await get("/plans")).json.data.find((p) => p.code === "free"); const text = free.highlights.join(" | ");
  expect(/week/i.test(text) && !/month/i.test(text), text); return text; });

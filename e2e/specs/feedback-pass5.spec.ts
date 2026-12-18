import type { APIRequestContext } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, registerUser, shot, signInWithToken, test } from "../support/fixtures";
import { LANGS } from "../support/lang";

const SIZES = [
  { name: "390", width: 390, height: 844 },
  { name: "768", width: 768, height: 1024 },
  { name: "1440", width: 1440, height: 900 },
] as const;

async function setup(request: APIRequestContext, label: string, locale: string, username: string) {
  const u = await registerUser(request, label);
  const h = authHeaders(u.token);
  await request.put(`${API_URL}/profile`, { headers: h, data: { locale } });
  expect((await request.put(`${API_URL}/username`, { headers: h, data: { username } })).status()).toBe(200);
  return u;
}

test("M-3/M-4 full request flow in the browser (EN, 1440)", async ({ browser, request }) => {
  const stamp = Date.now() % 1000000;
  const a = await setup(request, "PeerA", "en", `peer_a_${stamp}`);
  const b = await setup(request, "PeerB", "en", `peer_b_${stamp}`);

  const pa = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  pa.on("response", async (r) => { if (r.url().includes("/peer/conversations")) console.log("RESP", r.request().method(), r.url().split("/v1")[1], r.status(), (await r.text().catch(() => "")).slice(0, 160)); });
  pa.on("pageerror", (e) => console.log("PAGEERROR", e.message.slice(0, 300)));
  pa.on("console", (m) => m.type() === "error" && console.log("CONSOLE", m.text().slice(0, 300)));
  await signInWithToken(pa, a.token);
  await gotoApp(pa, "/messages");
  await pa.getByRole("tab", { name: "Students" }).click();
  await pa.getByPlaceholder("Exact @username").fill(`PEER_B_${stamp}`);
  await pa.getByRole("button", { name: "Find" }).click();
  await expect(pa.getByTestId("peer-found")).toBeVisible();
  await pa.getByPlaceholder(/first message/i).fill("Hello B, can we study together?");
  await pa.getByRole("button", { name: "Send request" }).click();
  await pa.getByRole("tab", { name: "Sent" }).click();
  await expect(pa.getByText("Pending").first()).toBeVisible();

  const pb = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  await signInWithToken(pb, b.token);
  await gotoApp(pb, "/messages");
  await pb.getByRole("tab", { name: "Students" }).click();
  await pb.getByRole("tab", { name: "Inbox" }).click();
  await expect(pb.getByText("Hello B")).toHaveCount(0); // not in the inbox before accepting
  await pb.getByRole("tab", { name: "Requests" }).click();
  await pb.getByTestId("peer-messages").getByRole("button", { name: "Open", exact: true }).first().click();
  await expect(pb.getByTestId("peer-thread").getByText("Hello B, can we study together?")).toBeVisible();
  await shot(pb, "p5-peer-request-en");
  await pb.getByRole("button", { name: "Accept" }).click();
  await pb.getByPlaceholder("Write a message…").fill("Sure!");
  await pb.getByRole("button", { name: "Send", exact: true }).click();
  await expect(pb.getByText("Sure!")).toBeVisible();

  await pa.getByRole("tab", { name: "Inbox" }).click();
  await pa.getByTestId("peer-messages").getByRole("button", { name: "Open", exact: true }).first().click();
  await expect(pa.getByTestId("peer-thread").getByText("Sure!")).toBeVisible();
  await pa.close();
  await pb.close();
});

for (const size of SIZES) {
  for (const lang of LANGS) {
    test(`peer messages + shared page layout @${size.name} ${lang.code}`, async ({ page, request }) => {
      const stamp = Date.now() % 1000000;
      const a = await setup(request, `LA${size.name}${lang.code}`, lang.code, `la_${size.name}_${lang.code}_${stamp}`);
      const b = await setup(request, `LB${size.name}${lang.code}`, lang.code, `lb_${size.name}_${lang.code}_${stamp}`);
      const r = await request.post(`${API_URL}/peer/conversations`, { headers: authHeaders(a.token), data: { username: `lb_${size.name}_${lang.code}_${stamp}`, body: "hi" } });
      expect(r.status()).toBe(201);
      await page.setViewportSize({ width: size.width, height: size.height });
      await signInWithToken(page, b.token);
      await gotoApp(page, "/messages");
      await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
      await page.getByTestId("messages-tabs").getByRole("tab").nth(1).click();
      await expect(page.getByTestId("peer-messages")).toBeVisible();
      await page.getByTestId("peer-messages").getByRole("tab").nth(1).click(); // Requests
      await expect(page.getByTestId("peer-messages").getByText("hi", { exact: true })).toBeVisible(); // the request preview is listed
      const over = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(over, "overflow on messages").toBeLessThanOrEqual(0);
      await shot(page, `p5-peer-${size.name}-${lang.code}`);
      await gotoApp(page, "/shared");
      await expect(page.getByTestId("shared-list")).toBeVisible();
      const over2 = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(over2, "overflow on shared").toBeLessThanOrEqual(0);
    });
  }
}

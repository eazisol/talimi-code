// e2e-phase: base
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  signInWithToken,
  test,
} from "../support/fixtures";
import { createEligibleMentor } from "../support/sessions-b4-helpers";
import { LANGS, VIEWPORTS, horizontalOverflow, setAccountLocale } from "../support/lang";
import { phpEval } from "../support/roles";

/**
 * Client decision 2026-11-27 (#5): "delete account" only DEACTIVATES. No data is erased, sessions end,
 * protected routes stop answering, a deactivated provider disappears from the marketplace.
 */

test.describe("account deactivation (API)", () => {
  test("needs the right password and the confirmation; nothing happens otherwise", async ({
    request,
  }) => {
    const user = await registerUser(request, "DeactNeg");
    const h = authHeaders(user.token);

    const noConfirm = await request.post(`${API_URL}/profile/deactivate`, {
      headers: h,
      data: { password: user.password },
    });
    expect(noConfirm.status()).toBe(422);

    const wrong = await request.post(`${API_URL}/profile/deactivate`, {
      headers: h,
      data: { confirm: true, password: "definitely-wrong-1" },
    });
    expect([401, 403, 422]).toContain(wrong.status());
    expect((await wrong.json()).code).toBe("INVALID_PASSWORD");

    // still fully usable
    expect((await request.get(`${API_URL}/auth/me`, { headers: h })).status()).toBe(200);
  });

  test("deactivating revokes every token, blocks login, keeps the data and hides a provider", async ({
    request,
  }) => {
    const mentor = await createEligibleMentor(request, "DeactProv");
    const h = authHeaders(mentor.token);

    // a second device/token for the same account
    const second = await request.post(`${API_URL}/auth/login`, {
      data: { email: mentor.email, password: mentor.password },
      headers: { Accept: "application/json" },
    });
    expect(second.status()).toBe(200);
    const secondToken = (await second.json()).token as string;

    const listed = await request.get(`${API_URL}/mentors/${mentor.slug}`);
    expect(listed.status()).toBe(200);

    const res = await request.post(`${API_URL}/profile/deactivate`, {
      headers: h,
      data: { confirm: true, password: mentor.password },
    });
    expect(res.status(), await res.text()).toBe(200);

    for (const token of [mentor.token, secondToken]) {
      const me = await request.get(`${API_URL}/auth/me`, { headers: authHeaders(token) });
      expect([401, 403], "old token must stop working").toContain(me.status());
    }

    const login = await request.post(`${API_URL}/auth/login`, {
      data: { email: mentor.email, password: mentor.password },
      headers: { Accept: "application/json" },
    });
    expect(login.status()).toBeGreaterThanOrEqual(401);
    expect(login.status()).toBeLessThan(500);

    // hidden from the public marketplace (profile + list)
    expect((await request.get(`${API_URL}/mentors/${mentor.slug}`)).status()).toBe(404);
    const list = await request.get(`${API_URL}/mentors?per_page=100`);
    expect(JSON.stringify(await list.json())).not.toContain(mentor.slug);

    // deactivation is not deletion: the row and its status are kept
    const row = phpEval<{ status: string; email: string } | null>(
      `$u = App\\Models\\User::where('email', $args['email'])->first(); echo json_encode($u ? ['status' => (string) ($u->status->value ?? $u->status), 'email' => $u->email] : null);`,
      { email: mentor.email },
    );
    expect(row, "account row is kept").not.toBeNull();
    expect(row?.status).toBe("deactivated");
  });
});

for (const lang of LANGS) {
  test(`${lang.code}: deactivate dialog uses deactivation wording and works (desktop + phone)`, async ({
    page,
    request,
  }) => {
    test.setTimeout(120_000);
    const user = await registerUser(request, `DeactUi${lang.code}`);
    await setAccountLocale(request, user.token, lang.code);
    await signInWithToken(page, user.token);

    for (const vp of [VIEWPORTS.desktop, VIEWPORTS.mobile]) {
      await page.setViewportSize(vp);
      await gotoApp(page, "/profile/settings");
      await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
      expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
    }

    await page.locator("button.bg-destructive, button:has(svg.lucide-trash-2)").first().click();
    const submit = page.getByTestId("deactivate-submit");
    await expect(submit).toBeDisabled(); // needs the confirmation checkbox first
    // wording: never promises permanent deletion/anonymisation
    const dialog = page.getByRole("dialog");
    await expect(dialog).toBeVisible();
    const text = (await dialog.innerText()).toLowerCase();
    expect(text).not.toMatch(/permanently delete|anonymi[sz]e|erase/);

    await page.getByTestId("deactivate-password").fill("not-the-password");
    await page.getByTestId("deactivate-confirm").check();
    await submit.click();
    await expect(page.getByRole("dialog")).toBeVisible(); // wrong password: still here, still signed in

    await page.getByTestId("deactivate-password").fill(user.password);
    await submit.click();
    await expect.poll(() => new URL(page.url()).pathname, { timeout: 20_000 }).not.toContain("/profile");
    const me = await request.get(`${API_URL}/auth/me`, { headers: authHeaders(user.token) });
    expect([401, 403]).toContain(me.status());
  });
}

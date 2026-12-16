import { type Browser, expect, type Page, test } from "@playwright/test";
import * as OTPAuth from "otpauth";
import { demoStaff, totpAccounts } from "../support/accounts";
import { loginStaff, waitForBearerToken } from "../support/staff-login";
import { urls } from "../support/urls";

// The TOTP of one staff account managed from the panel (docs/features/admin-totp/spec.md, „Panel” and „Testy mechanizmu
// TOTP i zarządzania”): admin grants and revokes the exemption of totp-target and resets its TOTP, which totp-target set
// up in its own browser at the start. Revoking and resetting end the sessions of totp-target. The end state is the start
// state (no TOTP, no exemption); the start is also forced through the API, so a run that failed halfway does not break
// the next one. The global switch logs everyone out, so it is checked by the smoke on k3d, not here.

const account = totpAccounts.target;

/** Logs totp-target in with its password in a browser of its own and sets up the authenticator Keycloak asks for. */
async function setUpTotp(browser: Browser): Promise<Page> {
  const page = await (await browser.newContext()).newPage();
  await page.goto(urls.admin);
  await page.locator("#username").fill(account.username);
  await page.locator("#password").fill(account.password);
  await page.locator("#kc-login").click();
  await page.locator("#mode-manual").click();
  const key = (await page.locator("#kc-totp-secret-key").innerText()).replace(/\s+/g, "");
  const code = new OTPAuth.TOTP({ secret: OTPAuth.Secret.fromBase32(key), algorithm: "SHA1", digits: 6, period: 30 }).generate();
  await page.locator("#totp").fill(code);
  await page.locator("#saveTOTPBtn").click();
  await expect(page.getByRole("heading", { name: "Pulpit" }), "the panel opens after the setup").toBeVisible();
  return page;
}

/** Opens the card of totp-target from the list of the staff, found by its login. */
async function openCard(page: Page): Promise<void> {
  await page.goto(`${urls.admin}/staff?q=${account.username}`);
  // The row links the card by the name of the account; the login stands under it.
  await page.getByTestId("staff-row").filter({ has: page.getByTestId("username").getByText(account.username, { exact: true }) }).getByTestId("full-name").click();
  await expect(page.getByRole("heading", { level: 1, name: account.username })).toBeVisible();
}

async function confirm(page: Page, action: string): Promise<void> {
  await page.getByRole("button", { name: action, exact: true }).click();
  const dialog = page.getByRole("alertdialog");
  await dialog.getByRole("button", { name: action, exact: true }).click();
  await expect(dialog).toBeHidden();
}

test("admin exempts totp-target from TOTP, ends the exemption and resets its TOTP; its sessions end", async ({ page, browser, request }) => {
  const token = waitForBearerToken(page);
  await loginStaff(page, demoStaff.admin);
  const headers = { Authorization: `Bearer ${await token}` };
  // The start state: find the account, then drop a TOTP and an exemption left by an earlier run (both are idempotent).
  const found = await request.get(`${urls.api}/api/v1/admin/staff`, { headers, params: { q: account.username } });
  expect(found.status()).toBe(200);
  const target = ((await found.json()) as { items: { id: string; username: string }[] }).items.find((item) => item.username === account.username);
  expect(target, "totp-target is in the realm backoffice").toBeDefined();
  expect((await request.delete(`${urls.api}/api/v1/admin/staff/${target!.id}/totp-exemption`, { headers })).status()).toBe(200);
  expect((await request.post(`${urls.api}/api/v1/admin/staff/${target!.id}/totp-reset`, { headers })).status()).toBe(200);

  const targetPage = await setUpTotp(browser);

  await openCard(page);
  const totp = page.getByRole("region", { name: "Logowanie dwuetapowe" });
  await expect(totp.getByText("TOTP skonfigurowane")).toBeVisible();

  await confirm(page, "Zwolnij z TOTP");
  await expect(totp.getByText("Zwolniony z TOTP")).toBeVisible();

  await confirm(page, "Przywróć obowiązek TOTP");
  await expect(totp.getByText("Zwolniony z TOTP")).toHaveCount(0);
  // Its session has ended: a reload of the panel (the tokens are in memory only) goes to the login form.
  await targetPage.reload();
  await expect(targetPage.locator("#username")).toBeVisible();

  await confirm(page, "Resetuj TOTP");
  await expect(totp.getByText("TOTP nieskonfigurowane")).toBeVisible();
  await expect(totp.getByRole("button", { name: "Resetuj TOTP" })).toHaveCount(0);

  // Without the credential the next login asks for the setup again.
  await targetPage.locator("#username").fill(account.username);
  await targetPage.locator("#password").fill(account.password);
  await targetPage.locator("#kc-login").click();
  await expect(targetPage.locator("#totp")).toBeVisible();
  await targetPage.context().close();
});

import { expect, type Page, test } from "@playwright/test";
import { demoStaff, staff, totpAccounts } from "../support/accounts";
import { submitTotp, waitForBearerToken } from "../support/staff-login";
import { urls } from "../support/urls";

// The login flow browser-totp of the realm backoffice (docs/features/admin-totp/spec.md): the OTP step for every account
// without the role totp-exempt, none for the test accounts that have it, the setup of the authenticator for an account
// without an OTP credential. Every test logs in with a fresh browser context, without the sessions loginStaff keeps.

async function submitPassword(page: Page, account: { username: string; password: string }) {
  await page.goto(urls.admin);
  await page.locator("#username").fill(account.username);
  await page.locator("#password").fill(account.password);
  await page.locator("#kc-login").click();
}

/** The `preferred_username` claim of an access token (not verified: the test only needs to know whose session it got). */
function tokenUser(token: string): string {
  return JSON.parse(atob((token.split(".")[1] ?? "").replace(/-/g, "+").replace(/_/g, "/"))).preferred_username;
}

test("an account with TOTP gets the OTP step, a wrong code is rejected and the right one opens the panel", async ({ page }) => {
  const account = demoStaff.marketing;
  const token = waitForBearerToken(page);
  await submitPassword(page, account);

  await expect(page.locator("#otp")).toBeVisible();
  await page.locator("#otp").fill("000000");
  await page.locator("#kc-login").click();
  await expect(page.locator("#input-error-otp")).toBeVisible();
  await expect(page).toHaveURL(/\/realms\/backoffice\//);

  expect(await submitTotp(page, account.totpSecret), "the current code opens the panel").toBe(true);
  expect(tokenUser(await token)).toBe(account.username);
});

test("a test account with the role totp-exempt opens the panel with the password only", async ({ page }) => {
  const token = waitForBearerToken(page);
  await submitPassword(page, staff.support);

  expect(tokenUser(await token)).toBe(staff.support.username);
  await expect(page.locator("#otp")).toHaveCount(0);
});

test("an account without an OTP credential must set up the authenticator before the panel opens", async ({ page }) => {
  await submitPassword(page, totpAccounts.setup);

  // The required action CONFIGURE_TOTP: the QR code and the field for the first code; the panel is not reached.
  await expect(page.locator("#totp")).toBeVisible();
  await expect(page).toHaveURL(/\/realms\/backoffice\//);
});

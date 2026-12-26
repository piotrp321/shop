import { type Browser, expect, type Page, test } from "@playwright/test";
import * as OTPAuth from "otpauth";
import { demoStaff, resetAccount } from "../support/accounts";
import { latestEmailId, newEmail } from "../support/mailpit";
import { loginStaff, waitForBearerToken } from "../support/staff-login";
import { urls } from "../support/urls";

// T16 (docs/features/admin-totp/spec.md): the reminder of the password sets a new password but does not log the user in, so the
// next login goes through the TOTP step, and a TOTP set up before the reset still works after it. The reset needs no current
// password, so the test is repeatable: every run sets new ones. The account's TOTP is dropped through the panel API before the
// test and after it.
//
// Keycloak sends one reminder e-mail per account per cooldown (`emailResendCooldownSeconds` of the step "Send Reset Email",
// 30 s by default) and answers a request inside the cooldown with the same page and no e-mail. The test asks twice, and a run
// may follow another one, so a request that brings no new e-mail is repeated once, after the cooldown.

const RESET_EMAIL_COOLDOWN_MS = 30_000;
// Keycloak sends the e-mail before it answers the form, so a new message is in Mailpit at once or not at all.
const NEW_EMAIL_TIMEOUT_MS = 3_000;
test.setTimeout(150_000);

const OUT_OF_KEYCLOAK = /^http:\/\/localhost:\d+\/(?!realms\/)/;

/** Asks for the reminder on the login page; ends on the page Keycloak answers with (the same with and without an e-mail). */
async function askForReminder(page: Page): Promise<void> {
  await page.goto(urls.admin);
  await page.getByRole("link", { name: /zapomnia|nie pamiętasz/i }).click();
  await page.locator("#username").fill(resetAccount.username);
  await page.getByRole("button", { name: "Zatwierdź" }).click();
}

/** Asks for the reminder, follows the link of its e-mail (never of an earlier one) and sets `password`; ends on the page of the info. */
async function resetPassword(page: Page, password: string): Promise<void> {
  const earlier = await latestEmailId(resetAccount.email);
  await askForReminder(page);
  let email = await newEmail(resetAccount.email, earlier, NEW_EMAIL_TIMEOUT_MS);
  if (email === null) {
    await page.waitForTimeout(RESET_EMAIL_COOLDOWN_MS);
    await askForReminder(page);
    email = await newEmail(resetAccount.email, earlier, NEW_EMAIL_TIMEOUT_MS);
  }
  expect(email, "the reminder sends an e-mail, at the latest after the cooldown of the previous one").not.toBeNull();
  const link = /href="([^"]*action-token[^"]*)"/.exec(email!.html)?.[1]?.replace(/&amp;/g, "&");
  expect(link, "the e-mail has the link of the reset").toBeDefined();
  // The link is built for the public address of Keycloak, the same one the browser uses.
  await page.goto(link!);

  await page.locator("#password-new").fill(password);
  await page.locator("#password-confirm").fill(password);
  await page.getByRole("button", { name: "Zatwierdź" }).click();
  await expect(page.getByRole("heading", { name: "Pulpit" }), "the reset does not open the panel").toHaveCount(0);
  await expect(page.getByText("Twoje konto zostało zaktualizowane."), "the page of the info, not a session").toBeVisible();
}

async function logIn(page: Page, password: string): Promise<void> {
  await page.goto(urls.admin);
  await page.locator("#username").fill(resetAccount.username);
  await page.locator("#password").fill(password);
  await page.locator("#kc-login").click();
}

async function inFreshPage(browser: Browser, body: (page: Page) => Promise<void>): Promise<void> {
  const context = await browser.newContext();
  try {
    await body(await context.newPage());
  } finally {
    await context.close();
  }
}

test("the reminder of the password does not log in and keeps the TOTP set up before it", async ({ page, browser, request }) => {
  const token = waitForBearerToken(page);
  await loginStaff(page, demoStaff.admin);
  const headers = { Authorization: `Bearer ${await token}` };
  const found = await request.get(`${urls.api}/api/v1/admin/staff`, { headers, params: { q: resetAccount.username } });
  expect(found.status()).toBe(200);
  const target = ((await found.json()) as { items: { id: string; username: string }[] }).items.find((item) => item.username === resetAccount.username);
  expect(target, `${resetAccount.username} is in the realm backoffice`).toBeDefined();
  const dropTotp = async () => expect((await request.post(`${urls.api}/api/v1/admin/staff/${target!.id}/totp-reset`, { headers })).status()).toBe(200);
  await dropTotp();

  try {
    // No TOTP yet: after the reset the login asks to set it up, not to open the panel.
    let secret = "";
    await inFreshPage(browser, async (fresh) => {
      const password = `Nowe-Haslo-${Date.now()}-Aa`;
      await resetPassword(fresh, password);
      await logIn(fresh, password);
      await fresh.locator("#mode-manual").click();
      secret = (await fresh.locator("#kc-totp-secret-key").innerText()).replace(/\s+/g, "");
      await fresh.locator("#totp").fill(new OTPAuth.TOTP({ secret: OTPAuth.Secret.fromBase32(secret), digits: 6, period: 30 }).generate());
      await fresh.locator("#saveTOTPBtn").click();
      await fresh.waitForURL(OUT_OF_KEYCLOAK, { timeout: 15_000 });
    });

    // With the TOTP set up, a second reset keeps it: the next login asks for the code, and the same authenticator opens the panel.
    await inFreshPage(browser, async (fresh) => {
      const password = `Nowe-Haslo-${Date.now()}-Bb`;
      await resetPassword(fresh, password);
      await logIn(fresh, password);
      await expect(fresh.locator("#otp"), "the code of the authenticator set up earlier is asked for").toBeVisible();
      await expect(fresh.locator("#totp"), "the TOTP is not set up again").toHaveCount(0);
      // The code of the next window (look-ahead 1) is not the one used by the setup a moment ago, which Keycloak would reject.
      const generator = new OTPAuth.TOTP({ secret: OTPAuth.Secret.fromBase32(secret), digits: 6, period: 30 });
      await fresh.locator("#otp").fill(generator.generate({ timestamp: Date.now() + 30_000 }));
      await fresh.locator("#kc-login").click();
      await fresh.waitForURL(OUT_OF_KEYCLOAK, { timeout: 15_000 });
    });
  } finally {
    await dropTotp();
  }
});

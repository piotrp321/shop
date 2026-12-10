import { expect, test } from "@playwright/test";
import { resetAccount } from "../support/accounts";
import { waitForEmail } from "../support/mailpit";
import { urls } from "../support/urls";

// T16 (docs/features/admin-totp/spec.md): the reminder of the password sets a new password but does not log the user in, so the
// next login goes through the TOTP step. The account has no OTP credential, so that step is the setup of the authenticator. The
// reset needs no current password, so the test is repeatable: every run sets a new one.

test("the reminder of the password does not log in: after the new password Keycloak still asks for TOTP", async ({ page }) => {
  const password = `Nowe-Haslo-${Date.now()}-Zz`;
  await page.goto(urls.admin);
  await page.getByRole("link", { name: /zapomnia|nie pamiętasz/i }).click();
  await page.locator("#username").fill(resetAccount.username);
  await page.getByRole("button", { name: "Zatwierdź" }).click();

  const { html } = await waitForEmail(resetAccount.email);
  const link = /href="([^"]*action-token[^"]*)"/.exec(html)?.[1]?.replace(/&amp;/g, "&");
  expect(link, "the e-mail has the link of the reset").toBeDefined();
  // The link is built for the public address of Keycloak, the same one the browser uses.
  await page.goto(link!);

  await page.locator("#password-new").fill(password);
  await page.locator("#password-confirm").fill(password);
  await page.getByRole("button", { name: "Zatwierdź" }).click();
  await expect(page.getByRole("heading", { name: "Pulpit" }), "the reset does not open the panel").toHaveCount(0);
  await expect(page.getByText("Twoje konto zostało zaktualizowane."), "the page of the info, not a session").toBeVisible();

  await page.goto(urls.admin);
  await page.locator("#username").fill(resetAccount.username);
  await page.locator("#password").fill(password);
  await page.locator("#kc-login").click();
  await expect(page.locator("#totp"), "the next login asks for the authenticator").toBeVisible();
});

import { expect, type Page } from "@playwright/test";
import { waitForEmail } from "./mailpit";

/** A customer account of the realm `shop`: a demo account (accounts.ts) or a new one of a test (registerCustomer). */
export interface CustomerAccount {
  readonly email: string;
  readonly password: string;
}

/** A new account of a test, with the name the store shows in its header („Zalogowany jako …”). */
export interface NewCustomer extends CustomerAccount {
  readonly name: string;
}

/** The password of the accounts the tests register: it meets the policy of the realm (12+ characters, not the e-mail). */
export const newCustomerPassword = "E2e-Haslo-123";

let registered = 0;

/**
 * A unique address for a new account: the time of the run and a counter, so no two accounts of one run or of two runs on
 * the same stack meet (the address is the username of the realm, and Mailpit is searched by it).
 */
export function newCustomerEmail(label: string): string {
  registered += 1;
  return `e2e-${label}+${Date.now().toString(36)}-${registered}@example.com`;
}

/** Opens the registration form of Keycloak from the login link of the store. */
export async function openRegistration(page: Page): Promise<void> {
  await page.goto("/");
  await page.getByRole("link", { name: "Zaloguj się" }).click();
  await page.getByRole("link", { name: "Rejestracja" }).click();
}

/**
 * Registers `email` and opens the link of the verification e-mail. With registration and "Verify Email" in the realm,
 * Keycloak's form has no password: the account is created without one, and the link verifies the address and asks for
 * the password on the page "Update password".
 */
export async function registerAndOpenTheLink(page: Page, email: string, firstName = "Ewa", lastName = "Testowa"): Promise<void> {
  await openRegistration(page);
  await expect(page.locator("#email")).toBeVisible();
  await expect(page.locator("#password")).toHaveCount(0);
  await page.locator("#email").fill(email);
  await page.locator("#firstName").fill(firstName);
  await page.locator("#lastName").fill(lastName);
  await page.locator("input[type=submit]").click();

  // The realm requires a verified e-mail address: the account waits for the link from the message.
  await expect(page).toHaveURL(/execution=VERIFY_EMAIL/);

  const { html } = await waitForEmail(email);
  const link = /href="([^"]*login-actions\/action-token[^"]*)"/.exec(html)?.[1];
  expect(link, "the e-mail has a login-actions/action-token link").toBeTruthy();
  await page.goto(link!.replaceAll("&amp;", "&"));
  await expect(page.locator("#password-new")).toBeVisible();
}

/** Sets the password on Keycloak's page "Update password". */
export async function setPassword(page: Page, chosenPassword: string): Promise<void> {
  await page.locator("#password-new").fill(chosenPassword);
  await page.locator("#password-confirm").fill(chosenPassword);
  await page.locator("#kc-submit").click();
}

/**
 * Registers a new customer through the store and leaves `page` on the store, logged in as it. A test that changes the
 * state of a customer account (cart, favourites, billing details, orders, returns) uses its own new account: the state
 * of the demo accounts is shared by every test of the suite and by every earlier run, and what one test leaves there
 * (also late, from a worker, after the test ended) changes what the next one sees (#1430). `label` names the test in the
 * address, for Mailpit and the panel.
 */
export async function registerCustomer(page: Page, label: string, firstName = "Klient", lastName = "Testowy"): Promise<NewCustomer> {
  const email = newCustomerEmail(label);
  await registerAndOpenTheLink(page, email, firstName, lastName);
  await setPassword(page, newCustomerPassword);
  const name = `${firstName} ${lastName}`;
  await expect(page.getByText(`Zalogowany jako ${name}`)).toBeVisible();
  return { email, password: newCustomerPassword, name };
}

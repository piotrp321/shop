import { expect, test } from "@playwright/test";
import { customers } from "../support/accounts";

test("a demo customer logs in and out of the store", async ({ page }) => {
  await page.goto("/");
  // The account menu renders the link only after hydration and the session check. Waiting for it separately
  // leaves the whole click timeout to the navigation through the store to Keycloak's login page.
  const loginLink = page.getByRole("link", { name: "Zaloguj się" });
  await expect(loginLink).toBeVisible();
  await loginLink.click();

  // Keycloak login page of the `shop` realm (field ids are stable across its languages).
  await page.locator("#username").fill(customers.jan.email);
  await page.locator("#password").fill(customers.jan.password);
  await page.locator("#kc-login").click();

  await expect(page).toHaveURL(/^http:\/\/localhost:\d+\/(\?.*)?$/);
  await expect(page.getByText(/^Zalogowany jako .+/)).toBeVisible();

  await page.getByRole("button", { name: "Wyloguj się" }).click();
  await expect(page.getByRole("link", { name: "Zaloguj się" })).toBeVisible();
  await expect(page.getByText(/^Zalogowany jako/)).toHaveCount(0);

  // Logout ended the Keycloak session too: logging in again asks for the credentials.
  await page.getByRole("link", { name: "Zaloguj się" }).click();
  await expect(page.locator("#username")).toBeVisible();
});

test("a demo customer opens the account console, where the account can be deleted", async ({ page }) => {
  await page.goto(`/auth/login?returnTo=${encodeURIComponent("/konto/zamowienia")}`);
  await page.locator("#username").fill(customers.jan.email);
  await page.locator("#password").fill(customers.jan.password);
  await page.locator("#kc-login").click();

  // The link of the store account leads, through /auth/account, to the account console of the realm shop. It is not
  // clicked further: the demo account stays.
  await page.getByRole("link", { name: "Dane konta i usunięcie konta" }).click();
  await expect(page).toHaveURL(/\/realms\/shop\/account/);
  await expect(page.getByRole("button", { name: /Delete account|Usuń konto/i })).toBeVisible();
});

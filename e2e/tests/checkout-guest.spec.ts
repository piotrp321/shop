import { expect, test } from "@playwright/test";
import { apiAmount } from "../support/discount-codes";
import { waitForOrderEmail } from "../support/mailpit";
import { decideAtSimulator, expectSimulatorPage, WEBHOOK_TIMEOUT_MS } from "../support/payment";
import { addVariantOf, chooseDelivery, chooseProvider, fillAddress, STANDARD_DELIVERY, tileNamed } from "../support/shop";
import { cartLineOf } from "../support/variants";

// Every variant of it has 50 units (fixtures/stock.yaml): each run reserves 2, and the reservation of a paid order stays
// until it is shipped (ORDER-MANAGEMENT), so the demo data last many runs before `make seed`.
const PRODUCT = "Buty trailowe Norvane Hala 500";

test("a guest orders two units of a variant chosen on the tile, pays with the fast transfer, sees the payment accepted, both e-mails arrive, and their link opens the status page", async ({
  page,
  browser,
}) => {
  const email = `e2e-zamowienie+${Date.now()}@example.com`;
  await page.goto("/");
  const tile = tileNamed(page, PRODUCT);
  await expect(tile).toBeVisible();
  const label = await addVariantOf(page, tile, 2);

  await page.getByRole("link", { name: /^Koszyk/ }).click();
  await expect(page).toHaveURL(/\/cart$/);
  await expect(cartLineOf(page, PRODUCT, label).getByRole("spinbutton")).toHaveValue("2");

  await page.getByRole("link", { name: "Przejdź do kasy" }).click();
  await expect(page).toHaveURL(/\/checkout$/);
  await expect(page.getByRole("heading", { level: 1, name: "Kasa" })).toBeVisible();
  // The total to pay comes with the delivery method: until one is chosen, the summary asks for it.
  await expect(page.getByTestId("checkout-total")).toHaveText("Wybierz sposób dostawy");
  await expect(page.getByRole("main").getByRole("link", { name: "Zaloguj się" })).toHaveAttribute("href", "/auth/login?returnTo=%2Fcheckout");

  await page.getByLabel("E-mail").fill(email);
  await page.getByLabel("Imię i nazwisko").fill("Anna Testowa");
  await fillAddress(page);
  await chooseDelivery(page);
  // The total of the option of the API: the goods with the delivery.
  const checkoutTotal = (await page.getByTestId("checkout-total").innerText()).trim();
  expect(checkoutTotal).toMatch(/zł$/);
  // No provider is chosen for the customer: without a choice nothing is ordered.
  await expect(page.getByRole("radio", { name: "Szybki przelew (demo)" })).not.toBeChecked();
  await expect(page.getByRole("radio", { name: "Karta płatnicza (demo)" })).not.toBeChecked();
  await chooseProvider(page, "Szybki przelew (demo)");
  await page.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" }).click();

  // The order is placed and the browser goes straight to the page of the provider, which pays nothing for real.
  await expectSimulatorPage(page, "demo-transfer");
  await decideAtSimulator(page, "Zapłać");

  await expect(page.getByRole("heading", { level: 1, name: "Dziękujemy za zamówienie" })).toBeVisible();
  const number = (await page.getByTestId("order-number").innerText()).trim();
  expect(number).toMatch(/^R-\d{6,}$/);
  await expect(page.getByText(`Płatność przyjęta. Potwierdzenie wysłaliśmy na adres ${email}.`)).toBeVisible({ timeout: WEBHOOK_TIMEOUT_MS });
  await expect(page.getByTestId("order-total")).toHaveText(checkoutTotal);
  await expect(page.getByTestId("cart-count")).toHaveText("0");

  const confirmation = await waitForOrderEmail(email, number);
  expect(confirmation.subject).toBe(`Potwierdzenie zamówienia ${number}`);
  expect(confirmation.text).toContain(PRODUCT);
  expect(confirmation.text).toContain(`Dostawa (${STANDARD_DELIVERY}): `);
  expect(confirmation.text).toContain(`Suma brutto: ${apiAmount(Number(checkoutTotal.replace(/\D/g, "")))}`);
  const payment = await waitForOrderEmail(email, number, "payment");
  expect(payment.subject).toBe(`Płatność przyjęta – zamówienie ${number}`);

  // The status page: the link of the confirmation page and of every e-mail, the access token in the fragment.
  const statusLink = /Status zamówienia, numer przesyłki i historia: \S+(\/zamowienie\/[0-9a-f-]{36}#[A-Za-z0-9_-]{43})\r?\n/;
  const fromEmail = statusLink.exec(confirmation.text)?.[1];
  expect(fromEmail).toBeDefined();
  expect(statusLink.exec(payment.text)?.[1]).toBe(fromEmail);
  await expect(page.getByRole("link", { name: "Status zamówienia" })).toHaveAttribute("href", fromEmail!);
  // Without the cookies of the checkout: the link alone is the key.
  const elsewhere = await browser.newContext();
  const statusPage = await elsewhere.newPage();
  await statusPage.goto(fromEmail!);
  await expect(statusPage.getByRole("heading", { level: 1, name: `Zamówienie ${number}` })).toBeVisible();
  await expect(statusPage.getByTestId("order-status")).toHaveText("Opłacone");
  await expect(statusPage.getByTestId("total-gross")).toHaveText(checkoutTotal);
  await expect(statusPage.getByRole("list", { name: "Daty zamówienia" }).getByRole("listitem").filter({ hasText: "Opłacone" })).not.toContainText("jeszcze nie");
  // Another token shows nothing of the order.
  await statusPage.goto(fromEmail!.replace(/#.*/, `#${"A".repeat(43)}`));
  await statusPage.reload();
  await expect(statusPage.getByText(/^Nie znaleźliśmy zamówienia\./)).toBeVisible();
  await expect(statusPage.getByTestId("order-status")).toHaveCount(0);
  await elsewhere.close();

  // The cart is empty after the order, also after a reload.
  await page.goto("/cart");
  await expect(page.getByText("Twój koszyk jest pusty")).toBeVisible();
});

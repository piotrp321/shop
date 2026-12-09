import { expect, type Page, test } from "@playwright/test";
import { apiAmount } from "../support/discount-codes";
import { waitForOrderEmail } from "../support/mailpit";
import { decideAtSimulator, expectSimulatorPage, WEBHOOK_TIMEOUT_MS } from "../support/payment";
import { addVariantOf, chooseDelivery, chooseProvider, fillAddress, STANDARD_DELIVERY, tileNamed } from "../support/shop";

// Demo products (apps/api/fixtures/catalog.yaml, prices.yaml) and the thresholds of the delivery methods of the demo
// (fixtures/delivery-methods.yaml; "Kurier standardowy" is free from 299,00 zł). The tests do not count the methods: they
// rely on "Kurier standardowy" and on the prices of the goods being clearly below or above its threshold.
//  - a mat, 89,90 zł: below the threshold; every variant has 22 units, an order takes 1 (a paid order keeps it for good);
//  - Buty trailowe Norvane Hala 500, 549,00 zł: above it, and 274,50 zł (half of it) below it; 50 units;
//  - Buty szosowe Norvane Tempo 600, 599,00 zł: above it (Jan, as in checkout-customer.spec.ts); 45 units.
const MAT = "Mata do ćwiczeń Lumora Podłoże 6";
const MAT_PAGE = "/c/fitness/trening";
const STANDARD_FREE_FROM = 29900;

// An amount in grosze from the text of a price ("1 234,50 zł" -> 123450).
const groszeOf = (text: string) => Number(text.replace(/\D/g, ""));

const goodsOf = async (page: Page) => groszeOf(await page.getByTestId("cart-total").innerText());
const standardOption = (page: Page) => page.getByRole("group", { name: "Sposób dostawy" }).getByRole("radio", { name: new RegExp(`^${STANDARD_DELIVERY}`) });
const labelOf = async (page: Page) => (await standardOption(page).evaluate((input: HTMLInputElement) => input.labels?.[0]?.textContent ?? "")).trim();

/** One unit of the product of the tile on `path` in the cart, then the checkout; returns the goods of the cart page. */
async function toTheCheckout(page: Page, path: string, product: string): Promise<number> {
  await page.goto(path);
  const tile = tileNamed(page, product);
  await expect(tile).toBeVisible();
  await addVariantOf(page, tile, 1);
  await page.getByRole("link", { name: /^Koszyk/ }).click();
  await expect(page).toHaveURL(/\/cart$/);
  await expect(page.getByTestId("cart-total")).toBeVisible();
  const goods = await goodsOf(page);
  await page.getByRole("link", { name: "Przejdź do kasy" }).click();
  await expect(page).toHaveURL(/\/checkout$/);
  await expect(page.getByRole("heading", { level: 1, name: "Kasa" })).toBeVisible();
  return goods;
}

/** Pays the order of the checkout form with the fast transfer; answers the number of the order. */
async function payAndConfirm(page: Page, accountEmail: string): Promise<string> {
  await chooseProvider(page, "Szybki przelew (demo)");
  await page.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" }).click();
  await expectSimulatorPage(page, "demo-transfer");
  await decideAtSimulator(page, "Zapłać");
  await expect(page.getByRole("heading", { level: 1, name: "Dziękujemy za zamówienie" })).toBeVisible();
  await expect(page.getByText(`Płatność przyjęta. Potwierdzenie wysłaliśmy na adres ${accountEmail}.`)).toBeVisible({ timeout: WEBHOOK_TIMEOUT_MS });
  return (await page.getByTestId("order-number").innerText()).trim();
}

test("a guest below the threshold of free delivery pays for the delivery: the cost is in the summary and the order total on the confirmation page has it", async ({ page }) => {
  const email = `e2e-dostawa+${Date.now()}@example.com`;
  const goods = await toTheCheckout(page, MAT_PAGE, MAT);
  expect(goods).toBeLessThan(STANDARD_FREE_FROM);

  // The option is paid and says what is missing to free delivery; no method is chosen for the customer.
  const label = await labelOf(page);
  expect(label).toContain("Do darmowej dostawy brakuje");
  expect(label).not.toContain("Darmowa");
  await expect(page.getByTestId("checkout-total")).toHaveText("Wybierz sposób dostawy");

  await page.getByLabel("E-mail").fill(email);
  await page.getByLabel("Imię i nazwisko").fill("Anna Testowa");
  await fillAddress(page);
  await chooseDelivery(page);
  const cost = groszeOf(await page.getByTestId("checkout-delivery").innerText());
  expect(cost).toBeGreaterThan(0);
  await expect.poll(async () => groszeOf(await page.getByTestId("checkout-total").innerText())).toBe(goods + cost);
  const checkoutTotal = (await page.getByTestId("checkout-total").innerText()).trim();

  const number = await payAndConfirm(page, email);
  await expect(page.getByTestId("order-total")).toHaveText(checkoutTotal);
  expect(groszeOf(await page.getByTestId("order-total").innerText())).toBe(goods + cost);
  const confirmation = await waitForOrderEmail(email, number);
  expect(confirmation.text).toContain(`Dostawa (${STANDARD_DELIVERY}): ${apiAmount(cost)}`);
  expect(confirmation.text).toContain(`Suma brutto: ${apiAmount(goods + cost)}`);
});


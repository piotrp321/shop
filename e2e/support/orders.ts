import { expect, type Locator, type Page } from "@playwright/test";
import { decideAtSimulator, expectSimulatorPage, WEBHOOK_TIMEOUT_MS } from "./payment";
import { addVariantOf, chooseDelivery, chooseProvider, emptyCart, fillAddress, tileNamed } from "./shop";

const PROVIDERS = {
  "Karta płatnicza (demo)": "demo-card",
  "Szybki przelew (demo)": "demo-transfer",
} as const;

export interface PlaceOrderOptions {
  /** How many units of the first variant to order (default 1). */
  units?: number;
  /** Runs on the checkout page after the address and the delivery are filled, before the provider is chosen. */
  beforePlacing?: (page: Page) => Promise<void>;
}

export interface PlacedOrder {
  number: string;
  /** The gross total with the delivery as the checkout showed it, e.g. "218,99 zł". */
  total: string;
}

/**
 * From a logged-in customer's page: empties the cart, orders one unit of `product` with the standard delivery and the
 * given provider, pays at the simulator and waits for the confirmation page to say the payment is accepted (the webhook
 * reaches the store through the worker). Returns the number and the total of the order the test has just made.
 * `options.units` orders more than one unit; `options.beforePlacing` fills more of the checkout form (e.g. the details
 * for the invoice) once the address and the delivery are chosen.
 */
export async function placeAndPayOrder(
  page: Page,
  product: string,
  provider: keyof typeof PROVIDERS,
  options: PlaceOrderOptions = {},
): Promise<PlacedOrder> {
  await emptyCart(page);
  await page.goto("/");
  const tile = tileNamed(page, product);
  await expect(tile).toBeVisible();
  await addVariantOf(page, tile, options.units ?? 1);

  await page.goto("/cart");
  await page.getByRole("link", { name: "Przejdź do kasy" }).click();
  await expect(page).toHaveURL(/\/checkout$/);
  await expect(page.getByLabel("Imię i nazwisko")).not.toHaveValue("");
  await fillAddress(page);
  await chooseDelivery(page);
  await options.beforePlacing?.(page);
  const total = (await page.getByTestId("checkout-total").innerText()).trim();
  await chooseProvider(page, provider);
  await page.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" }).click();

  await expectSimulatorPage(page, PROVIDERS[provider]);
  await decideAtSimulator(page, "Zapłać");
  const number = (await page.getByTestId("order-number").innerText()).trim();
  expect(number).toMatch(/^R-\d{6,}$/);
  await expect(page.getByText(/^Płatność przyjęta\./)).toBeVisible({ timeout: WEBHOOK_TIMEOUT_MS });
  return { number, total };
}

/** Opens "Moje zamówienia" from the header of the store; the page lists the orders of the customer, newest first. */
export async function openOrderHistory(page: Page): Promise<void> {
  await page.getByRole("banner").getByRole("link", { name: "Moje zamówienia" }).click();
  await expect(page).toHaveURL(/\/konto\/zamowienia$/);
  await expect(page.getByRole("heading", { level: 2, name: "Moje zamówienia" })).toBeVisible();
}

/** The entry of an order (by its number) in the history of the customer. */
export function historyEntry(page: Page, number: string): Locator {
  return historyRows(page).filter({ has: page.getByRole("link", { name: number, exact: true }) });
}

/** The rows of the orders in the history, newest first (the head of the table left out). */
export function historyRows(page: Page): Locator {
  return page.getByRole("table", { name: "Moje zamówienia" }).getByRole("rowgroup").last().getByRole("row");
}

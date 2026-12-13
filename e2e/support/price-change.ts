import { expect, type Page } from "@playwright/test";
import { staff } from "./accounts";
import { openMenuItem } from "./panel-menu";
import { loginStaff } from "./staff-login";

// Two fixed amounts; a test takes the one the product does not have now, so every run really changes the price.
const CANDIDATE_PRICES = [
  { input: "123,45", grosze: 12345 },
  { input: "234,56", grosze: 23456 },
] as const;

// How long a product written a moment ago may take to reach the search index (the event wait of the panel tests).
const INDEX_WAIT_MS = 20_000;

export type PriceChange = { before: number; after: number };

/** The price formatted as the store shows it, with plain spaces (Intl uses non-breaking ones). */
export const formatPln = (grosze: number) =>
  normalize(new Intl.NumberFormat("pl-PL", { style: "currency", currency: "PLN" }).format(grosze / 100));
// Intl separates thousands and the currency sign with non-breaking spaces, which a browser may pick differently.
export const normalize = (text: string) => text.replace(/\s+/g, " ").trim();
const digitsOf = (text: string) => Number(text.replace(/\D/g, ""));

/**
 * Logs the admin into the panel and changes the gross price of the product's only (default) variant to a candidate
 * amount it does not have now, in the card „Ceny i stany” of the product form. Resolves once the card shows the saved
 * price.
 */
export async function changePriceInPanel(page: Page, productName: string): Promise<PriceChange> {
  await loginStaff(page, staff.admin);
  await openMenuItem(page, "Produkty", "Katalog");
  const search = page.getByRole("searchbox", { name: "Szukaj po nazwie albo kodzie produktu" });
  // The list reads the search index, which gets a product created a moment ago asynchronously: an empty answer is not
  // asked again by the page, so the page is read again (the search stays in its address) until the index has it (#1384).
  await search.fill(productName);
  await expect(page).toHaveURL(/[?&]q=/);
  const link = page.getByTestId("product-link").getByText(productName, { exact: true });
  let attempt = 0;
  await expect(async () => {
    if (attempt++ > 0) await page.reload();
    await expect(link, "the search finds the product").toHaveCount(1, { timeout: 3_000 });
  }).toPass({ timeout: INDEX_WAIT_MS });
  await link.click();
  // The link opens the read-only page of the product; the prices are in the card of its edit form.
  await page.getByTestId("edit").click();
  await expect(page).toHaveURL(/\/products\/[0-9a-f-]{36}\/edit$/);

  const row = page.getByTestId("price-stock-row");
  await expect(row, "the product has its one default variant").toHaveCount(1);
  // A product without a price shows "Bez ceny" instead of the amount: its price before is 0.
  await expect(row.getByTestId("gross").or(row.getByTestId("no-price"))).toBeVisible();
  const before = (await row.getByTestId("no-price").count()) > 0 ? 0 : digitsOf(await row.getByTestId("gross").innerText());
  const target = CANDIDATE_PRICES.find((candidate) => candidate.grosze !== before);
  if (target === undefined) throw new Error("no candidate price differs from the current one");

  await row.getByTestId("change-price").click();
  await page.getByTestId("gross-input").fill(target.input);
  await page.getByRole("button", { name: "Zapisz cenę" }).click();
  await expect(page.getByTestId("change-dialog"), "the price change was rejected (conflict, validation or API error)").toBeHidden();
  await expect(row.getByTestId("gross")).toHaveText(new RegExp(`^${target.input.replace(",", "[,.]")}\\s`));

  return { before, after: target.grosze };
}

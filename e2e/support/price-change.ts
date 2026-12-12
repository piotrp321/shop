import { expect, type Locator, type Page } from "@playwright/test";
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
 * The row of the (first) variant of a product on the price list: the list groups the variants under a row of their product
 * (`product-row`, with the name), so the variant row is the one right after that row.
 */
export function variantRowOf(page: Page, productName: string): Locator {
  return page
    .getByTestId("product-row")
    .filter({ has: page.getByTestId("name").getByText(productName, { exact: true }) })
    .locator("xpath=following-sibling::tr[@data-testid='price-row'][1]");
}

/**
 * Logs the admin into the panel and changes the gross price of the product's only (default) variant to a candidate
 * amount it does not have now. Resolves once the panel shows the saved price.
 */
export async function changePriceInPanel(page: Page, productName: string): Promise<PriceChange> {
  await loginStaff(page, staff.admin);
  await openMenuItem(page, "Ceny", "Katalog");
  const search = page.getByRole("searchbox", { name: "Szukaj po nazwie produktu" });
  // The unfiltered first page has many rows: exactly one row means the (debounced) search has been applied. Changing
  // the price earlier would let a late search answer overwrite the row with the old price. The search reads the search
  // index, which gets a product created a moment ago asynchronously: an empty answer is not asked again by the page, so
  // the page is read again (the search stays in its address) until the index has the product (#1384).
  await search.fill(productName);
  await expect(page).toHaveURL(/[?&]q=/);
  let attempt = 0;
  await expect(async () => {
    if (attempt++ > 0) await page.reload();
    await expect(page.getByTestId("price-row"), "the search narrows the list to the one row of the product's default variant").toHaveCount(1, { timeout: 3_000 });
  }).toPass({ timeout: INDEX_WAIT_MS });
  const row = variantRowOf(page, productName);
  await expect(row).toHaveCount(1);

  const before = digitsOf(await row.getByTestId("gross").innerText());
  const target = CANDIDATE_PRICES.find((candidate) => candidate.grosze !== before);
  if (target === undefined) throw new Error("no candidate price differs from the current one");

  await row.getByRole("button", { name: "Zmień cenę" }).click();
  await page.getByTestId("gross-input").fill(target.input);
  await page.getByRole("button", { name: "Zapisz cenę" }).click();
  await expect(page.getByTestId("change-dialog"), "the price change was rejected (conflict, validation or API error)").toBeHidden();
  await expect(row.getByTestId("gross")).toHaveText(new RegExp(`^${target.input.replace(",", "[,.]")}\\s`));

  return { before, after: target.grosze };
}

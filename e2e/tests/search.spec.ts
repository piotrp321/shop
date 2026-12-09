import { expect, test, type Page } from "@playwright/test";
import { tileNames } from "../support/listing";

// Demo product with variants (apps/api/fixtures/catalog.yaml); "asfalt" is a word of its name only.
const PRODUCT_NAME = "Buty szosowe Tarvik Asfalt 200";
const PRODUCT_PATH = "/p/buty-szosowe-tarvik-asfalt-200";

const headerSearch = (page: Page) => page.getByRole("banner").getByRole("searchbox", { name: "Szukaj produktów" });

async function searchFromHeader(page: Page, phrase: string): Promise<void> {
  await headerSearch(page).fill(phrase);
  await headerSearch(page).press("Enter");
}

test("a phrase from the header leads to the results, the product page and the cart", async ({ page }) => {
  await page.goto("/");
  await searchFromHeader(page, "asfalt");

  await expect(page).toHaveURL(/\/szukaj\?q=asfalt$/);
  await expect(page.getByRole("heading", { level: 1, name: "Wyniki dla „asfalt”" })).toBeVisible();
  await expect(page).toHaveTitle("Wyniki dla „asfalt” | Worf");
  await expect(headerSearch(page)).toHaveValue("asfalt");
  await expect(page.getByRole("navigation", { name: "Ścieżka" }).getByRole("link")).toHaveText(["Wszystkie produkty"]);
  expect(await tileNames(page)).toContain(PRODUCT_NAME);

  await page.getByRole("main").getByRole("heading", { level: 2, name: PRODUCT_NAME, exact: true }).getByRole("link").click();
  await expect(page).toHaveURL(new RegExp(`${PRODUCT_PATH}$`));
  await expect(page.getByRole("heading", { level: 1, name: PRODUCT_NAME })).toBeVisible();
  // A client navigation keeps the slot of /szukaj; the field is emptied when the phrase leaves the address.
  await expect(headerSearch(page)).toHaveValue("");

  const choose = (name: string) => page.getByRole("main").getByRole("button", { name, exact: true });
  await choose("czarny").click();
  await choose("42").click();
  await page.getByRole("button", { name: "Do koszyka" }).click();
  await expect(page.getByText("Dodano do koszyka")).toBeVisible();
  await expect(page.getByTestId("cart-count")).toHaveText("1");
});

test("the search page is noindex, follow and has no canonical address", async ({ request }) => {
  const html = await (await request.get("/szukaj?q=kurtki&sort=cena-rosnaco")).text();
  expect(html).toMatch(/<meta name="robots" content="noindex, follow"\/?>/);
  expect(html).not.toContain('rel="canonical"');

  const short = await (await request.get("/szukaj?q=k")).text();
  expect(short).toMatch(/<meta name="robots" content="noindex, follow"\/?>/);
  expect(short).not.toContain('rel="canonical"');
});


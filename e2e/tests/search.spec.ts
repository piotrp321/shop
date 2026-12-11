import { expect, test, type Page } from "@playwright/test";
import { tileNames } from "../support/listing";
import { productPath } from "../support/product-path";

// Demo product with variants (apps/api/fixtures/catalog.yaml); "asfalt" is a word of its name only.
const PRODUCT_NAME = "Buty szosowe Tarvik Asfalt 200";

const headerSearch = (page: Page) => page.getByRole("banner").getByRole("searchbox", { name: "Szukaj produktów" });

async function searchFromHeader(page: Page, phrase: string): Promise<void> {
  await headerSearch(page).fill(phrase);
  await headerSearch(page).press("Enter");
}

test("a phrase from the header leads to the results, the product page and the cart", async ({ page, request }) => {
  const productAddress = await productPath(request, PRODUCT_NAME);
  await page.goto("/");
  await searchFromHeader(page, "asfalt");

  await expect(page).toHaveURL(/\/szukaj\/asfalt$/);
  await expect(page.getByRole("heading", { level: 1, name: "Wyniki dla „asfalt”" })).toBeVisible();
  await expect(page).toHaveTitle("Wyniki dla „asfalt” | Worf");
  await expect(headerSearch(page)).toHaveValue("asfalt");
  await expect(page.getByRole("navigation", { name: "Ścieżka" }).getByRole("link")).toHaveText(["Wszystkie produkty"]);
  expect(await tileNames(page)).toContain(PRODUCT_NAME);

  await page.getByRole("main").getByRole("heading", { level: 2, name: PRODUCT_NAME, exact: true }).getByRole("link").click();
  await expect(page).toHaveURL(new RegExp(`${productAddress}$`));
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
  const html = await (await request.get("/szukaj/kurtki?sort=cena-rosnaco")).text();
  expect(html).toMatch(/<meta name="robots" content="noindex, follow"\/?>/);
  expect(html).not.toContain('rel="canonical"');

  const short = await (await request.get("/szukaj/k")).text();
  expect(short).toMatch(/<meta name="robots" content="noindex, follow"\/?>/);
  expect(short).not.toContain('rel="canonical"');
});


test("the form without JavaScript sends the phrase to /szukaj?q=, which redirects to the address of the search", async ({ request }) => {
  for (const [query, address] of [
    ["kurtki", "/szukaj/kurtki"],
    ["kurtka%20zimowa", "/szukaj/kurtka%20zimowa"],
    ["a%2Fb%3F%23%25%2B", "/szukaj/a%2Fb%3F%23%25%2B"],
    ["%C5%82%C3%B3d%C5%BA", "/szukaj/%C5%82%C3%B3d%C5%BA"],
  ] as const) {
    const response = await request.get(`/szukaj?q=${query}`, { maxRedirects: 0 });
    expect(response.status(), `/szukaj?q=${query}`).toBe(307);
    const location = new URL(response.headers().location ?? "", "http://localhost");
    expect(location.pathname + location.search).toBe(address);
  }
});

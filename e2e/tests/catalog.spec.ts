import { expect, test, type Page } from "@playwright/test";
import { openCategoryFromMenu } from "../support/menu";
import { urls } from "../support/urls";

const grid = (page: Page) => page.getByTestId("product-grid");
const productNames = (page: Page) => grid(page).getByRole("heading").allInnerTexts();
const pageIndicator = (page: Page) => page.getByText(/^Strona \d+ z \d+$/);

/** Product names of every page of the current listing, following "next page" until it disappears. */
async function allProductNames(page: Page): Promise<string[]> {
  const names: string[] = [];
  for (let current = 1; ; current++) {
    // A single-page listing has no indicator; after "next" the indicator must show the incremented page.
    if (current > 1) await expect(pageIndicator(page)).toHaveText(new RegExp(`^Strona ${current} z \\d+$`));
    names.push(...(await productNames(page)));
    const next = page.getByRole("link", { name: "Przejdź do następnej strony" });
    if ((await next.count()) === 0) return names;
    await next.click();
  }
}

test("home page shows products with loaded photos", async ({ page }) => {
  await page.goto("/");
  // The default state of the home page: the h1 is the name of the store (out of sight), the first slide of the hero is an h2 and
  // „Wszystkie produkty” is the h2 above the list.
  await expect(page.getByRole("heading", { level: 1, name: "Worf", includeHidden: true })).toHaveCount(1);
  await expect(page.getByRole("region", { name: "Oferty sklepu" }).getByRole("heading", { level: 2, name: "Ruszaj w góry z lekkim plecakiem", includeHidden: true })).toHaveCount(1);
  await expect(page.getByRole("heading", { level: 2, name: "Wszystkie produkty" })).toBeVisible();

  const tiles = grid(page).getByRole("listitem");
  await expect(tiles.first()).toBeVisible();
  expect(await tiles.count()).toBeGreaterThan(1);

  // Photos below the fold are lazy: scroll each into view before checking that it decoded.
  const images = grid(page).locator("img");
  const count = await images.count();
  expect(count).toBeGreaterThan(0);
  for (let i = 0; i < count; i++) {
    const image = images.nth(i);
    await image.scrollIntoViewIfNeeded();
    await expect.poll(() => image.evaluate((img: HTMLImageElement) => img.naturalWidth), { message: `photo ${i} did not load` }).toBeGreaterThan(0);
  }
});

test("a category shows the products of its subcategories too", async ({ page }) => {
  await page.goto("/");

  await openCategoryFromMenu(page, "Bieganie", "Buty biegowe");
  await expect(page).toHaveURL(/\/bieganie\/buty$/);
  await expect(page.getByRole("heading", { level: 1, name: "Buty biegowe" })).toBeVisible();
  const parentNames = await allProductNames(page);

  await openCategoryFromMenu(page, "Bieganie", "Buty trailowe");
  await expect(page).toHaveURL(/\/bieganie\/buty\/trailowe$/);
  await expect(page.getByRole("heading", { level: 1, name: "Buty trailowe" })).toBeVisible();
  const childNames = await allProductNames(page);

  expect(childNames.length).toBeGreaterThan(0);
  expect(parentNames.length).toBeGreaterThan(childNames.length);
  for (const name of childNames) {
    expect(parentNames).toContain(name);
  }
});

test("a category page has the path, the number of products, its own canonical address and structured data", async ({ page }) => {
  await page.goto("/bieganie/buty/trailowe");

  const path = page.getByRole("navigation", { name: "Ścieżka" });
  await expect(path.getByRole("link")).toHaveText(["Wszystkie produkty", "Bieganie", "Buty biegowe"]);
  await expect(path.getByText("Buty trailowe", { exact: true })).toHaveAttribute("aria-current", "page");
  await expect(page.getByRole("heading", { level: 1 })).toHaveText("Buty trailowe");
  await expect(page.getByRole("main").getByText(/^\d+ (produkt|produkty|produktów)$/)).toBeVisible();
  await expect(page).toHaveTitle("Buty trailowe | Worf");
  await expect(page.locator('link[rel="canonical"]')).toHaveAttribute("href", /\/bieganie\/buty\/trailowe$/);

  const scripts = await page.locator('script[type="application/ld+json"]').allTextContents();
  const breadcrumb = scripts.map((text) => JSON.parse(text)).find((entry) => entry["@type"] === "BreadcrumbList");
  expect(breadcrumb.itemListElement.map((item: { name: string }) => item.name)).toEqual(["Wszystkie produkty", "Bieganie", "Buty biegowe", "Buty trailowe"]);
  expect(breadcrumb.itemListElement.at(-1).item).toBe(`${urls.store}/bieganie/buty/trailowe`);

  await path.getByRole("link", { name: "Bieganie", exact: true }).click();
  await expect(page).toHaveURL(/\/bieganie$/);
});

test("an unknown category path is a 404 that search engines do not index", async ({ page }) => {
  const response = await page.goto("/bieganie/nie-ma-takiej");
  expect(response?.status()).toBe(404);
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute("content", /noindex/);
});

test("the address of the first page has no number, a page past the last one is a 404, the old addresses do not exist", async ({ request }) => {
  const get = (path: string) => request.get(path, { maxRedirects: 0 });
  const locationOf = (response: Awaited<ReturnType<typeof get>>) => {
    const target = new URL(response.headers().location ?? "", urls.store);
    return target.pathname + target.search;
  };

  const first = await get("/bieganie/buty/1?sort=nazwa");
  expect(first.status()).toBe(308);
  expect(locationOf(first)).toBe("/bieganie/buty?sort=nazwa");
  const firstOfAll = await get("/1");
  expect(firstOfAll.status()).toBe(308);
  expect(locationOf(firstOfAll)).toBe("/");

  expect((await get("/bieganie/buty/999")).status(), "a page past the last one").toBe(404);
  expect((await get("/999")).status(), "a page past the last one of all products").toBe(404);
  expect((await get("/bieganie/buty/02")).status(), "a page number with a leading zero").toBe(404);
  expect((await get("/c/bieganie/buty")).status(), "the old /c/<path> address").toBe(404);
  const noParameter = await get("/?page=2");
  expect(noParameter.status(), "?page= is not a parameter of the store: the plain first page").toBe(200);
  expect(/<link rel="canonical" href="([^"]*)"/.exec(await noParameter.text())?.[1]).toBe(`${urls.store}/`);
});

test("the pages of a listing have their own paths: /2 after /, and the first page again without a number", async ({ page }) => {
  await page.goto("/");
  await page.getByRole("link", { name: "Przejdź do następnej strony" }).click();
  await expect(page).toHaveURL(`${urls.store}/2`);
  await expect(pageIndicator(page)).toHaveText(/^Strona 2 z \d+$/);
  await expect(page.getByRole("heading", { level: 1 })).toHaveText("Wszystkie produkty");

  await page.getByRole("link", { name: "Przejdź do poprzedniej strony" }).click();
  await expect(page).toHaveURL(`${urls.store}/`);
});

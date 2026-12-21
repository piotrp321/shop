import { expect, test, type Page } from "@playwright/test";
import { openCategoryFromMenu } from "../support/menu";
import { mainPrice, mainTestId, productPath } from "../support/product-path";
import { registerCustomer } from "../support/customer-account";
import { urls } from "../support/urls";
import { cartLineOf } from "../support/variants";

// Demo product with variants and a photo (apps/api/fixtures/catalog.yaml), in Bieganie > Buty biegowe > Buty szosowe.
const PRODUCT_NAME = "Buty szosowe Tarvik Asfalt 200";

test("from the list to the product page: the path, the photo and the structured data", async ({ page, request }) => {
  const PRODUCT_PATH = await productPath(request, PRODUCT_NAME);
  await page.goto("/");
  await openCategoryFromMenu(page, "Bieganie", "Buty szosowe");
  await expect(page).toHaveURL(/\/bieganie\/buty\/szosowe$/);
  await expect(page.getByRole("heading", { level: 1, name: "Buty szosowe" })).toBeVisible();

  await page.getByRole("main").getByRole("heading", { name: PRODUCT_NAME, exact: true }).getByRole("link").click();

  await expect(page).toHaveURL(new RegExp(`${PRODUCT_PATH}$`));
  await expect(page.getByRole("heading", { level: 1, name: PRODUCT_NAME })).toBeVisible();
  await expect(page).toHaveTitle(`${PRODUCT_NAME} | Worf`);
  await expect(page.locator('link[rel="canonical"]')).toHaveAttribute("href", new RegExp(`${PRODUCT_PATH}$`));

  const path = page.getByRole("navigation", { name: "Ścieżka" });
  await expect(path.getByRole("link")).toHaveText(["Wszystkie produkty", "Bieganie", "Buty biegowe", "Buty szosowe"]);

  // The photos are one under the other; the first one decodes (it is eager, the others are lazy).
  const photos = page.getByRole("main").locator("img");
  expect(await photos.count()).toBeGreaterThan(0);
  await expect.poll(() => photos.first().evaluate((img: HTMLImageElement) => img.naturalWidth), { message: "the first photo did not load" }).toBeGreaterThan(0);

  // Before a variant is chosen: the price of the product ("od X zł" when the variants differ) and its level.
  await expect(mainPrice(page)).toHaveText(/^(od )?\d/);
  await expect(mainTestId(page, "availability")).toBeVisible();

  const scripts = await page.locator('script[type="application/ld+json"]').allTextContents();
  const data = scripts.map((text) => JSON.parse(text));
  const product = data.find((entry) => entry["@type"] === "Product");
  const breadcrumb = data.find((entry) => entry["@type"] === "BreadcrumbList");
  expect(product.name).toBe(PRODUCT_NAME);
  expect(product.url).toMatch(new RegExp(`${PRODUCT_PATH}$`));
  expect(product.offers.length).toBeGreaterThan(0);
  expect(product.offers[0]).toMatchObject({ "@type": "Offer", priceCurrency: "PLN" });
  expect(breadcrumb.itemListElement.map((item: { name: string }) => item.name)).toEqual(["Wszystkie produkty", "Bieganie", "Buty biegowe", "Buty szosowe"]);
  expect(breadcrumb.itemListElement.map((item: { item: string }) => new URL(item.item).pathname)).toEqual(["/", "/bieganie", "/bieganie/buty", "/bieganie/buty/szosowe"]);
  expect(await path.getByRole("link").evaluateAll((links) => links.map((link) => link.getAttribute("href")))).toEqual(["/", "/bieganie", "/bieganie/buty", "/bieganie/buty/szosowe"]);

  // The last category of the path leads back to the list of that category.
  await path.getByRole("link", { name: "Buty szosowe", exact: true }).click();
  await expect(page).toHaveURL(/\/bieganie\/buty\/szosowe$/);
  await expect(page.getByRole("heading", { level: 1, name: "Buty szosowe" })).toBeVisible();
});

test("an unknown product is a 404 that search engines do not index", async ({ page }) => {
  const response = await page.goto("/p9007199254740991-nie-ma-takiego-produktu");
  expect(response?.status()).toBe(404);
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute("content", /noindex/);
});

test("the address of a product with another slug or none redirects to the canonical one, the old /p/<slug> address is a 404", async ({ request }) => {
  const canonical = await productPath(request, PRODUCT_NAME);
  const publicId = /^\/p(\d+)-/.exec(canonical)![1];
  for (const wrong of [`/p${publicId}-zly-slug`, `/p${publicId}`]) {
    const response = await request.get(wrong, { maxRedirects: 0 });
    expect(response.status(), wrong).toBe(308);
    expect(new URL(response.headers().location ?? "", urls.store).pathname, wrong).toBe(canonical);
  }
  expect((await request.get("/p/buty-szosowe-tarvik-asfalt-200", { maxRedirects: 0 })).status(), "the old address with the slug only").toBe(404);
});

test("Varnish keeps the HTML of a product page, never its RSC payload", async ({ request }) => {
  const PRODUCT_PATH = await productPath(request, PRODUCT_NAME);
  const get = (path: string, headers: Record<string, string> = {}) => request.get(`${urls.storeCache}${path}`, { headers, maxRedirects: 0 });

  expect((await get(PRODUCT_PATH)).status()).toBe(200);
  const second = await get(PRODUCT_PATH);
  expect(second.status()).toBe(200);
  expect(second.headers()["x-cache"]).toBe("HIT");
  expect(second.headers()["cache-control"]).toBe("no-cache");

  // The navigation of the client (RSC) goes to the store every time.
  for (let attempt = 0; attempt < 2; attempt++) {
    const response = await get(PRODUCT_PATH, { RSC: "1" });
    expect(response.headers()["x-cache"], `RSC of ${PRODUCT_PATH}`).not.toBe("HIT");
  }
});

// The shell of the cart is a page of Varnish (docs/features/frontend-cache/spec.md, F1): the same HTML for everyone, the
// lines, the counters and the session are read by the browser from the BFF, which is never cached.
test("Varnish keeps the shell of the cart, the same for a visitor with a cart cookie, and never the BFF of the cart", async ({ request }) => {
  const get = (path: string, headers: Record<string, string> = {}) => request.get(`${urls.storeCache}${path}`, { headers, maxRedirects: 0 });
  const CART_COOKIE = "store_cart=aaaa.bbbb; store_present=1";

  expect((await get("/cart")).status()).toBe(200);
  const second = await get("/cart");
  expect(second.status()).toBe(200);
  expect(second.headers()["x-cache"], "the second request of /cart").toBe("HIT");

  const withCookie = await get("/cart", { Cookie: CART_COOKIE });
  expect(withCookie.status()).toBe(200);
  expect(withCookie.headers()["x-cache"], "/cart with the cart cookie").toBe("HIT");
  expect(await withCookie.text(), "the shell has no data of a cart").toBe(await second.text());

  for (let attempt = 0; attempt < 2; attempt++) {
    for (const headers of [{}, { Cookie: CART_COOKIE }] as Record<string, string>[]) {
      const response = await get("/api/cart", headers);
      expect(response.headers()["x-cache"], `/api/cart ${JSON.stringify(headers)}`).not.toBe("HIT");
    }
  }
});

// Every variant of this product is in stock (apps/api/fixtures/stock.yaml), so no value is disabled here; the
// disabled values are covered by the unit tests.
async function chooseBlack42AndAdd(page: Page): Promise<void> {
  const choose = (name: string) => page.getByRole("main").getByRole("button", { name, exact: true });
  const add = page.getByRole("button", { name: "Do koszyka" });

  // Nothing is chosen yet: the later axis waits and the button is off.
  await expect(add).toBeDisabled();
  await expect(choose("42")).toBeDisabled();

  await choose("czarny").click();
  await expect(choose("czarny")).toHaveAttribute("aria-pressed", "true");
  await expect(add).toBeDisabled();
  await choose("czarny").click(); // a second click does not unselect
  await expect(choose("czarny")).toHaveAttribute("aria-pressed", "true");
  await choose("42").click();

  // The price and the level of the chosen variant replace the "od X zł" of the product.
  await expect(mainPrice(page)).toHaveText(/^\d/);
  await expect(mainTestId(page, "availability")).toHaveText(/^(Dostępny|Ostatnie sztuki)$/);
  await expect(add).toBeEnabled();
  await add.click();
  await expect(page.getByText("Dodano do koszyka")).toBeVisible();
  await expect(page.getByTestId("cart-count")).toHaveText("1");
}

test("a guest chooses the colour and the size on the product page and adds the variant to the cart", async ({ page, request }) => {
  await page.goto(await productPath(request, PRODUCT_NAME));
  await expect(page.getByTestId("cart-count")).toHaveText("0");
  await chooseBlack42AndAdd(page);

  await page.getByRole("link", { name: /^Koszyk/ }).click();
  await expect(page.getByRole("heading", { level: 1, name: "Koszyk" })).toBeVisible();
  const line = cartLineOf(page, PRODUCT_NAME, "czarny, 42");
  await expect(line).toHaveCount(1);
  await expect(line.getByRole("spinbutton")).toHaveValue("1");
});

test("a signed-in customer chooses the colour and the size on the product page and adds the variant to the cart", async ({ page, request }) => {
  await registerCustomer(page, "karta-produktu");

  await page.goto(await productPath(request, PRODUCT_NAME));
  await expect(page.getByTestId("cart-count")).toHaveText("0");
  await chooseBlack42AndAdd(page);

  await page.getByRole("link", { name: /^Koszyk/ }).click();
  await expect(page.getByRole("heading", { level: 1, name: "Koszyk" })).toBeVisible();
  const line = cartLineOf(page, PRODUCT_NAME, "czarny, 42");
  await expect(line).toHaveCount(1);
  await expect(line.getByRole("spinbutton")).toHaveValue("1");
});

import { expect, test, type APIRequestContext, type Page } from "@playwright/test";
import { countOf, filterBox, gridTiles, shownCount, tileNames } from "../support/listing";
import { openCategoryFromMenu } from "../support/menu";
import { changePriceInPanel, normalize } from "../support/price-change";
import { urls } from "../support/urls";

// Bieganie > Buty biegowe: 12 products in Buty szosowe and Buty trailowe, colours and sizes 40-46, 349-699 zł
// (apps/api/fixtures/catalog.yaml).
const SHOES = "/bieganie/buty";

type CategoryNode = { id: string; path: string; children: CategoryNode[] };

/** The `total` of the API for the category of the path and the rest of the query: the numbers the store must show. */
async function apiTotal(request: APIRequestContext, categoryPath: string | null, query: string): Promise<number> {
  let category = "";
  if (categoryPath !== null) {
    const tree = (await (await request.get(`${urls.api}/api/v1/categories`)).json()) as CategoryNode[];
    const find = (nodes: CategoryNode[]): CategoryNode | undefined => {
      for (const node of nodes) {
        if (node.path === categoryPath) return node;
        const below = find(node.children);
        if (below !== undefined) return below;
      }
      return undefined;
    };
    category = `category=${find(tree)!.id}&`;
  }
  const response = await request.get(`${urls.api}/api/v1/products?${category}${query}&perPage=1`);
  expect(response.status()).toBe(200);
  return ((await response.json()) as { total: number }).total;
}

const activeFilters = (page: Page) => page.getByRole("list", { name: "Aktywne filtry" });
const robotsOf = (html: string) => /<meta name="robots" content="([^"]*)"/.exec(html)?.[1] ?? null;
const canonicalOf = (html: string) => /<link rel="canonical" href="([^"]*)"/.exec(html)?.[1] ?? null;

test("from the menu to a category: subcategories, a colour and then a size narrow the list to the counts the panel shows", async ({ page, request }) => {
  await page.goto("/");
  await openCategoryFromMenu(page, "Bieganie", "Buty biegowe");
  await expect(page).toHaveURL(new RegExp(`${SHOES}$`));
  await expect(page.getByRole("navigation", { name: "Ścieżka" }).getByRole("link")).toHaveText(["Wszystkie produkty", "Bieganie"]);
  const categories = page.getByRole("navigation", { name: "Kategorie" });
  // The count is a pill on the screen and „(6)” for a screen reader.
  await expect(categories.getByRole("link")).toHaveCount(2);
  await expect(categories.getByRole("link").nth(0)).toHaveAccessibleName("Buty szosowe (6)");
  await expect(categories.getByRole("link").nth(1)).toHaveAccessibleName("Buty trailowe (6)");
  expect(await shownCount(page)).toBe(12);

  // The number next to a value is the number of products after adding it.
  const colour = filterBox(page, "niebieski");
  const afterColour = await countOf(colour);
  await colour.click();
  await expect(page).toHaveURL(/\?o=Kolor%3Aniebieski$/);
  await expect(filterBox(page, "niebieski")).toBeChecked();
  await expect(activeFilters(page)).toContainText("Kolor: niebieski");
  await expect.poll(() => shownCount(page)).toBe(afterColour);

  const size = filterBox(page, "42");
  const afterSize = await countOf(size);
  await size.click();
  await expect(page).toHaveURL(/\?o=Kolor%3Aniebieski&o=Rozmiar%3A42$/);
  await expect.poll(() => shownCount(page)).toBe(afterSize);
  expect(afterSize).toBe(await apiTotal(request, "bieganie/buty", "option=Kolor:niebieski&option=Rozmiar:42"));
  await expect(activeFilters(page).getByRole("listitem")).toHaveCount(2);

  // A subcategory link (only the ones with matching products are left) keeps the filters.
  await categories.getByRole("link").first().click();
  await expect(page).toHaveURL(/\/bieganie\/buty\/(szosowe|trailowe)\?o=Kolor%3Aniebieski&o=Rozmiar%3A42$/);
  expect(await shownCount(page)).toBe(afterSize);
});

test("a sort or a filter makes the page noindex, follow with the plain first page as canonical; a page alone stays indexable", async ({ request }) => {
  const store = urls.store;
  const get = async (path: string) => (await request.get(path)).text();

  for (const [path, canonical] of [
    ["/bieganie?sort=cena-rosnaco", `${store}/bieganie`],
    ["/bieganie/buty?o=Kolor%3Aczarny", `${store}${SHOES}`],
    ["/bieganie?cena-od=100", `${store}/bieganie`],
    ["/bieganie?cena-do=900", `${store}/bieganie`],
    ["/bieganie?dostepne=1", `${store}/bieganie`],
    ["/bieganie?sort=najnowsze", `${store}/bieganie`],
    ["/?sort=nazwa", `${store}/`],
    ["/2?sort=cena-rosnaco", `${store}/`],
  ] as const) {
    const html = await get(path);
    expect(robotsOf(html), path).toBe("noindex, follow");
    expect(canonicalOf(html), path).toBe(canonical);
  }

  // The second page of the list of all products (the demo catalog has more than one page of products) is indexable, with its own address.
  const plain = await get("/2");
  expect(robotsOf(plain)).toBeNull();
  expect(canonicalOf(plain)).toBe(`${store}/2`);

  // The phrase of the search page means nothing on a listing.
  const ignored = await get("/bieganie?q=kurtka");
  expect(robotsOf(ignored)).toBeNull();
  expect(canonicalOf(ignored)).toBe(`${store}/bieganie`);
  expect(ignored).not.toMatch(/href="[^"]*q=kurtka/);
  expect(ignored).not.toContain('name="q" value=');
});

// A demo product with the default variant only (apps/api/fixtures/catalog.yaml), in "Fitness" > "Trening".
const PRODUCT_NAME = "Hantle regulowane Lumora Para 10";
// A price change reaches the lists within the TTL of Varnish (60 s) and the reindexing.
const FILTER_WAIT_MS = 90_000;

test("a price changed in the panel changes the result of the price filter within 90 s", async ({ page, context }) => {
  test.setTimeout(FILTER_WAIT_MS + 90_000);

  const store = await context.newPage();
  const withProduct = async (path: string): Promise<boolean> => {
    await store.goto(path);
    await expect(store.getByRole("heading", { level: 1 })).toBeVisible();
    return (await tileNames(store)).includes(PRODUCT_NAME);
  };
  /** Every whole-zloty range [n, n + 1] zł holds the price of the product when n is its price rounded down. */
  const priceFilter = (grosze: number) => `/fitness/trening?cena-od=${Math.floor(grosze / 100)}&cena-do=${Math.floor(grosze / 100) + 1}`;

  await store.goto("/fitness/trening");
  const tile = gridTiles(store).filter({ has: store.getByRole("heading", { level: 2, name: PRODUCT_NAME, exact: true }) });
  const before = Number(normalize(await tile.getByTestId("price").innerText()).replace(/\D/g, ""));
  expect(await withProduct(priceFilter(before)), "the product is in the filter of its current price").toBe(true);

  const change = await changePriceInPanel(page, PRODUCT_NAME);
  const changedAt = Date.now();
  expect(change.before).toBe(before);
  const remaining = () => Math.max(1, FILTER_WAIT_MS - (Date.now() - changedAt));

  await expect
    .poll(() => withProduct(priceFilter(change.after)), { message: "the product did not reach the filter of its new price within 90 s", timeout: remaining(), intervals: [3_000] })
    .toBe(true);
  await expect
    .poll(() => withProduct(priceFilter(change.before)), { message: "the product stayed in the filter of its old price within 90 s", timeout: remaining(), intervals: [3_000] })
    .toBe(false);
});

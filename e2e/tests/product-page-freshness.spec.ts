import { expect, test, type APIRequestContext } from "@playwright/test";
import { changePriceInPanel, formatPln, normalize } from "../support/price-change";
import { productPath } from "../support/product-path";
import { urls } from "../support/urls";

// The HTML cache of the store (Varnish, docs/features/frontend-cache/spec.md, F8, F9): after a price change the
// product page is purged as soon as the search index has the change and the listing of its category in the next
// grouped purge (a window of 30 s). No page goes back to the old price afterwards (the second purge after 30 s).
const PRODUCT_NAME = "Hantle regulowane Lumora Para 10";
const LISTING_PATH = "/fitness/trening";
// The event is handled (outbox, RabbitMQ, index, purge) within this time; the listing waits for one more window.
const PRODUCT_WAIT_MS = 20_000;
const LISTING_WAIT_MS = 75_000;

type Reading = { cache: string | undefined; price: string | null };

/** The price in the HTML of a page through Varnish: of the product page, or of the tile of the product on a listing. */
async function read(request: APIRequestContext, path: string): Promise<Reading> {
  const response = await request.get(`${urls.storeCache}${path}`);
  expect(response.status(), `${path} did not render`).toBe(200);
  const html = await response.text();
  const from = /^\/p[1-9][0-9]*-/.test(path) ? 0 : html.indexOf(PRODUCT_NAME);
  const price = from < 0 ? null : (html.slice(from).match(/data-testid="price"[^>]*>([^<]*)</)?.[1] ?? null);
  return { cache: response.headers()["x-cache"], price: price === null ? null : normalize(price) };
}

test("after a price change Varnish serves the new price on the product page and then on the listing", async ({ page, request }) => {
  test.setTimeout(LISTING_WAIT_MS + 90_000);
  const PRODUCT_PATH = await productPath(request, PRODUCT_NAME);

  // Both pages are in the cache before the change.
  for (const path of [PRODUCT_PATH, LISTING_PATH]) {
    await read(request, path);
    expect((await read(request, path)).cache, `${path} was not cached`).toBe("HIT");
  }

  const change = await changePriceInPanel(page, PRODUCT_NAME);
  const newPrice = formatPln(change.after);
  const pricesOf = async () => [(await read(request, PRODUCT_PATH)).price, (await read(request, LISTING_PATH)).price];

  await expect.poll(async () => (await read(request, PRODUCT_PATH)).price, { message: "the product page kept the old price", timeout: PRODUCT_WAIT_MS, intervals: [500] }).toBe(newPrice);
  await expect.poll(async () => (await read(request, LISTING_PATH)).price, { message: "the listing kept the old price", timeout: LISTING_WAIT_MS, intervals: [1_000] }).toBe(newPrice);

  // Cached again, and nothing goes back to the old price (a render between the two purges cannot stay).
  expect(await pricesOf()).toEqual([newPrice, newPrice]);
  expect((await read(request, PRODUCT_PATH)).cache).toBe("HIT");
});

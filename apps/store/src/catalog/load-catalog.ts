import { cacheLife } from "next/cache";
import { cache } from "react";
import { CATALOG_READ_TIMEOUT_MS, createApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { LISTING_LIFE } from "./cache-life";
import { isCachedListingRender } from "./cached-render";
import { isProductOffer, isProductPage } from "./listing-contract";
import type { ApiListQuery } from "./listing-query";

type ProductPage = components["schemas"]["ProductPage"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

export type CatalogResult =
  | { kind: "ok"; products: ProductPage; offers: Record<string, ProductOffer>; offersFailed: boolean }
  | { kind: "invalid-filter" }
  | { kind: "unknown-category" }
  | { kind: "unavailable" };

/**
 * One line of the server log per degraded catalog read (docs/features/overload-protection/spec.md, R5), JSON with a
 * fixed name for the queries of Loki and the alert `CatalogDegraded`: `unavailable` is a listing without products,
 * `read_failed` a list without offers. `cause` is `timeout`, `network`, `body` or `status_<code>`; `endpoint` is the path of
 * the API without the query (the phrase and the filters stay out of the log).
 */
function logDegraded(kind: "unavailable" | "read_failed", cause: string, endpoint: string): void {
  console.warn(JSON.stringify({ event: "catalog_degraded", kind, cause, endpoint }));
}

// A body that is not JSON (e.g. an HTML page of a proxy with 200) fails its parsing with a SyntaxError.
const causeOf = (error: unknown) => (error instanceof SyntaxError ? "body" : error instanceof Error && error.name === "TimeoutError" ? "timeout" : "network");

// The answers that mean "try again later": the API refused or failed, or Varnish could not reach it.
const isTransient = (status: number) => status === 429 || status >= 500;

/**
 * The catalog reads go through Varnish (`API_CATALOG_URL`), never straight to the API: they are public and cached.
 * The cart, the merge and the login use `API_INTERNAL_URL` (see `src/auth/deps.ts`).
 *
 * The HTML of a listing is kept for at most 6 s in the shared cache (`listing-cache.ts`) and the reads behind it only
 * in Varnish, so each list read says `cache: "no-store"` (no Next.js data cache, no `next.revalidate`, no tags).
 */
function catalogClient() {
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    throw new Error("API_CATALOG_URL is not set.");
  }
  return createApiClient({ baseUrl, timeoutMs: CATALOG_READ_TIMEOUT_MS });
}

/**
 * The offers of the products (variants, "from" price and level, all computed by the API), by product id, in one
 * request. They are an addition to the list, so a failure (status, network, limit of time, unexpected body) does not
 * fail the page: it is the event `read_failed` and the products show without prices, levels, variant choice and button.
 * The API answers one offer for every requested product, so an answer without the offer of a product of the page, or
 * with an offer of another shape (dropped, it would throw in the tile), is that failure too, for those products only.
 * `complete: false` makes the listing a degraded answer (`data-catalog-state="degraded"`).
 */
async function loadOffers(
  client: ReturnType<typeof catalogClient>,
  products: ProductPage["items"],
): Promise<{ offers: Record<string, ProductOffer>; complete: boolean }> {
  if (products.length === 0) {
    return { offers: {}, complete: true };
  }
  const endpoint = "/api/v1/product-offers";
  try {
    const { data, response } = await client.GET(endpoint, {
      params: { query: { productId: products.map((product) => product.id) } },
      cache: "no-store",
    });
    if (data === undefined || !Array.isArray(data.items)) {
      logDegraded("read_failed", data === undefined ? `status_${response.status}` : "body", endpoint);
      return { offers: {}, complete: false };
    }
    const offers = Object.fromEntries(data.items.filter(isProductOffer).map((offer) => [offer.productId, offer]));
    const complete = products.every((product) => Object.hasOwn(offers, product.id));
    if (!complete) {
      logDegraded("read_failed", "body", endpoint);
    }
    return { offers, complete };
  } catch (error) {
    logDegraded("read_failed", causeOf(error), endpoint);
    return { offers: {}, complete: false };
  }
}


/**
 * Loads one page of products, then the offers of that page. `category` is the id of the category (the page resolved it
 * in the category tree) or, on `/`, the raw `category` parameter; the other parameters are the phrase, the filters and
 * the sort, already in the words of the API (`toApiQuery`). A 400 for the filter becomes `invalid-filter` and a
 * 404 for the product list (the category does not exist) becomes `unknown-category`. A list that cannot be read now (5xx,
 * 429, the limit of time, the network, a 200 whose body is not a product page of the contract, `isProductPage`) is `unavailable` and the event `catalog_degraded`: the page shows that the
 * products cannot be loaded (docs/features/overload-protection/spec.md, R3). Any other status is thrown and handled by
 * `app/error.tsx`.
 */
export async function loadCatalog(params: ApiListQuery): Promise<CatalogResult> {
  const client = catalogClient();
  // The API validates the filter. A malformed value is sent as it came and comes back as 400, so the numbers (typed
  // as numbers in the schema) go on as the strings they are.
  const endpoint = "/api/v1/products";
  let products;
  try {
    products = await client.GET(endpoint, {
      params: {
        query: {
          category: params.category,
          q: params.q,
          option: params.option,
          priceMin: params.priceMin as unknown as number,
          priceMax: params.priceMax as unknown as number,
          available: params.available,
          sort: params.sort,
          page: params.page as unknown as number,
        },
      },
      cache: "no-store",
    });
  } catch (error) {
    logDegraded("unavailable", causeOf(error), endpoint);
    return { kind: "unavailable" };
  }

  if (products.response.ok) {
    if (!isProductPage(products.data)) {
      logDegraded("unavailable", "body", endpoint);
      return { kind: "unavailable" };
    }
    const { offers, complete } = await loadOffers(client, products.data.items);
    return { kind: "ok", products: products.data, offers, offersFailed: !complete };
  }
  const status = products.response.status;
  if (status === 400) {
    return { kind: "invalid-filter" };
  }
  if (status === 404) {
    return { kind: "unknown-category" };
  }
  if (isTransient(status)) {
    logDegraded("unavailable", `status_${status}`, endpoint);
    return { kind: "unavailable" };
  }
  throw new Error(`GET /api/v1/products failed with status ${status}.`);
}

const loadCatalogByKey = cache((key: string) => (isCachedListingRender() ? loadCatalogCached(key) : loadCatalog(JSON.parse(key) as ApiListQuery)));

/**
 * The list of a cached listing route in the `use cache` cache of the replica. A list without its products or offers is
 * thrown, so neither this cache nor the page keeps it (docs/features/frontend-cache/spec.md, F12).
 */
async function loadCatalogCached(key: string): Promise<CatalogResult> {
  "use cache";
  cacheLife(LISTING_LIFE);
  const result = await loadCatalog(JSON.parse(key) as ApiListQuery);
  if (result.kind === "unavailable" || (result.kind === "ok" && result.offersFailed)) {
    throw new Error(`The listing is not cached when its ${result.kind === "ok" ? "offers" : "products"} are unavailable.`);
  }
  return result;
}

/**
 * `loadCatalog` shared by `generateMetadata` and the page within one request, so entering the page calls the API
 * once per endpoint. `cache` compares arguments by identity, so the query goes in as its JSON (`toApiQuery` always
 * builds the keys in the same order).
 */
export const loadCatalogForRequest = (query: ApiListQuery) => loadCatalogByKey(JSON.stringify(query));

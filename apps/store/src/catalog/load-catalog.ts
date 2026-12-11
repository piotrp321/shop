import { cache } from "react";
import { CATALOG_READ_TIMEOUT_MS, createApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { isProductOffer, isProductPage } from "./listing-contract";
import type { ApiListQuery } from "./listing-query";

type ProductPage = components["schemas"]["ProductPage"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

export type CatalogResult =
  | { kind: "ok"; products: ProductPage; offers: Record<string, ProductOffer> }
  | { kind: "invalid-filter" }
  | { kind: "unknown-category" };

/**
 * A catalog read that cannot be answered now. Thrown, so the page is a 5xx that Varnish never keeps: it serves its
 * stale copy of the page instead, or its 503 page (docs/features/frontend-cache/spec.md).
 */
export class CatalogUnavailableError extends Error {
  override name = "CatalogUnavailableError";
}

/**
 * One line of the server log per failed catalog read (docs/features/overload-protection/spec.md, R5), JSON with a
 * fixed name for the queries of Loki and the alert `CatalogDegraded`, then the read throws. `unavailable` is the list of
 * products, `read_failed` its offers. `cause` is `timeout`, `network`, `body` or `status_<code>`; `endpoint` is the path
 * of the API without the query (the phrase and the filters stay out of the log).
 */
function fail(kind: "unavailable" | "read_failed", cause: string, endpoint: string): never {
  console.warn(JSON.stringify({ event: "catalog_degraded", kind, cause, endpoint }));
  throw new CatalogUnavailableError(`GET ${endpoint} failed (${cause}).`);
}

// A body that is not JSON (e.g. an HTML page of a proxy with 200) fails its parsing with a SyntaxError.
const causeOf = (error: unknown) => (error instanceof SyntaxError ? "body" : error instanceof Error && error.name === "TimeoutError" ? "timeout" : "network");

/**
 * The catalog reads go through Varnish (`API_CATALOG_URL`), never straight to the API: they are public and cached
 * there. The cart, the merge and the login use `API_INTERNAL_URL` (see `src/auth/deps.ts`).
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
 * request. The API answers one offer for every requested product: a failure (status, network, limit of time,
 * unexpected body) or an answer without the offer of a product of the page throws, so a list without prices is never
 * an answer of the page.
 */
async function loadOffers(client: ReturnType<typeof catalogClient>, products: ProductPage["items"]): Promise<Record<string, ProductOffer>> {
  if (products.length === 0) {
    return {};
  }
  const endpoint = "/api/v1/product-offers";
  let answer;
  try {
    answer = await client.GET(endpoint, { params: { query: { productId: products.map((product) => product.id) } } });
  } catch (error) {
    return fail("read_failed", causeOf(error), endpoint);
  }
  const { data, response } = answer;
  if (data === undefined || !Array.isArray(data.items)) {
    return fail("read_failed", data === undefined ? `status_${response.status}` : "body", endpoint);
  }
  const offers = Object.fromEntries(data.items.filter(isProductOffer).map((offer) => [offer.productId, offer]));
  if (!products.every((product) => Object.hasOwn(offers, product.id))) {
    return fail("read_failed", "body", endpoint);
  }
  return offers;
}

/**
 * The offers of products that did not come from the list (the products of a section of the home page), in one request,
 * with the same strictness as the listing: a failed read or a missing offer throws `CatalogUnavailableError`.
 */
export const loadOffersOf = (products: ProductPage["items"]) => loadOffers(catalogClient(), products);

/**
 * Loads one page of products, then the offers of that page. `category` is the id of the category (the page resolved it
 * in the category tree) or, on `/`, the raw `category` parameter; the other parameters are the phrase, the filters and
 * the sort, already in the words of the API (`toApiQuery`). A 400 for the filter becomes `invalid-filter` and a
 * 404 for the product list (the category does not exist) becomes `unknown-category`. Any other answer that is not a
 * product page of the contract (`isProductPage`), and a failed read of the offers, throw `CatalogUnavailableError`
 * (docs/features/overload-protection/spec.md, R3). An empty page is a valid answer.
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
          perPage: params.perPage,
        },
      },
    });
  } catch (error) {
    return fail("unavailable", causeOf(error), endpoint);
  }

  const status = products.response.status;
  if (status === 400) {
    return { kind: "invalid-filter" };
  }
  if (status === 404) {
    return { kind: "unknown-category" };
  }
  if (!products.response.ok) {
    return fail("unavailable", `status_${status}`, endpoint);
  }
  if (!isProductPage(products.data)) {
    return fail("unavailable", "body", endpoint);
  }
  return { kind: "ok", products: products.data, offers: await loadOffers(client, products.data.items) };
}

const loadCatalogByKey = cache((key: string) => loadCatalog(JSON.parse(key) as ApiListQuery));

/**
 * `loadCatalog` shared by `generateMetadata` and the page within one request, so entering the page calls the API
 * once per endpoint. `cache` compares arguments by identity, so the query goes in as its JSON (`toApiQuery` always
 * builds the keys in the same order).
 */
export const loadCatalogForRequest = (query: ApiListQuery) => loadCatalogByKey(JSON.stringify(query));

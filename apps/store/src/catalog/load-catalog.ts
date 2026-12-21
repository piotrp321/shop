import { cache } from "react";
import { createCatalogClient } from "@/api/client";
import type { components } from "@/api/schema";
import { type CountedProductPage, isProductFacets, isProductOffer, isProductPage, isUncountedProductPage, isSearchSuggestions, isSimilarProducts } from "./listing-contract";
import type { ApiListQuery } from "./listing-query";

type ProductPage = components["schemas"]["ProductPage"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];
type ProductFacets = components["schemas"]["ProductFacets"];
type SearchSuggestions = components["schemas"]["SearchSuggestions"];

export type CatalogResult =
  | { kind: "ok"; products: CountedProductPage; offers: Record<string, ProductOffer> }
  | { kind: "invalid-filter" }
  | { kind: "unknown-category" };

/** The answer of the list read without the count (`loadUncountedCatalog`): the page has no totals. */
export type UncountedCatalogResult = Exclude<CatalogResult, { kind: "ok" }> | { kind: "ok"; products: ProductPage; offers: Record<string, ProductOffer> };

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
 * products and their facets, `read_failed` the offers (also of the similar products). `cause` is `timeout`, `network`, `body` or `status_<code>`; `endpoint` is the path
 * of the API without the query (the phrase and the filters stay out of the log).
 */
export function fail(kind: "unavailable" | "read_failed", cause: string, endpoint: string): never {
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
  return createCatalogClient(baseUrl);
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
export const loadCatalog = (params: ApiListQuery) => readCatalog(params, false) as Promise<CatalogResult>;

/**
 * `loadCatalog` without the count (`count=false`): the totals of the page are `null`, and the listing takes them from
 * its facets (`loadListingForRequest`), which count the same products in the same request they are read in anyway.
 */
export const loadUncountedCatalog = (params: ApiListQuery) => readCatalog(params, true);

async function readCatalog(params: ApiListQuery, withoutCount: boolean): Promise<UncountedCatalogResult> {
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
          parameter: params.parameter,
          brand: params.brand,
          priceMin: params.priceMin as unknown as number,
          priceMax: params.priceMax as unknown as number,
          available: params.available,
          sort: params.sort,
          page: params.page as unknown as number,
          perPage: params.perPage,
          count: withoutCount ? false : undefined,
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
  const page: unknown = products.data;
  if (!(withoutCount ? isUncountedProductPage(page) : isProductPage(page))) {
    return fail("unavailable", "body", endpoint);
  }
  return { kind: "ok", products: page as ProductPage, offers: await loadOffers(client, (page as ProductPage).items) };
}

const loadCatalogByKey = cache((key: string) => loadCatalog(JSON.parse(key) as ApiListQuery));

/**
 * `loadCatalog` shared by `generateMetadata` and the page within one request, so entering the page calls the API
 * once per endpoint. `cache` compares arguments by identity, so the query goes in as its JSON (`toApiQuery` always
 * builds the keys in the same order).
 */
export const loadCatalogForRequest = (query: ApiListQuery) => loadCatalogByKey(JSON.stringify(query));

const loadUncountedCatalogByKey = cache((key: string) => loadUncountedCatalog(JSON.parse(key) as ApiListQuery));

/** `loadUncountedCatalog` shared by the parts of one render, as {@link loadCatalogForRequest}. */
export const loadUncountedCatalogForRequest = (query: ApiListQuery) => loadUncountedCatalogByKey(JSON.stringify(query));

/**
 * The query of `GET /api/v1/product-facets`: the conditions of the list without the sort and the page, which play no
 * part in the counts, so every page and sort of one listing shares one request. The keys keep the order of `ApiListQuery`.
 */
export function toFacetsQuery(params: ApiListQuery): ApiListQuery {
  const { category, q, option, parameter, brand, priceMin, priceMax, available } = params;
  const query: ApiListQuery = { category, q, option, parameter, brand, priceMin, priceMax, available };
  return Object.fromEntries(Object.entries(query).filter(([, value]) => value !== undefined)) as ApiListQuery;
}

/**
 * Loads the facets (the counts of the filters) of a listing. The filter judged by the API (400, a category it does not
 * know: 404) is `null`, as the list answers it; any other answer that is not the facets of the contract throws
 * `CatalogUnavailableError`, like the list: a page without its filters is never an answer of the page.
 */
export async function loadFacets(params: ApiListQuery): Promise<ProductFacets | null> {
  const client = catalogClient();
  const endpoint = "/api/v1/product-facets";
  let answer;
  try {
    answer = await client.GET(endpoint, {
      params: {
        query: {
          category: params.category,
          q: params.q,
          option: params.option,
          parameter: params.parameter,
          brand: params.brand,
          priceMin: params.priceMin as unknown as number,
          priceMax: params.priceMax as unknown as number,
          available: params.available,
        },
      },
    });
  } catch (error) {
    return fail("unavailable", causeOf(error), endpoint);
  }
  const status = answer.response.status;
  if (status === 400 || status === 404) {
    return null;
  }
  if (!answer.response.ok) {
    return fail("unavailable", `status_${status}`, endpoint);
  }
  return isProductFacets(answer.data) ? answer.data : fail("unavailable", "body", endpoint);
}

const loadFacetsByKey = cache((key: string) => loadFacets(JSON.parse(key) as ApiListQuery));

/** `loadFacets` shared by `generateMetadata` and the page within one request (one request to the API per entry). */
export const loadFacetsForRequest = (query: ApiListQuery) => loadFacetsByKey(JSON.stringify(toFacetsQuery(query)));

type Similar = { products: ProductPage["items"]; offers: Record<string, ProductOffer> };

/**
 * The similar products of a product (at most 8, with their offers): the list the API gives for `productId` (UUID), then
 * its offers in one request. An empty list is a valid answer (no offers are read). The shelf is optional
 * (docs/features/search-completeness/spec.md, "Sklep"): a failed read of either, already in the log as
 * `catalog_degraded` for the alert, gives no similar products, so the page of the product and its purchase stay; the
 * page without the shelf is then kept by Varnish for its TTL. Any other error (a bug, no configuration) is thrown.
 */
export async function loadSimilar(productId: string): Promise<Similar> {
  try {
    return await readSimilar(productId);
  } catch (error) {
    if (error instanceof CatalogUnavailableError) return { products: [], offers: {} };
    throw error;
  }
}

async function readSimilar(productId: string): Promise<Similar> {
  const client = catalogClient();
  const endpoint = "/api/v1/products/{id}/similar";
  let answer;
  try {
    answer = await client.GET(endpoint, { params: { path: { id: productId } } });
  } catch (error) {
    return fail("unavailable", causeOf(error), endpoint);
  }
  if (!answer.response.ok) {
    return fail("unavailable", `status_${answer.response.status}`, endpoint);
  }
  if (!isSimilarProducts(answer.data)) {
    return fail("unavailable", "body", endpoint);
  }
  const products = answer.data.items;
  return { products, offers: await loadOffers(client, products) };
}

const loadSimilarById = cache((productId: string) => loadSimilar(productId));

/** `loadSimilar` shared by the parts of one render of the product page. */
export const loadSimilarForRequest = (productId: string) => loadSimilarById(productId);

/**
 * The suggestions for a phrase of the search box (`GET /api/v1/search-suggestions`, through Varnish). A phrase the API
 * refuses (400) is `null`; any other answer that is not the suggestions of the contract throws, and the route turns it
 * into a 503 the box shows as an error. Not a page read, so it is not memoised per request.
 */
export async function readSearchSuggestions(phrase: string): Promise<SearchSuggestions | null> {
  const client = catalogClient();
  const endpoint = "/api/v1/search-suggestions";
  let answer;
  try {
    answer = await client.GET(endpoint, { params: { query: { q: phrase } } });
  } catch (error) {
    return fail("unavailable", causeOf(error), endpoint);
  }
  if (answer.response.status === 400) {
    return null;
  }
  if (!answer.response.ok) {
    return fail("unavailable", `status_${answer.response.status}`, endpoint);
  }
  return isSearchSuggestions(answer.data) ? answer.data : fail("unavailable", "body", endpoint);
}

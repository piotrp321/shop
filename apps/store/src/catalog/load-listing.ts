import type { components } from "@/api/schema";
import { CatalogUnavailableError, type CatalogResult, loadFacetsForRequest, loadUncountedCatalogForRequest } from "./load-catalog";
import type { ApiListQuery } from "./listing-query";

type ProductFacets = components["schemas"]["ProductFacets"];

/** The page of a listing with the counts of its filters: `CatalogResult`, whose `ok` carries `facets` too. */
export type ListingResult = Exclude<CatalogResult, { kind: "ok" }> | (Extract<CatalogResult, { kind: "ok" }> & { facets: ProductFacets });

/**
 * One listing entry: the page of products (with its offers) and the facets, read in parallel, each from its own cached
 * loader, so entering the page makes one request per endpoint. Both reads are strict (a failure throws). The page is
 * read without the count: the facets count the same products (the same conditions), so the total and the number of
 * pages come from them, and Elasticsearch counts a listing once. The filter the API refuses or the category it does
 * not know answers the same on both reads; a list that is fine while the facets say otherwise (the data changed
 * between the two reads) is no page to keep, so it throws like any other failed read.
 */
export async function loadListingForRequest(query: ApiListQuery): Promise<ListingResult> {
  const [catalog, facets] = await Promise.all([loadUncountedCatalogForRequest(query), loadFacetsForRequest(query)]);
  if (catalog.kind !== "ok") return catalog;
  if (facets === null) throw new CatalogUnavailableError("GET /api/v1/product-facets refused a filter the list accepted.");
  // The pages are those of the results the search can reach (`reachable`), as the API counts them for a list.
  const pageCount = Math.ceil(facets.reachable / catalog.products.perPage);
  return { ...catalog, products: { ...catalog.products, total: facets.total, pageCount }, facets };
}

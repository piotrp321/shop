import type { SearchParams } from "./listing-query";

/**
 * The HTML cache of the listings `/` and `/szukaj`: a page that reads its parameters renders on every
 * request, so the proxy (`proxy.ts`) rewrites a listing to the internal route `/listing-cache/<query>[/szukaj]`, whose one
 * path segment holds every parameter of the address. That route is ISR like the product page: its HTML and RSC are kept
 * in the shared cache in the cache Redis (`cache-handler.mjs`) under the path, so the key of an entry is the listing
 * and all of its parameters. Spec: docs/features/search/spec.md, "Cache HTML listingów".
 */
export const LISTING_CACHE_PREFIX = "/listing-cache";

/**
 * The `revalidate` of the internal routes (a literal in each, as Next.js reads it from the source; a test keeps them
 * equal). The handler removes an entry at 1.5 × revalidate and serves a stale one, while it renders again, until then:
 * the HTML of a listing is at most 6 s old, which leaves the rest of W16 (a change of a price or a stock visible in p95
 * 10 s) to the events and the purge of Varnish before it.
 */
export const LISTING_HTML_REVALIDATE_SECONDS = 4;

/** The parameter of the client router's requests: it differs per request and the page never reads it. */
const RSC_PARAM = "_rsc";

/**
 * The parameters of a listing (`readListingState`). An address with any other one (`utm_*`, `gclid`, `fbclid`, a random
 * one) renders on the request as before and is not cached: each such address would be an entry of its own in the cache
 * Redis, pushing out the product pages, and a field more in its tags hash. So does the old `/?category=<id>`, a redirect:
 * Next.js sends the `Location` of a redirect rendered for an ISR entry twice.
 */
const LISTING_PARAMS = new Set(["o", "sort", "cena-od", "cena-do", "dostepne", "page", "q", "kategoria"]);

/**
 * The internal path of a listing address, or `null` for any other address and for a listing with a parameter it does
 * not read. Every parameter but `_rsc` goes in, sorted
 * by name (the order of the values of a repeated parameter stays), so the same listing gets the same entry whatever
 * the order of its parameters, and two addresses that may render differently never share one.
 */
export function listingCachePath(pathname: string, searchParams: URLSearchParams): string | null {
  // `/c/<path>` is not cached: an old address of a renamed category is a redirect, whose `Location` Next.js sends twice
  // when it renders one for an ISR entry.
  const isListing = pathname === "/" || pathname === "/szukaj";
  if (!isListing) return null;
  const params = [...searchParams].filter(([name]) => name !== RSC_PARAM);
  if (params.some(([name]) => !LISTING_PARAMS.has(name))) return null;
  const entries = params.sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
  // `q` keeps the segment from being empty for an address without parameters.
  const segment = `q${Buffer.from(new URLSearchParams(entries).toString()).toString("base64url")}`;
  return `${LISTING_CACHE_PREFIX}/${segment}${pathname === "/" ? "" : pathname}`;
}

/** The parameters of the address back from the `[query]` segment, in the shape of Next.js `searchParams`. */
export function readListingCacheQuery(segment: string): SearchParams {
  const query: Record<string, string | string[]> = {};
  for (const [name, value] of new URLSearchParams(Buffer.from(segment.slice(1), "base64url").toString())) {
    const present = query[name];
    query[name] = present === undefined ? value : Array.isArray(present) ? [...present, value] : [present, value];
  }
  return query;
}

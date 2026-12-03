import type { SearchParams } from "./listing-query";

/**
 * The HTML cache of the listings (`/`, `/c/<path>`, `/szukaj`): a page that reads its parameters renders on every
 * request, so the proxy (`proxy.ts`) rewrites a listing to the internal route `/listing-cache/<query>/...`, whose one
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
 * The internal path of a listing address, or `null` for any other address. Every parameter but `_rsc` goes in, sorted
 * by name (the order of the values of a repeated parameter stays), so the same listing gets the same entry whatever
 * the order of its parameters, and two addresses that may render differently never share one.
 */
export function listingCachePath(pathname: string, searchParams: URLSearchParams): string | null {
  const isListing = pathname === "/" || pathname === "/szukaj" || /^\/c\/[^/]+(\/[^/]+)*$/.test(pathname);
  if (!isListing) return null;
  const entries = [...searchParams].filter(([name]) => name !== RSC_PARAM).sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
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

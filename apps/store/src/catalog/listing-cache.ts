import { CATALOG_READ_TIMEOUT_MS, createApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import type { SearchParams } from "./listing-query";

type CategoryNode = components["schemas"]["CategoryNode"];

/**
 * The HTML cache of the listings `/`, `/szukaj` and `/c/<path>`: a page that reads its parameters renders on every
 * request, so the proxy (`proxy.ts`) rewrites a listing to the internal route `/listing-cache/<query>[/szukaj|/c/<path>]`,
 * whose `<query>` segment holds every parameter of the address. That route is ISR like the product page: its HTML and RSC are kept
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
 * The parameters a listing reads (`readListingState`): `/` and `/c/<path>` read the list ones, `/szukaj` also the phrase
 * and its category. An address with any other one (`utm_*`, `gclid`, `fbclid`, a random one, or `q` on a list, which it
 * ignores) renders on the request as before and is not cached: each such address would be an entry of its own in the
 * cache Redis, pushing out the product pages, and a field more in its tags hash. So does the old `/?category=<id>`, a
 * redirect: Next.js sends the `Location` of a redirect rendered for an ISR entry twice.
 */
const LIST_PARAMS = new Set(["o", "sort", "cena-od", "cena-do", "dostepne", "page"]);
const SEARCH_PARAMS = new Set([...LIST_PARAMS, "q", "kategoria"]);

/**
 * The internal path of a listing address, or `null` for any other address and for a listing with a parameter it does
 * not read. Every parameter but `_rsc` goes in, sorted
 * by name (the order of the values of a repeated parameter stays), so the same listing gets the same entry whatever
 * the order of its parameters, and two addresses that may render differently never share one.
 */
export function listingCachePath(pathname: string, searchParams: URLSearchParams): string | null {
  const isListing = pathname === "/" || pathname === "/szukaj" || categorySlugs(pathname) !== null;
  if (!isListing) return null;
  const params = [...searchParams].filter(([name]) => name !== RSC_PARAM);
  const read = pathname === "/szukaj" ? SEARCH_PARAMS : LIST_PARAMS;
  if (params.some(([name]) => !read.has(name))) return null;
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

/** The slugs of a category address `/c/<slug>[/<slug>…]`, or `null` for any other address. */
export function categorySlugs(pathname: string): string[] | null {
  if (!pathname.startsWith("/c/")) return null;
  const slugs = pathname.slice(3).split("/");
  return slugs.some((slug) => slug === "") ? null : slugs;
}

/** The slug paths (`bieganie/buty`) of every category of the tree, the way `resolveCategoryPath` walks it, with their ids. */
function categoryPaths(categories: CategoryNode[], parent = "", into = new Map<string, string>()): Map<string, string> {
  for (const category of categories) {
    const path = parent === "" ? category.slug : `${parent}/${category.slug}`;
    into.set(path, category.id);
    categoryPaths(category.children, path, into);
  }
  return into;
}

/** The paths of the last read, and the read that replaces them once it ends. */
let currentPaths: { readAt: number; paths: Map<string, string> | null } | null = null;
let pendingRead: Promise<Map<string, string> | null> | null = null;

/**
 * Whether a category address leads to a category of the current tree, so its listing may go to the HTML cache. An old
 * address of a renamed category is a redirect, and Next.js sends the `Location` of a redirect rendered for an ISR entry
 * twice (vercel/next.js#95913): such an address, like an unknown one, renders on the request. The proxy asks this for
 * every category address, so the process keeps the paths of the tree for the lifetime of a listing entry: a renamed
 * category reaches the redirect within that time (plus the read of the next tree), and before it the cached route
 * refuses the old path (`app/listing-cache/[query]/c/[...path]`). The tree is read through Varnish, outside the Next.js
 * data cache. Only the first request waits for a read: later ones answer from the last paths while the next read runs,
 * so a slow API does not hold the cached listings. A failed read is `false` for the same time, so the address renders
 * on the request as before.
 */
export async function isCurrentCategoryAddress(pathname: string, now = Date.now()): Promise<boolean> {
  return (await currentCategoryId(pathname, now)) !== null;
}

/**
 * The id of the category of a current category address, or `null` like `isCurrentCategoryAddress`: the proxy sends it
 * to Varnish as the tag of the listing's HTML (docs/features/frontend-cache/spec.md, F5).
 */
export async function currentCategoryId(pathname: string, now = Date.now()): Promise<string | null> {
  const slugs = categorySlugs(pathname);
  if (slugs === null) return null;
  if (pendingRead === null && (currentPaths === null || now - currentPaths.readAt >= LISTING_HTML_REVALIDATE_SECONDS * 1000)) {
    const read = readCategoryPaths();
    pendingRead = read;
    void read.then((paths) => {
      currentPaths = { readAt: now, paths };
      pendingRead = null;
    });
  }
  const paths = currentPaths === null ? await pendingRead : currentPaths.paths;
  return paths?.get(slugs.join("/")) ?? null;
}

async function readCategoryPaths(): Promise<Map<string, string> | null> {
  try {
    const baseUrl = process.env.API_CATALOG_URL;
    if (!baseUrl) throw new Error("API_CATALOG_URL is not set.");
    const { data, response } = await createApiClient({ baseUrl, timeoutMs: CATALOG_READ_TIMEOUT_MS }).GET("/api/v1/categories", { cache: "no-store" });
    if (!Array.isArray(data)) throw new Error(`GET /api/v1/categories answered ${response.status} without a tree.`);
    return categoryPaths(data);
  } catch (error) {
    console.error(`The category tree for the HTML cache could not be read (${error instanceof Error ? error.message : "unknown error"}), category listings render on the request.`);
    return null;
  }
}

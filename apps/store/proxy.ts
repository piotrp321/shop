import { type NextRequest, NextResponse } from "next/server";
import { isCurrentCategoryAddress, LISTING_CACHE_PREFIX, listingCachePath } from "@/catalog/listing-cache";

/**
 * Rewrites a listing to its entry of the HTML cache (`src/catalog/listing-cache.ts`). The internal route asked for
 * directly goes to `/listing-cache`, which no page has (404), so it is never a second address of a listing. A category
 * address goes to the cache only when it leads to a category of the current tree: an old one is a redirect and an
 * unknown one a 404, both rendered on the request (`isCurrentCategoryAddress`).
 */
export async function proxy(request: NextRequest) {
  const url = request.nextUrl.clone();
  const internal = url.pathname === LISTING_CACHE_PREFIX || url.pathname.startsWith(`${LISTING_CACHE_PREFIX}/`);
  const target = internal ? LISTING_CACHE_PREFIX : listingCachePath(url.pathname, url.searchParams);
  if (target === null) return NextResponse.next();
  if (!internal && url.pathname.startsWith("/c/") && !(await isCurrentCategoryAddress(url.pathname))) return NextResponse.next();
  const rsc = url.searchParams.get("_rsc");
  url.pathname = target;
  url.search = rsc === null ? "" : `?_rsc=${encodeURIComponent(rsc)}`;
  return NextResponse.rewrite(url);
}

export const config = {
  matcher: ["/", "/szukaj", "/c/:path+", "/listing-cache/:path*"],
};

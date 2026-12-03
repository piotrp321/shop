import { type NextRequest, NextResponse } from "next/server";
import { LISTING_CACHE_PREFIX, listingCachePath } from "@/catalog/listing-cache";

/**
 * Rewrites a listing to its entry of the HTML cache (`src/catalog/listing-cache.ts`). The internal route asked for
 * directly goes to `/listing-cache`, which no page has (404), so it is never a second address of a listing.
 */
export function proxy(request: NextRequest) {
  const url = request.nextUrl.clone();
  const target = url.pathname === LISTING_CACHE_PREFIX || url.pathname.startsWith(`${LISTING_CACHE_PREFIX}/`) ? LISTING_CACHE_PREFIX : listingCachePath(url.pathname, url.searchParams);
  if (target === null) return NextResponse.next();
  const rsc = url.searchParams.get("_rsc");
  url.pathname = target;
  url.search = rsc === null ? "" : `?_rsc=${encodeURIComponent(rsc)}`;
  return NextResponse.rewrite(url);
}

export const config = {
  matcher: ["/", "/c/:path*", "/szukaj", "/listing-cache/:path*"],
};

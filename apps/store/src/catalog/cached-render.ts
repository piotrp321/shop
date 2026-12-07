import { cache } from "react";

/**
 * Whether this render is the one of an internal listing route kept in the HTML caches (`app/listing-cache/`). There a
 * listing without its products (`CatalogUnavailable`) or without its offers throws instead of rendering, so that
 * neither the ISR cache nor Varnish keeps it (docs/features/frontend-cache/spec.md, F12): Varnish keeps a listing up to
 * 24 h. Per request (`React.cache`).
 */
const flag = cache(() => ({ cached: false }));

export function markCachedListingRender(): void {
  flag().cached = true;
}

export function isCachedListingRender(): boolean {
  return flag().cached;
}

export function refuseDegradedCachedListing(reason: string): void {
  if (flag().cached) throw new Error(`The listing is not cached when ${reason}.`);
}

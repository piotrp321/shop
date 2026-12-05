declare const nextCacheTagBrand: unique symbol;

/**
 * A tag of the Next.js cache (`next: { tags }` of a read, `/api/revalidate`). Its values come from this module only, so
 * every tag of a read is a name the API revalidates. A product tag carries the id or the slug of the product: nothing
 * in the store revalidates through `revalidateTag` of `next/cache` (ESLint), which would keep each such tag in the
 * memory of the process until a restart; the shared cache keeps a revalidated tag only for the life of an entry
 * (`cache-handler.mjs`).
 */
export type NextCacheTag = string & { readonly [nextCacheTagBrand]: true };

export const CATALOG_TAG = "catalog" as NextCacheTag;

/**
 * The tag of the Next.js cache for a tag of the API's dictionary (`CacheTags`, the `xkey` of Varnish), the same name:
 * `catalog`, `product-<id>` or `product-slug-<slug>`, so a change of a product revalidates the entries of that product
 * only.
 */
export function nextCacheTagOf(apiTag: string): NextCacheTag {
  return apiTag as NextCacheTag;
}

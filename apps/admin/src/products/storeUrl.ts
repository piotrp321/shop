/**
 * The address of the store page of a product: `/p{publicId}-{slug}`. The API computes the slug from the current name and
 * the store redirects any other slug to the canonical one, so the panel only joins what the API sent.
 */
export function productStoreUrl(storeUrl: string, product: { publicId: number; slug: string }): string {
  return `${storeUrl}/p${product.publicId}-${encodeURIComponent(product.slug)}`;
}

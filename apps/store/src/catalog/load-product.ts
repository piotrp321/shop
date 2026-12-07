import { cacheLife, cacheTag } from "next/cache";
import { cache } from "react";
import { CATALOG_READ_TIMEOUT_MS, createApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { CATALOG_LIFE } from "./cache-life";
import { CATALOG_TAG, type NextCacheTag, nextCacheTagOf } from "./isr-tags";

type ProductDetails = components["schemas"]["ProductDetails"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

export type ProductResult = { kind: "ok"; details: ProductDetails; offer: ProductOffer } | { kind: "not-found" };

/**
 * The format of a product slug (`Slug` in the API): lower-case letters and digits in groups joined by single dashes,
 * at most 200 characters. `/api/revalidate` accepts `product-slug-<slug>` in this format only.
 */
const PRODUCT_SLUG = /^[a-z0-9]+(-[a-z0-9]+)*$/;
const PRODUCT_SLUG_MAX_LENGTH = 200;

export function isProductSlug(value: string): boolean {
  return value.length <= PRODUCT_SLUG_MAX_LENGTH && PRODUCT_SLUG.test(value);
}

/**
 * The reads of the product page go through Varnish (`API_CATALOG_URL`) like the other catalog reads. The tags are the
 * Next.js tags (`isr-tags.ts`) of the names the API puts in `xkey` (`catalog`, the bucket of `product-slug-<slug>`,
 * the bucket of `product-<id>`): `/api/revalidate` turns the names that purge Varnish into the same tags.
 */
function catalogClient(tags: NextCacheTag[]) {
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    throw new Error("API_CATALOG_URL is not set.");
  }
  return createApiClient({ baseUrl, tags, timeoutMs: CATALOG_READ_TIMEOUT_MS });
}

const isList = (value: unknown) => Array.isArray(value);

const isText = (value: unknown) => typeof value === "string";

function isParameter(value: unknown): boolean {
  return typeof value === "object" && value !== null && isText((value as ProductDetails["parameters"][number]).name) && isText((value as ProductDetails["parameters"][number]).value);
}

function isVariant(value: unknown): boolean {
  const variant = value as ProductDetails["variants"][number] | null;
  return typeof variant === "object" && variant !== null && isText(variant.sku) && isText(variant.ean) && isText(variant.gtin);
}

function isDetails(value: ProductDetails | undefined): value is ProductDetails {
  return (
    typeof value === "object" &&
    value !== null &&
    typeof value.id === "string" &&
    typeof value.slug === "string" &&
    typeof value.name === "string" &&
    typeof value.shortDescription === "string" &&
    isText(value.brand) &&
    isText(value.description) &&
    Array.isArray(value.parameters) &&
    value.parameters.every(isParameter) &&
    isList(value.breadcrumb) &&
    isList(value.images) &&
    isList(value.variantAxes) &&
    Array.isArray(value.variants) &&
    value.variants.every(isVariant)
  );
}

/**
 * The details of the product by its slug, then its offer (price, level, variants). A slug outside the format of a
 * product slug is `not-found` without a call to the API (no product can have it); a 404 for the slug is `not-found`
 * too.
 * The read of the details carries the tag of the bucket of the slug, so the publication of a product revalidates the
 * 404 page of its slug.
 * Any other failure (status, network, an unexpected body) of the details or of the offer is thrown, so the page is an
 * error page that the ISR cache does not keep, not a page without a price.
 */
export async function loadProduct(slug: string): Promise<ProductResult> {
  if (!isProductSlug(slug)) {
    return { kind: "not-found" };
  }
  const detailsResponse = await catalogClient([CATALOG_TAG, nextCacheTagOf(`product-slug-${slug}`)]).GET("/api/v1/products/{slug}", { params: { path: { slug } } });
  if (detailsResponse.response.status === 404) {
    return { kind: "not-found" };
  }
  if (detailsResponse.data === undefined) {
    throw new Error(`GET /api/v1/products/{slug} failed with status ${detailsResponse.response.status}.`);
  }
  const details = detailsResponse.data;
  if (!isDetails(details)) {
    throw new Error("GET /api/v1/products/{slug} returned an unexpected body.");
  }

  const offerResponse = await catalogClient([CATALOG_TAG, nextCacheTagOf(`product-${details.id.toLowerCase()}`)]).GET("/api/v1/product-offers", {
    params: { query: { productId: [details.id] } },
  });
  if (offerResponse.data === undefined) {
    throw new Error(`GET /api/v1/product-offers failed with status ${offerResponse.response.status}.`);
  }
  const offer = Array.isArray(offerResponse.data.items) ? offerResponse.data.items.find((item) => item.productId === details.id) : undefined;
  if (offer === undefined || !isList(offer.variants)) {
    throw new Error("GET /api/v1/product-offers returned an unexpected body.");
  }
  return { kind: "ok", details, offer };
}

/** `loadProduct` shared by `generateMetadata` and the page within one request: the product is read once. */
export const loadProductForRequest = cache((slug: string) => loadProductCached(slug));

/** `loadProduct` in the `use cache` cache of the replica, tagged with the names `/api/revalidate` takes. A failure is thrown, so it is not kept. */
async function loadProductCached(slug: string): Promise<ProductResult> {
  "use cache";
  cacheLife(CATALOG_LIFE);
  const result = await loadProduct(slug);
  cacheTag(CATALOG_TAG, nextCacheTagOf(`product-slug-${slug}`), ...(result.kind === "ok" ? [nextCacheTagOf(`product-${result.details.id.toLowerCase()}`)] : []));
  return result;
}

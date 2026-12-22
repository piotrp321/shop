import { cache } from "react";
import { createCatalogClient } from "@/api/client";
import type { components } from "@/api/schema";

type ProductDetails = components["schemas"]["ProductDetails"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];
type ProductReviews = components["schemas"]["ProductReviews"];

export type ProductResult = { kind: "ok"; details: ProductDetails; offer: ProductOffer; reviews: ProductReviews } | { kind: "not-found" };

/** The reads of the product page go through Varnish (`API_CATALOG_URL`) like the other catalog reads. */
function catalogClient() {
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    throw new Error("API_CATALOG_URL is not set.");
  }
  return createCatalogClient(baseUrl);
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
    Number.isSafeInteger(value.publicId) &&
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

function isOffer(value: ProductOffer | undefined, productId: string): value is ProductOffer {
  return typeof value === "object" && value !== null && value.productId === productId && isList(value.variants);
}

function isReviews(value: ProductReviews | undefined): value is ProductReviews {
  const summary = value?.summary;
  return (
    typeof value === "object" &&
    value !== null &&
    Array.isArray(value.items) &&
    typeof summary === "object" &&
    summary !== null &&
    Number.isSafeInteger(summary.count) &&
    (summary.average === null || typeof summary.average === "number") &&
    Array.isArray(summary.stars) &&
    (value.nextPage === null || Number.isSafeInteger(value.nextPage))
  );
}

/**
 * The page of the published product with the public id (digits of the address, `parseProductSegment`) in one read:
 * its details, its offer (price, level, variants) and its reviews (the summary of the ratings, the first page). A 404
 * (no such published product, an id out of range) is `not-found`. Any other failure (status, network, an unexpected
 * body) is thrown, so the page is an error page that Varnish does not keep, not a page without a price or with ratings
 * that are not there.
 */
export async function loadProduct(publicId: string): Promise<ProductResult> {
  const response = await catalogClient().GET("/api/v1/product-views/{publicId}", { params: { path: { publicId } } });
  if (response.response.status === 404) {
    return { kind: "not-found" };
  }
  if (response.data === undefined) {
    throw new Error(`GET /api/v1/product-views/{publicId} failed with status ${response.response.status}.`);
  }
  const { details, offer, reviews } = response.data;
  if (!isDetails(details) || !isOffer(offer, details.id) || !isReviews(reviews)) {
    throw new Error("GET /api/v1/product-views/{publicId} returned an unexpected body.");
  }
  return { kind: "ok", details, offer, reviews };
}

/** `loadProduct` shared by `generateMetadata` and the page within one request: the product is read once. */
export const loadProductForRequest = cache((publicId: string) => loadProduct(publicId));

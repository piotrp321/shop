import { cache } from "react";
import { CATALOG_READ_TIMEOUT_MS, createApiClient } from "@/api/client";
import type { components } from "@/api/schema";

type ProductDetails = components["schemas"]["ProductDetails"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

export type ProductResult = { kind: "ok"; details: ProductDetails; offer: ProductOffer } | { kind: "not-found" };

/** The reads of the product page go through Varnish (`API_CATALOG_URL`) like the other catalog reads. */
function catalogClient() {
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    throw new Error("API_CATALOG_URL is not set.");
  }
  return createApiClient({ baseUrl, timeoutMs: CATALOG_READ_TIMEOUT_MS });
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

/**
 * The details of the published product with the public id (digits of the address, `parseProductSegment`), then its
 * offer (price, level, variants). A 404 (no such published product, an id out of range) is `not-found`.
 * Any other failure (status, network, an unexpected body) of the details or of the offer is thrown, so the page is an
 * error page that Varnish does not keep, not a page without a price.
 */
export async function loadProduct(publicId: string): Promise<ProductResult> {
  const detailsResponse = await catalogClient().GET("/api/v1/products/{publicId}", { params: { path: { publicId } } });
  if (detailsResponse.response.status === 404) {
    return { kind: "not-found" };
  }
  if (detailsResponse.data === undefined) {
    throw new Error(`GET /api/v1/products/{publicId} failed with status ${detailsResponse.response.status}.`);
  }
  const details = detailsResponse.data;
  if (!isDetails(details)) {
    throw new Error("GET /api/v1/products/{publicId} returned an unexpected body.");
  }

  const offerResponse = await catalogClient().GET("/api/v1/product-offers", {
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
export const loadProductForRequest = cache((publicId: string) => loadProduct(publicId));

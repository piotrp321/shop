import { cache } from "react";
import { CATALOG_READ_TIMEOUT_MS, createApiClient } from "@/api/client";
import type { components } from "@/api/schema";

export type HomeContent = components["schemas"]["HomeResponse"];
export type HomeBanner = components["schemas"]["HomeBannerResponse"];
export type HomeSection = components["schemas"]["HomeSectionPublicResponse"];
export type InfoPage = components["schemas"]["PublicPageResponse"];

/** The slugs of the information pages: the routes of the store, so the list lives in code (docs/features/content/spec.md). */
export const INFO_SLUGS = ["kontakt", "dostawa-i-platnosci", "zwroty-i-reklamacje", "regulamin", "o-demo", "polityka-prywatnosci"] as const;
export type InfoSlug = (typeof INFO_SLUGS)[number];

/**
 * The content endpoints are public and never cached by Varnish (its VCL passes them), so every read is the current
 * content; the client is the one of the catalog reads (`API_CATALOG_URL`, the same limit of time).
 */
function contentClient() {
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    throw new Error("API_CATALOG_URL is not set.");
  }
  return createApiClient({ baseUrl, timeoutMs: CATALOG_READ_TIMEOUT_MS });
}

const isArray = (value: unknown): value is unknown[] => Array.isArray(value);

function isHomeContent(body: unknown): body is HomeContent {
  const content = body as Partial<Record<keyof HomeContent, unknown>> | null | undefined;
  return typeof content === "object" && content !== null && isArray(content.banners) && isArray(content.sections) && isArray(content.featuredCategoryIds);
}

function isInfoPage(body: unknown): body is InfoPage {
  const page = body as Partial<Record<keyof InfoPage, unknown>> | null | undefined;
  return (
    typeof page === "object" &&
    page !== null &&
    typeof page.title === "string" &&
    typeof page.lead === "string" &&
    isArray(page.sections) &&
    page.sections.every((section) => typeof (section as { heading?: unknown })?.heading === "string" && typeof (section as { body?: unknown })?.body === "string")
  );
}

/**
 * The banners, the sections and the featured categories of the home page. Strict like the catalog reads: a failed read
 * or a body that is not the contract throws, so the page is a 5xx that Varnish never keeps (it serves its stale copy).
 */
async function loadHomeContent(): Promise<HomeContent> {
  const { data, response } = await contentClient().GET("/api/v1/content/home");
  if (data === undefined) {
    throw new Error(`GET /api/v1/content/home failed with status ${response.status}.`);
  }
  if (!isHomeContent(data)) {
    throw new Error("GET /api/v1/content/home returned an unexpected body.");
  }
  return data;
}

/** `loadHomeContent` shared within one request (one read per endpoint). */
export const loadHomeContentForRequest = cache(() => loadHomeContent());

/** An information page, or `null` when the API has no such page (404). Any other failure throws. */
async function loadInfoPage(slug: InfoSlug): Promise<InfoPage | null> {
  const { data, response } = await contentClient().GET("/api/v1/content/pages/{slug}", { params: { path: { slug } } });
  if (response.status === 404) {
    return null;
  }
  if (data === undefined) {
    throw new Error(`GET /api/v1/content/pages/${slug} failed with status ${response.status}.`);
  }
  if (!isInfoPage(data)) {
    throw new Error(`GET /api/v1/content/pages/${slug} returned an unexpected body.`);
  }
  return data;
}

/** `loadInfoPage` shared by `generateMetadata` and the page within one request. */
export const loadInfoPageForRequest = cache((slug: InfoSlug) => loadInfoPage(slug));

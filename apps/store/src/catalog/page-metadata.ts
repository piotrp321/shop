import type { Metadata } from "next";
import { catalogHref, categoryHref } from "./catalog-href";
import { STORE_NAME } from "@/site";
import type { CatalogResult } from "./load-catalog";

type Listing = Exclude<CatalogResult, { kind: "unknown-category" }>;

const NOINDEX_FOLLOW = { index: false, follow: true } as const;

const pageSuffix = (page: number) => (page > 1 ? ` – strona ${page}` : "");

const describe = (subject: string | undefined) => (subject ? `Produkty z kategorii ${subject} w sklepie ${STORE_NAME}.` : `Wszystkie produkty w sklepie ${STORE_NAME}.`);

/**
 * Title, description, robots and canonical address shared by the listing pages (a page beyond the range is a 404 of
 * the route). An invalid filter is `noindex`. `subject` is the category name, or `undefined` for the whole catalogue. A refined
 * listing (a sort or a filter in the address) is `noindex, follow` and its canonical address is the plain listing, so
 * `canonical` is the address without the page then.
 */
function listingMetadata(catalog: Listing, subject: string | undefined, canonical: string, refined: boolean): Metadata {
  const alternates = { canonical };

  if (catalog.kind === "invalid-filter") {
    return { title: `Nieprawidłowy filtr | ${STORE_NAME}`, alternates, robots: { index: false } };
  }

  const { page } = catalog.products;
  const metadata: Metadata = {
    title: `${subject ?? "Wszystkie produkty"}${pageSuffix(page)} | ${STORE_NAME}`,
    description: describe(subject),
    alternates,
  };
  return refined ? { ...metadata, robots: NOINDEX_FOLLOW } : metadata;
}

/**
 * Metadata of the list of all products: `/` and its pages `/<n>`, each page its own canonical address. `refined`:
 * the address has a sort or a filter (the canonical address is then the plain first page).
 */
export function buildCatalogMetadata(catalog: Listing, page: number | undefined, storeUrl: string, refined = false): Metadata {
  return listingMetadata(catalog, undefined, new URL(catalogHref({ page: refined ? undefined : page }), storeUrl).toString(), refined);
}

/**
 * Metadata of a category page `/<path>` and its pages `/<path>/<n>`: the title is the category name, the canonical
 * address is the page itself, so extra parameters do not create new addresses. `refined`: the address has a sort or a
 * filter.
 */
export function buildCategoryMetadata(catalog: Listing, category: { name: string; path: string }, page: number | undefined, storeUrl: string, refined = false): Metadata {
  return listingMetadata(catalog, category.name, new URL(categoryHref(category.path, refined ? undefined : page), storeUrl).toString(), refined);
}

/**
 * Metadata of a search (`/szukaj/<phrase>`, its pages and `/szukaj` without a phrase): always `noindex, follow` and no canonical address (the page is not a place for crawlers to
 * stay; the listings it leads to are). `phrase` is the searched phrase; a too short one is not searched.
 */
export function buildSearchMetadata(result: Listing | { kind: "short-phrase" }, phrase: string | undefined): Metadata {
  if (result.kind === "invalid-filter") {
    return { title: `Nieprawidłowy filtr | ${STORE_NAME}`, robots: { index: false } };
  }
  if (result.kind === "short-phrase" || phrase === undefined) {
    return { title: `Wyszukiwanie | ${STORE_NAME}`, robots: NOINDEX_FOLLOW };
  }
  const page = result.kind === "ok" ? result.products.page : 1;
  return {
    title: `Wyniki dla „${phrase}”${pageSuffix(page)} | ${STORE_NAME}`,
    description: `Wyniki wyszukiwania w sklepie ${STORE_NAME}.`,
    robots: NOINDEX_FOLLOW,
  };
}

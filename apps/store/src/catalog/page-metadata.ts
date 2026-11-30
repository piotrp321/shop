import type { Metadata } from "next";
import { catalogHref, categoryHref } from "./catalog-href";
import { STORE_NAME } from "@/site";
import type { CatalogResult } from "./load-catalog";

type Listing = Exclude<CatalogResult, { kind: "unknown-category" }>;

/** The page number from the URL when it is a whole number above 1; anything else leaves it out of the address. */
function pageAfterFirst(raw: string | undefined): number | undefined {
  if (!raw || !/^\d+$/.test(raw)) return undefined;
  const page = Number(raw);
  return Number.isSafeInteger(page) && page > 1 ? page : undefined;
}

const NOINDEX_FOLLOW = { index: false, follow: true } as const;

const pageSuffix = (page: number) => (page > 1 ? ` – strona ${page}` : "");

const describe = (subject: string | undefined) => (subject ? `Produkty z kategorii ${subject} w sklepie ${STORE_NAME}.` : `Wszystkie produkty w sklepie ${STORE_NAME}.`);

/**
 * Title, description, robots and canonical address shared by the listing pages. An invalid filter and an empty page
 * beyond the range are `noindex`. `subject` is the category name, or `undefined` for the whole catalogue. A refined
 * listing (a sort or a filter in the address) is `noindex, follow` and its canonical address is the plain listing, so
 * `canonical` is the address without the page then.
 */
function listingMetadata(catalog: Listing, subject: string | undefined, canonical: string, refined: boolean, requestedPage: number | undefined): Metadata {
  const alternates = { canonical };

  if (catalog.kind === "invalid-filter") {
    return { title: `Nieprawidłowy filtr | ${STORE_NAME}`, alternates, robots: { index: false } };
  }

  if (catalog.kind === "unavailable") {
    // The page of the listing that cannot load its products now (R3 of overload-protection): its own title and address,
    // indexed like the listing, so a crawler that meets it keeps the page.
    const metadata = { title: `${subject ?? "Wszystkie produkty"}${pageSuffix(requestedPage ?? 1)} | ${STORE_NAME}`, description: describe(subject), alternates };
    return refined ? { ...metadata, robots: NOINDEX_FOLLOW } : metadata;
  }

  const { page, items } = catalog.products;
  const metadata: Metadata = {
    title: `${subject ?? "Wszystkie produkty"}${pageSuffix(page)} | ${STORE_NAME}`,
    description: describe(subject),
    alternates,
  };
  if (refined) return { ...metadata, robots: NOINDEX_FOLLOW };
  return page > 1 && items.length === 0 ? { ...metadata, robots: { index: false } } : metadata;
}

/**
 * Metadata of `/` (all products). `query` holds the first value of each parameter, like the page itself. The
 * canonical address carries only `page` (not `page=1` or extra parameters); the one exception is an invalid filter,
 * whose canonical address keeps the `category` value that was rejected. `refined`: the address has a sort or a filter.
 */
export function buildCatalogMetadata(catalog: Listing, query: { category?: string; page?: string; refined?: boolean }, storeUrl: string): Metadata {
  const refined = query.refined === true;
  const page = refined ? undefined : pageAfterFirst(query.page);
  const rejected = catalog.kind === "invalid-filter" && query.category ? `/?${new URLSearchParams({ category: query.category, ...(page ? { page: String(page) } : {}) })}` : null;
  return listingMetadata(catalog, undefined, new URL(rejected ?? catalogHref({ page }), storeUrl).toString(), refined, page);
}

/**
 * Metadata of a category page `/c/<path>`: the title is the category name, the canonical address is the page itself
 * (`?page=n` after page 1), so extra parameters and `page=1` do not create new addresses. `refined`: the address has a
 * sort or a filter.
 */
export function buildCategoryMetadata(catalog: Listing, category: { name: string; path: string }, rawPage: string | undefined, storeUrl: string, refined = false): Metadata {
  const page = refined ? undefined : pageAfterFirst(rawPage);
  return listingMetadata(catalog, category.name, new URL(categoryHref(category.path, page), storeUrl).toString(), refined, page);
}

/**
 * Metadata of `/szukaj`: always `noindex, follow` and no canonical address (the page is not a place for crawlers to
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

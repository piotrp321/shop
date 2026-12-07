import type { Metadata } from "next";
import { notFound, permanentRedirect } from "next/navigation";
import { categoryRedirectHref } from "@/catalog/category-redirect";
import { loadCategoryTreeForRequest, loadMenuCategories } from "@/catalog/category-tree";
import { findCategoryPath } from "@/catalog/category-path";
import { CatalogListing } from "@/catalog/CatalogListing";
import { CatalogUnavailable } from "@/catalog/CatalogUnavailable";
import { InvalidFilter } from "@/catalog/InvalidFilter";
import { defaultSort, invalidFilterExit, isRefined, listingHref, type ListingState, readListingState, type SearchParams, toApiQuery } from "@/catalog/listing-query";
import { type CatalogResult, loadCatalogForRequest } from "@/catalog/load-catalog";
import { buildCatalogMetadata } from "@/catalog/page-metadata";
import { serializeJsonLd } from "@/catalog/product-json-ld";
import { HomeIntro } from "@/home/HomeIntro";
import { buildHomeJsonLd } from "@/seo/home-json-ld";
import { readStoreUrl } from "@/seo/store-url";

// Variants D and E (Cache Components): a request-time page, allowed to block (no Suspense fallback).
export const instant = false;

// A repeated parameter (?page=1&page=2) counts as its first value.
const first = (value: string | string[] | undefined) => (Array.isArray(value) ? value[0] : value);

type Home =
  | Exclude<CatalogResult, { kind: "ok" }>
  | { kind: "ok"; listing: Extract<CatalogResult, { kind: "ok" }>; state: ListingState }
  | { kind: "redirect"; path: string };

/**
 * What `/` shows. Without `category` it is the list of all products, narrowed by the sort and the filters of the
 * address (the phrase and `kategoria` belong to `/szukaj` and are ignored). The old address `/?category=<id>` reads the
 * tree and the list together and, when the tree has the category, gives its address `/c/<path>` for a permanent
 * redirect (the sort and the filters go along in the address and are judged there). Otherwise the list answers as
 * before: a rejected value is `invalid-filter`, an unknown category `unknown-category`. A list that is fine for a
 * category the tree does not know (a stale tree) is not a page either.
 */
async function readHome(query: SearchParams): Promise<Home & { state: ListingState }> {
  const state = readListingState(query, "list");
  const category = first(query.category);
  if (category === undefined) {
    const apiQuery = toApiQuery(state);
    if (apiQuery === null) return { kind: "invalid-filter", state };
    const listing = await loadCatalogForRequest(apiQuery);
    return listing.kind === "ok" ? { kind: "ok", listing, state } : { ...listing, state };
  }
  const [tree, listing] = await Promise.all([loadCategoryTreeForRequest(), loadCatalogForRequest({ category, ...(state.page !== undefined ? { page: state.page } : {}) })]);
  const found = findCategoryPath(tree, category).at(-1);
  if (found !== undefined) {
    return { kind: "redirect", path: found.path, state };
  }
  return listing.kind === "ok" ? { kind: "unknown-category", state } : { ...listing, state };
}

/**
 * The default state of the listing, the one that gets the hero and the department tiles: no filter, the default sort
 * (`sort` absent or the one `/` has without it, `nazwa`; a filter form without JavaScript always sends it) and the
 * first page (`page` absent or 1). Parameters that are not the listing's own (`utm_*`, the phrase of the search) do not
 * count, as in `readListingState`. `isRefined` (noindex, canonical) is not used as it is: it counts every `sort`.
 */
function isDefaultState(state: ListingState): boolean {
  const withoutDefaultSort = { ...state, sort: state.sort === defaultSort(state) ? undefined : state.sort };
  return !isRefined(withoutDefaultSort) && (state.page === undefined || state.page === "1");
}

export async function generateMetadata({ searchParams }: PageProps<"/">): Promise<Metadata> {
  const query: SearchParams = await searchParams;
  // Shares the reads with the page through the cached loaders, so the metadata adds no API calls.
  const home = await readHome(query);
  if (home.kind === "unknown-category" || home.kind === "redirect") {
    return {}; // The page answers 404 or redirects.
  }
  return buildCatalogMetadata(home.kind === "ok" ? home.listing : home, { category: first(query.category), page: first(query.page), refined: isRefined(home.state) }, readStoreUrl());
}

export default async function Home({ searchParams }: PageProps<"/">) {
  const query: SearchParams = await searchParams;
  const home = await readHome(query);
  if (home.kind === "unknown-category") {
    notFound();
  }
  if (home.kind === "redirect") {
    permanentRedirect(categoryRedirectHref(home.path, query, ["category"]));
  }
  if (home.kind === "invalid-filter") {
    return <InvalidFilter exit={invalidFilterExit("/", home.state)} />;
  }
  // The tree is the header's (one read per request); a failure gives the hero without a link and no tiles.
  const intro = isDefaultState(home.state) ? <HomeIntro categories={await loadMenuCategories()} /> : undefined;
  if (home.kind === "unavailable") {
    return <CatalogUnavailable title="Wszystkie produkty" retryHref={listingHref("/", home.state, { page: home.state.page })} intro={intro} />;
  }
  // The structured data of the store belongs to the listing the home page shows (with results or an empty one), not to the error pages above.
  const storeUrl = readStoreUrl();
  return (
    <>
      <CatalogListing title="Wszystkie produkty" basePath="/" state={home.state} mode="list" listing={home.listing} intro={intro} />
      {buildHomeJsonLd(storeUrl).map((data) => (
        <script key={data["@type"]} type="application/ld+json" dangerouslySetInnerHTML={{ __html: serializeJsonLd(data) }} />
      ))}
    </>
  );
}

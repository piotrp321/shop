import type { Metadata } from "next";
import type { components } from "@/api/schema";
import { isPastLastPage } from "@/catalog/catalog-href";
import { CatalogListing } from "@/catalog/CatalogListing";
import { InvalidFilter } from "@/catalog/InvalidFilter";
import { defaultSort, invalidFilterExit, isRefined, type ListingState, readListingState, type SearchParams, toApiQuery } from "@/catalog/listing-query";
import { type CatalogResult, loadCatalogForRequest } from "@/catalog/load-catalog";
import { buildCatalogMetadata } from "@/catalog/page-metadata";
import { serializeJsonLd } from "@/catalog/product-json-ld";
import { buildHomeJsonLd } from "@/seo/home-json-ld";
import { readStoreUrl } from "@/seo/store-url";
import { type HomeIntroData, loadHomeIntro } from "./home-data";
import { hasIntro, HomeIntro } from "./HomeIntro";

type CategoryNode = components["schemas"]["CategoryNode"];

/** The list of all products on `/` (`page` absent) or `/<page>`: a listing, an invalid filter, or `null` (404). */
export type Home =
  | { kind: "ok"; listing: Extract<CatalogResult, { kind: "ok" }>; state: ListingState; page: number | undefined }
  | { kind: "invalid-filter"; state: ListingState; page: number | undefined };

/**
 * What `/` and `/<page>` show: the list of all products narrowed by the sort and the filters of the query (`kategoria`
 * belongs to the search and is ignored). A sort or filter the URL does not allow is `invalid-filter` without a call to
 * the API; a page past the last one is `null` (404).
 */
export async function readHome(query: SearchParams, page?: number): Promise<Home | null> {
  const state = readListingState(query, "list", { page });
  const apiQuery = toApiQuery(state);
  if (apiQuery === null) return { kind: "invalid-filter", state, page };
  const listing = await loadCatalogForRequest(apiQuery);
  if (listing.kind !== "ok") return { kind: "invalid-filter", state, page };
  return isPastLastPage(page, listing.products.pageCount) ? null : { kind: "ok", listing, state, page };
}

export function homeMetadata(home: Home): Metadata {
  return buildCatalogMetadata(home.kind === "ok" ? home.listing : home, home.page, readStoreUrl(), isRefined(home.state));
}

/**
 * The default state of the listing, the one that gets the hero, the department tiles and the sections: the first page, no filter and
 * the default sort (`sort` absent or `nazwa`, which a filter form without JavaScript always sends). `isRefined` (noindex,
 * canonical) is not used as it is: it counts every `sort`.
 */
function isDefaultState(state: ListingState): boolean {
  const withoutDefaultSort = { ...state, sort: state.sort === defaultSort(state) ? undefined : state.sort };
  return !isRefined(withoutDefaultSort) && state.page === undefined;
}

/** Whether a query is the default state of `/` that gets the content, decided before the listing is read (so both reads can start together). */
export function isDefaultQuery(query: SearchParams): boolean {
  const state = readListingState(query, "list", {});
  return toApiQuery(state) !== null && isDefaultState(state);
}

/**
 * The content above the listing (the banners, the featured departments, the product sections) in the default state of
 * a listing that has results; `null` in any other state, so those pages do not read the content. A failed read throws.
 */
export async function readHomeIntro(home: Home, tree: CategoryNode[]): Promise<HomeIntroData | null> {
  return home.kind === "ok" && isDefaultState(home.state) ? loadHomeIntro(tree) : null;
}

export function HomeListing({ home, introData }: { home: Home; introData?: HomeIntroData | null }) {
  if (home.kind === "invalid-filter") {
    return <InvalidFilter exit={invalidFilterExit("/", home.state)} />;
  }
  // Without anything to show the listing is the page and keeps its h1.
  const intro = introData != null && hasIntro(introData) ? <HomeIntro {...introData} /> : undefined;
  // The structured data of the store belongs to the listing (with results or an empty one), not to the error page above.
  return (
    <>
      <CatalogListing title="Wszystkie produkty" basePath="/" state={home.state} mode="list" listing={home.listing} intro={intro} />
      {buildHomeJsonLd(readStoreUrl()).map((data) => (
        <script key={data["@type"]} type="application/ld+json" dangerouslySetInnerHTML={{ __html: serializeJsonLd(data) }} />
      ))}
    </>
  );
}

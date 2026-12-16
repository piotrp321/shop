import type { Metadata } from "next";
import { notFound, permanentRedirect } from "next/navigation";
import type { components } from "@/api/schema";
import type { BreadcrumbItem } from "@/catalog/Breadcrumbs";
import { catalogHref, isPastLastPage, searchHref, withQuery } from "@/catalog/catalog-href";
import { resolveCategoryPath } from "@/catalog/category-path";
import { loadCategoryTreeForRequest } from "@/catalog/category-tree";
import { CatalogListing } from "@/catalog/CatalogListing";
import { InvalidFilter } from "@/catalog/InvalidFilter";
import { invalidFilterExit, isShortPhrase, listingHref, type ListingState, readListingState, type SearchParams, toApiQuery } from "@/catalog/listing-query";
import { type ListingResult, loadListingForRequest } from "@/catalog/load-listing";
import { buildSearchMetadata } from "@/catalog/page-metadata";
import { parseSearchPath } from "@/catalog/search-path";
import { ShortPhrase } from "@/catalog/ShortPhrase";

type CategoryNode = components["schemas"]["CategoryNode"];

type Search =
  | { kind: "redirect"; href: string }
  | { kind: "short-phrase"; state: ListingState }
  | { kind: "invalid-filter"; state: ListingState }
  | { kind: "ok"; state: ListingState; listing: Extract<ListingResult, { kind: "ok" }>; chain: CategoryNode[] };

/**
 * What `/szukaj/<phrase>` and its pages show; `null` is a 404 (a path `parseSearchPath` rejects, a page past the last
 * one). A phrase shorter than 2 characters is not searched (no call for products, no tree). `kategoria` is the slug
 * path of a category; it is resolved in the category tree (read once per request, shared with the layout) and the API
 * gets its id. A path the tree does not know, a sort or filter the URL does not allow and a 400 of the API are an
 * `invalid-filter`, and so is a category the API no longer knows (a stale tree). A list that cannot be loaded now
 * throws (`loadCatalog`).
 */
async function read(segment: string, rest: string[] | undefined, query: SearchParams): Promise<Search | null> {
  const path = parseSearchPath(segment, rest);
  if (path.kind === "not-found") return null;
  if (path.kind === "redirect") return { kind: "redirect", href: withQuery(searchHref(path.phrase, path.page), query) };
  const state = readListingState(query, "search", path);
  if (isShortPhrase(state.q)) return path.page === undefined ? { kind: "short-phrase", state } : null;

  let chain: CategoryNode[] = [];
  if (state.category !== undefined) {
    chain = resolveCategoryPath(await loadCategoryTreeForRequest(), state.category.split("/"));
    if (chain.length === 0) return { kind: "invalid-filter", state };
  }
  const apiQuery = toApiQuery(state, chain.at(-1)?.id);
  if (apiQuery === null) return { kind: "invalid-filter", state };

  const listing = await loadListingForRequest(apiQuery);
  if (listing.kind !== "ok") return { kind: "invalid-filter", state };
  return isPastLastPage(path.page, listing.products.pageCount) ? null : { kind: "ok", state, listing, chain };
}

export async function generateMetadata({ params, searchParams }: PageProps<"/szukaj/[phrase]/[[...page]]">): Promise<Metadata> {
  const { phrase, page } = await params;
  // Shares the reads with the page through the cached loaders, so the metadata adds no API calls.
  const search = await read(phrase, page, (await searchParams) as SearchParams);
  if (search === null || search.kind === "redirect") return {}; // The page answers 404 or redirects.
  return buildSearchMetadata(search.kind === "ok" ? search.listing : { kind: search.kind }, search.state.q);
}

/** The path above the results: all products, the search (a link when a category narrows it) and the category chain. */
function crumbsOf(state: ListingState, chain: CategoryNode[]): BreadcrumbItem[] {
  const crumbs: BreadcrumbItem[] = [{ name: "Wszystkie produkty", href: catalogHref() }];
  if (chain.length === 0) return [...crumbs, { name: "Wyniki wyszukiwania" }];
  const base = searchHref(state.q ?? "");
  const phraseOnly: ListingState = { q: state.q, options: [], brands: [], parameters: [] };
  crumbs.push({ name: "Wyniki wyszukiwania", href: base });
  chain.forEach((category, index) => {
    crumbs.push(index === chain.length - 1 ? { name: category.name } : { name: category.name, href: listingHref(base, phraseOnly, { category: category.path }) });
  });
  return crumbs;
}

export default async function SearchPage({ params, searchParams }: PageProps<"/szukaj/[phrase]/[[...page]]">) {
  const { phrase, page } = await params;
  // The tree of the header, read strictly: a page without the menu must fail, not be kept by Varnish.
  const [search] = await Promise.all([read(phrase, page, (await searchParams) as SearchParams), loadCategoryTreeForRequest()]);
  if (search === null) notFound();
  if (search.kind === "redirect") permanentRedirect(search.href);
  if (search.kind === "short-phrase") return <ShortPhrase />;
  const base = searchHref(search.state.q ?? "");
  if (search.kind === "invalid-filter") {
    return <InvalidFilter exit={invalidFilterExit(base, search.state)} />;
  }
  const { state, listing, chain } = search;
  return (
    <CatalogListing
      title={`Wyniki dla „${state.q}”`}
      crumbs={crumbsOf(state, chain)}
      basePath={base}
      state={state}
      mode="search"
      categoryName={chain.at(-1)?.name}
      listing={listing}
    />
  );
}

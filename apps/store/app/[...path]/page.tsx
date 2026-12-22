import type { Metadata } from "next";
import { notFound, permanentRedirect } from "next/navigation";
import type { components } from "@/api/schema";
import { buildBreadcrumbListJsonLd, crumbsOf } from "@/catalog/breadcrumb";
import { categoryHref, isPastLastPage, parseCatalogPath, productHref, withQuery } from "@/catalog/catalog-href";
import { resolveCategoryPath } from "@/catalog/category-path";
import { loadCategoryRedirectForRequest } from "@/catalog/category-redirect";
import { loadCategoryTreeForRequest } from "@/catalog/category-tree";
import { CatalogListing } from "@/catalog/CatalogListing";
import { InvalidFilter } from "@/catalog/InvalidFilter";
import { invalidFilterExit, isRefined, type ListingState, readListingState, type SearchParams, toApiQuery } from "@/catalog/listing-query";
import { loadSimilarForRequest } from "@/catalog/load-catalog";
import { type ListingResult, loadListingForRequest } from "@/catalog/load-listing";
import { loadProductForRequest, type ProductResult } from "@/catalog/load-product";
import { buildCategoryMetadata } from "@/catalog/page-metadata";
import { buildBreadcrumbJsonLd, buildProductJsonLd, serializeJsonLd } from "@/catalog/product-json-ld";
import { buildProductMetadata } from "@/catalog/product-metadata";
import { ProductDetailsView } from "@/catalog/ProductDetailsView";
import { type Home, HomeListing, homeMetadata, readHome } from "@/home/home-listing";
import { readStoreUrl } from "@/seo/store-url";

type CategoryNode = components["schemas"]["CategoryNode"];

type Found =
  | { kind: "redirect"; href: string }
  | { kind: "product"; product: Extract<ProductResult, { kind: "ok" }> }
  | { kind: "home"; home: Home }
  | {
      kind: "category";
      chain: CategoryNode[];
      category: CategoryNode;
      state: ListingState;
      page: number | undefined;
      listing: Exclude<ListingResult, { kind: "unknown-category" }>;
    };

/**
 * What a path of the catalog is (`parseCatalogPath`) and its data; `null` is a 404. A product (`/p<id>-<slug>`) is read
 * by its public id; any other slug than its current one (none included) is redirected to its address. A page of the
 * list of all products (`/<n>`) is the home listing. A category path (with a page, `/<path>/<n>`) is resolved in the
 * category tree (one read per request, shared with the layout) and its list asked for with the sort and the filters of
 * the query. A path that is not in the tree is asked of the API as an old address of a category: it answers with the
 * current path (a redirect with the page and the query) or `null`. A page past the last one is a 404, `/…/1` a redirect
 * to the address without the number. Every redirect keeps the query.
 */
async function read(segments: string[], query: SearchParams): Promise<Found | null> {
  const path = parseCatalogPath(segments);
  if (path.kind === "not-found") return null;
  if (path.kind === "first-page") return { kind: "redirect", href: withQuery(path.path, query) };
  if (path.kind === "product") {
    const product = await loadProductForRequest(path.publicId);
    if (product.kind === "not-found") return null;
    if (path.slug !== product.details.slug) return { kind: "redirect", href: withQuery(productHref(product.details), query) };
    return { kind: "product", product };
  }
  const { slugs, page } = path;
  if (slugs.length === 0) {
    const home = await readHome(query, page);
    return home === null ? null : { kind: "home", home };
  }
  const chain = resolveCategoryPath(await loadCategoryTreeForRequest(), slugs);
  const category = chain.at(-1);
  if (category === undefined) {
    const current = await loadCategoryRedirectForRequest(slugs.join("/"));
    return current === null ? null : { kind: "redirect", href: withQuery(categoryHref(current, page), query) };
  }
  const state = readListingState(query, "list", { page });
  const apiQuery = toApiQuery(state, category.id);
  const listing = apiQuery === null ? ({ kind: "invalid-filter" } as const) : await loadListingForRequest(apiQuery);
  if (listing.kind === "unknown-category") return null;
  if (listing.kind === "ok" && isPastLastPage(page, listing.products.pageCount)) return null;
  return { kind: "category", chain, category, state, page, listing };
}

export async function generateMetadata({ params, searchParams }: PageProps<"/[...path]">): Promise<Metadata> {
  // Shares the reads with the page through the cached loaders, so the metadata adds no API calls.
  const found = await read((await params).path, (await searchParams) as SearchParams);
  switch (found?.kind) {
    case "product":
      return buildProductMetadata(found.product.details, readStoreUrl());
    case "home":
      return homeMetadata(found.home);
    case "category":
      return buildCategoryMetadata(found.listing, found.category, found.page, readStoreUrl(), isRefined(found.state));
    default:
      return {}; // The page answers 404 or redirects.
  }
}

export default async function CatalogPage({ params, searchParams }: PageProps<"/[...path]">) {
  const segments = (await params).path;
  const path = parseCatalogPath(segments);
  // The similar products need only the public id of the address, so their read starts with the read of the product.
  const similarRead = path.kind === "product" ? loadSimilarForRequest(path.publicId) : undefined;
  // A 404 or a redirect never awaits it: its failure must not stay unhandled.
  similarRead?.catch(() => {});
  // The tree of the header, read strictly: a page without the menu must fail, not be kept by Varnish.
  const [found] = await Promise.all([read(segments, (await searchParams) as SearchParams), loadCategoryTreeForRequest()]);
  if (found === null) notFound();
  if (found.kind === "redirect") permanentRedirect(found.href);
  const storeUrl = readStoreUrl();

  if (found.kind === "product") {
    const { details, offer, reviews } = found.product;
    // The shelf of similar products is optional: its failed read gives the page without it (see loadSimilar).
    const similar = await similarRead!;
    return (
      <>
        <ProductDetailsView details={details} offer={offer} reviews={reviews} similar={similar} />
        {[buildProductJsonLd(details, offer, storeUrl), buildBreadcrumbJsonLd(details, storeUrl)].map((data) => (
          <script key={data["@type"]} type="application/ld+json" dangerouslySetInnerHTML={{ __html: serializeJsonLd(data) }} />
        ))}
      </>
    );
  }
  if (found.kind === "home") return <HomeListing home={found.home} />;

  const { chain, category, state, listing } = found;
  if (listing.kind === "invalid-filter") {
    return <InvalidFilter exit={invalidFilterExit(categoryHref(category.path), state)} />;
  }
  // The last step is the page itself: text, not a link.
  const crumbs = crumbsOf(chain).map((crumb, index, all) => (index === all.length - 1 ? { name: crumb.name } : crumb));
  return (
    <>
      <CatalogListing title={category.name} crumbs={crumbs} basePath={categoryHref(category.path)} state={state} mode="list" listing={listing} />
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: serializeJsonLd(buildBreadcrumbListJsonLd(crumbsOf(chain), storeUrl)) }} />
    </>
  );
}

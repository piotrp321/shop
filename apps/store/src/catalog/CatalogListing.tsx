import { PackageSearchIcon } from "lucide-react";
import type { ReactNode } from "react";
import { SectionHead } from "@/components/SectionHead";
import { ActiveFilters } from "./ActiveFilters";
import { type BreadcrumbItem, Breadcrumbs } from "./Breadcrumbs";
import { EmptyResults } from "./EmptyResults";
import { ListingFilters } from "./ListingFilters";
import { ListingProvider } from "./listing-context";
import { listingHref, type ListingMode, type ListingState } from "./listing-query";
import type { CatalogResult } from "./load-catalog";
import { CatalogPagination } from "./Pagination";
import { formatProductCount } from "./product-count";
import { ProductGrid } from "./ProductGrid";
import { SortSelect } from "./SortSelect";

/**
 * One page of a listing (`/`, `/<category path>` or `/szukaj/<phrase>`, on one of their pages): the path, the title with the number of products, the filter
 * panel, the active filters and the sort, the tiles and the pagination. `basePath` is the address of the listing without
 * parameters and `state` its parameters; every link of the page is built from them. `categoryName` is the name of the
 * category of a search (`state.category`). `intro` is what the home page puts above the listing (the hero and the
 * department tiles): the listing is then a section of the page, so its title is an h2 and the names of the products h3
 * (the hero has the h1), and no photo of the grid loads with priority.
 */
export function CatalogListing({
  title,
  crumbs,
  basePath,
  state,
  mode,
  categoryName,
  listing,
  intro,
}: {
  title: string;
  crumbs?: BreadcrumbItem[];
  basePath: string;
  state: ListingState;
  mode: ListingMode;
  categoryName?: string;
  listing: Extract<CatalogResult, { kind: "ok" }>;
  intro?: ReactNode;
}) {
  const { products, offers } = listing;
  // The head: the h1 of the page with the crumbs and the number as the lead; on the home page the section head of the
  // template with an h2 (the hero has the h1), which „Wszystkie produkty” of the hero links to.
  const head =
    intro === undefined ? (
      <div className="mb-8 flex flex-col gap-3 lg:mb-10">
        {crumbs && <Breadcrumbs items={crumbs} />}
        <div className="flex flex-wrap items-end justify-between gap-x-10 gap-y-2">
          <h1 className="text-page font-bold tracking-tight wrap-anywhere">{title}</h1>
          <p className="text-lg text-soft-foreground">{formatProductCount(products.total)}</p>
        </div>
      </div>
    ) : (
      <SectionHead id="wszystkie-produkty" icon={PackageSearchIcon} label="Katalog" title={title} aside={<p className="text-lg text-soft-foreground">{formatProductCount(products.total)}</p>} />
    );
  // `data-catalog-state` tells the measurements a listing page from another answer (docs/features/overload-protection/spec.md, R3).
  const body = (
    <div data-catalog-state="ok">
      {head}
      <ListingProvider basePath={basePath} state={state}>
        <div className="lg:grid lg:grid-cols-[16.5rem_minmax(0,1fr)] lg:items-start lg:gap-14">
          <aside>
            <ListingFilters mode={mode} facets={products.facets} />
          </aside>
          <div className="min-w-0">
            <div className="mb-6 flex flex-wrap items-center gap-x-5 gap-y-3 rounded-lg bg-card py-3 pr-3 pl-5 shadow-card">
              {/* One status there from the first render: a change of a filter or the sort replaces its text, which a
                  screen reader announces (#201). */}
              <p role="status" className="text-ui text-soft-foreground">
                {resultsText(products.page, products.perPage, products.items.length, products.total)}
              </p>
              <ActiveFilters basePath={basePath} state={state} categoryName={categoryName} />
              <div className="ml-auto">
                <SortSelect />
              </div>
            </div>
            {products.items.length === 0 ? <EmptyResults basePath={basePath} state={state} /> : <ProductGrid products={products.items} offers={offers} home={intro !== undefined} />}
            <CatalogPagination
              page={products.page}
              pageCount={products.pageCount}
              hrefFor={(page) => listingHref(basePath, state, { page: page > 1 ? String(page) : undefined })}
            />
          </div>
        </div>
      </ListingProvider>
    </div>
  );
  return (
    <main className="container-page pt-6 pb-16 lg:pt-8 lg:pb-24">
      {intro}
      {intro === undefined ? body : <div className="mt-16 lg:mt-24">{body}</div>}
    </main>
  );
}

/** „Wyniki 1–24 z 120”: the products of this page among all of them; „Brak wyników” without any. */
export function resultsText(page: number, perPage: number, shown: number, total: number): string {
  if (shown === 0) return "Brak wyników";
  const first = (page - 1) * perPage + 1;
  return `Wyniki ${first}–${first + shown - 1} z ${total}`;
}

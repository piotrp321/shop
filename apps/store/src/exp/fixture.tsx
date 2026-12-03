// TEMPORARY experiment (exp/router-overhead, never merged): the same listing rendered by three servers.
import type { ReactNode } from "react";
import raw from "./data.json";
import { crumbsOf } from "@/catalog/breadcrumb";
import { categoryHref } from "@/catalog/catalog-href";
import { resolveCategoryPath } from "@/catalog/category-path";
import { CatalogListing } from "@/catalog/CatalogListing";
import { readListingState } from "@/catalog/listing-query";
import type { CatalogResult } from "@/catalog/load-catalog";
import { SearchBox } from "@/catalog/SearchBox";
import { SiteFooter } from "@/catalog/SiteFooter";
import { SiteHeader } from "@/catalog/SiteHeader";
import type { CategoryNode } from "@/catalog/category-tree";
import { DemoNotice, SiteSwitchesProvider } from "@/components/SiteSwitches";

export type ExpData = { tree: CategoryNode[]; slugs: string[]; listing: Extract<CatalogResult, { kind: "ok" }> };

export function expData(): ExpData {
  const d = raw as unknown as { tree: CategoryNode[]; category: { path: string }; products: never; offers: never };
  return { tree: d.tree, slugs: d.category.path.split("/"), listing: { kind: "ok", products: d.products, offers: d.offers, offersFailed: false } };
}

/** The page of `/c/[...path]` for the fixture. */
export function ExpListing({ data }: { data: ExpData }) {
  const chain = resolveCategoryPath(data.tree, data.slugs);
  const category = chain.at(-1)!;
  const crumbs = crumbsOf(chain).map((crumb, index, all) => (index === all.length - 1 ? { name: crumb.name } : crumb));
  return <CatalogListing title={category.name} crumbs={crumbs} basePath={categoryHref(category.path)} state={readListingState({}, "list")} mode="list" listing={data.listing} />;
}

/** The body of app/layout.tsx for the routers without it. */
export function ExpShell({ categories, children }: { categories: CategoryNode[]; children: ReactNode }) {
  return (
    <SiteSwitchesProvider>
      <div className="flex min-h-screen flex-col pb-[var(--demo-notice-height,0px)]">
        <DemoNotice />
        <SiteHeader categories={categories} search={<SearchBox />} />
        <div className="flex-1">{children}</div>
        <SiteFooter categories={categories} />
      </div>
    </SiteSwitchesProvider>
  );
}

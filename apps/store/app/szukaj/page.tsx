import type { Metadata } from "next";
import { redirect } from "next/navigation";
import { searchHref } from "@/catalog/catalog-href";
import { loadCategoryTreeForRequest } from "@/catalog/category-tree";
import { normalizePhrase } from "@/catalog/listing-query";
import { buildSearchMetadata } from "@/catalog/page-metadata";
import { ShortPhrase } from "@/catalog/ShortPhrase";

export const metadata: Metadata = buildSearchMetadata({ kind: "short-phrase" }, undefined);

/**
 * The target of the search form without JavaScript (`GET /szukaj?q=<phrase>`): a phrase is redirected (307) to its
 * address `/szukaj/<phrase>`, where the search is; the other parameters of the query are dropped (the form has none).
 * No phrase, or only white space: the page asks for one.
 */
export default async function SearchForm({ searchParams }: PageProps<"/szukaj">) {
  const { q } = await searchParams;
  const phrase = normalizePhrase((Array.isArray(q) ? q[0] : q) ?? "");
  if (phrase !== "") redirect(searchHref(phrase));
  // The tree of the header, read strictly: a page without the menu must fail, not be kept by Varnish.
  await loadCategoryTreeForRequest();
  return <ShortPhrase />;
}

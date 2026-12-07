import { notFound } from "next/navigation";
import { BUILD_PLACEHOLDER } from "@/catalog/cache-life";
import { markCachedListingRender } from "@/catalog/cached-render";
import type { Metadata } from "next";
import { resolveCategoryPath } from "@/catalog/category-path";
import { loadCategoryTreeForRequest } from "@/catalog/category-tree";
import { readListingCacheQuery } from "@/catalog/listing-cache";
import CategoryPage, { generateMetadata as categoryMetadata } from "../../../../c/[...path]/page";

// A category listing `/c/<path>` with the parameters of its address, kept in the HTML cache (src/catalog/listing-cache.ts).
// The same page for every visitor (`force-static`: no cookies, no headers).

export async function generateStaticParams() {
  return [{ query: BUILD_PLACEHOLDER, path: [BUILD_PLACEHOLDER] }];
}

/**
 * The props of the public page. The proxy sends here only a path of the current tree; a path that is no longer in the
 * tree of this render (a category renamed since the proxy read its tree) throws instead of rendering the redirect of
 * the public page, which Next.js would keep in the entry with a doubled `Location` (vercel/next.js#95913). An error is
 * never kept: the request gets the error page and the next one, within the lifetime of an entry, the redirect.
 */
async function categoryProps({ params }: PageProps<"/listing-cache/[query]/c/[...path]">): Promise<PageProps<"/c/[...path]">> {
  const { query, path } = await params;
  if (query === BUILD_PLACEHOLDER) notFound();
  if (resolveCategoryPath(await loadCategoryTreeForRequest(), path).length === 0) {
    throw new Error(`The category path ${path.join("/")} is not in the current tree.`);
  }
  return { params: Promise.resolve({ path }), searchParams: Promise.resolve(readListingCacheQuery(query)) };
}

export async function generateMetadata(props: PageProps<"/listing-cache/[query]/c/[...path]">): Promise<Metadata> {
  return categoryMetadata(await categoryProps(props));
}

export default async function CachedCategoryPage(props: PageProps<"/listing-cache/[query]/c/[...path]">) {
  markCachedListingRender();
  return CategoryPage(await categoryProps(props));
}

import { notFound } from "next/navigation";
import { BUILD_PLACEHOLDER } from "@/catalog/cache-life";
import { markCachedListingRender } from "@/catalog/cached-render";
import type { Metadata } from "next";
import { readListingCacheQuery } from "@/catalog/listing-cache";
import SearchPage, { generateMetadata as searchMetadata } from "../../../szukaj/page";

// The search `/szukaj` with the parameters of its address, kept in the HTML cache (src/catalog/listing-cache.ts). The
// same page for every visitor (`force-static`: no cookies, no headers).

export async function generateStaticParams() {
  return [{ query: BUILD_PLACEHOLDER }];
}

const searchProps = async ({ params }: PageProps<"/listing-cache/[query]/szukaj">): Promise<PageProps<"/szukaj">> => {
  const { query } = await params;
  if (query === BUILD_PLACEHOLDER) notFound();
  return { params: Promise.resolve({}), searchParams: Promise.resolve(readListingCacheQuery(query)) };
};

export async function generateMetadata(props: PageProps<"/listing-cache/[query]/szukaj">): Promise<Metadata> {
  return searchMetadata(await searchProps(props));
}

export default async function CachedSearchPage(props: PageProps<"/listing-cache/[query]/szukaj">) {
  markCachedListingRender();
  return SearchPage(await searchProps(props));
}

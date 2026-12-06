import { markCachedListingRender } from "@/catalog/cached-render";
import type { Metadata } from "next";
import { readListingCacheQuery } from "@/catalog/listing-cache";
import SearchPage, { generateMetadata as searchMetadata } from "../../../szukaj/page";

// The search `/szukaj` with the parameters of its address, kept in the HTML cache (src/catalog/listing-cache.ts). The
// same page for every visitor (`force-static`: no cookies, no headers).
export const dynamic = "force-static";
export const revalidate = 4;

export async function generateStaticParams() {
  return [];
}

const searchProps = async ({ params }: PageProps<"/listing-cache/[query]/szukaj">): Promise<PageProps<"/szukaj">> => ({
  params: Promise.resolve({}),
  searchParams: Promise.resolve(readListingCacheQuery((await params).query)),
});

export async function generateMetadata(props: PageProps<"/listing-cache/[query]/szukaj">): Promise<Metadata> {
  return searchMetadata(await searchProps(props));
}

export default async function CachedSearchPage(props: PageProps<"/listing-cache/[query]/szukaj">) {
  markCachedListingRender();
  return SearchPage(await searchProps(props));
}

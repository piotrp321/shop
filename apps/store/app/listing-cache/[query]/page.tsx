import { markCachedListingRender } from "@/catalog/cached-render";
import type { Metadata } from "next";
import { readListingCacheQuery } from "@/catalog/listing-cache";
import Home, { generateMetadata as homeMetadata } from "../../page";

// The home page `/` with the parameters of its address, kept in the HTML cache (src/catalog/listing-cache.ts). The
// same page for every visitor (`force-static`: no cookies, no headers); rendered at the first request, none at build time.
export const dynamic = "force-static";
export const revalidate = 4;

export async function generateStaticParams() {
  return [];
}

const homeProps = async ({ params }: PageProps<"/listing-cache/[query]">): Promise<PageProps<"/">> => ({
  params: Promise.resolve({}),
  searchParams: Promise.resolve(readListingCacheQuery((await params).query)),
});

export async function generateMetadata(props: PageProps<"/listing-cache/[query]">): Promise<Metadata> {
  return homeMetadata(await homeProps(props));
}

export default async function CachedHome(props: PageProps<"/listing-cache/[query]">) {
  markCachedListingRender();
  return Home(await homeProps(props));
}

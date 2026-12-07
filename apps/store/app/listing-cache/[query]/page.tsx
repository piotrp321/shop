import { notFound } from "next/navigation";
import { BUILD_PLACEHOLDER } from "@/catalog/cache-life";
import { markCachedListingRender } from "@/catalog/cached-render";
import type { Metadata } from "next";
import { readListingCacheQuery } from "@/catalog/listing-cache";
import Home, { generateMetadata as homeMetadata } from "../../page";

// The home page `/` with the parameters of its address, kept in the HTML cache (src/catalog/listing-cache.ts). The
// same page for every visitor (`force-static`: no cookies, no headers); rendered at the first request, none at build time.

export async function generateStaticParams() {
  return [{ query: BUILD_PLACEHOLDER }];
}

const homeProps = async ({ params }: PageProps<"/listing-cache/[query]">): Promise<PageProps<"/">> => {
  const { query } = await params;
  if (query === BUILD_PLACEHOLDER) notFound();
  return { params: Promise.resolve({}), searchParams: Promise.resolve(readListingCacheQuery(query)) };
};

export async function generateMetadata(props: PageProps<"/listing-cache/[query]">): Promise<Metadata> {
  return homeMetadata(await homeProps(props));
}

export default async function CachedHome(props: PageProps<"/listing-cache/[query]">) {
  markCachedListingRender();
  return Home(await homeProps(props));
}

import type { Metadata } from "next";
import { readListingCacheQuery } from "@/catalog/listing-cache";
import CategoryPage, { generateMetadata as categoryMetadata } from "../../../../c/[...path]/page";

// The category page `/c/<path>` with the parameters of its address, kept in the HTML cache
// (src/catalog/listing-cache.ts). The same page for every visitor (`force-static`: no cookies, no headers).
export const dynamic = "force-static";
export const revalidate = 4;

export async function generateStaticParams() {
  return [];
}

const categoryProps = async ({ params }: PageProps<"/listing-cache/[query]/c/[...path]">): Promise<PageProps<"/c/[...path]">> => {
  const { query, path } = await params;
  return { params: Promise.resolve({ path }), searchParams: Promise.resolve(readListingCacheQuery(query)) };
};

export async function generateMetadata(props: PageProps<"/listing-cache/[query]/c/[...path]">): Promise<Metadata> {
  return categoryMetadata(await categoryProps(props));
}

export default async function CachedCategoryPage(props: PageProps<"/listing-cache/[query]/c/[...path]">) {
  return CategoryPage(await categoryProps(props));
}

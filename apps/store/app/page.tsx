import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { loadCategoryTreeForRequest } from "@/catalog/category-tree";
import type { SearchParams } from "@/catalog/listing-query";
import { HomeListing, homeMetadata, readHome, readHomeIntro } from "@/home/home-listing";

export async function generateMetadata({ searchParams }: PageProps<"/">): Promise<Metadata> {
  // Shares the reads with the page through the cached loaders, so the metadata adds no API calls.
  const home = await readHome((await searchParams) as SearchParams);
  return home === null ? {} : homeMetadata(home);
}

export default async function Home({ searchParams }: PageProps<"/">) {
  // The tree is the header's (one read per request), read strictly: a page without the menu must fail, not be kept by Varnish.
  const [home, tree] = await Promise.all([readHome((await searchParams) as SearchParams), loadCategoryTreeForRequest()]);
  if (home === null) notFound();
  return <HomeListing home={home} introData={await readHomeIntro(home, tree)} />;
}

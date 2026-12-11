import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { loadCategoryTreeForRequest } from "@/catalog/category-tree";
import type { SearchParams } from "@/catalog/listing-query";
import { loadHomeContentForRequest } from "@/content/load-content";
import { HomeListing, homeMetadata, isDefaultQuery, readHome, readHomeIntro } from "@/home/home-listing";

export async function generateMetadata({ searchParams }: PageProps<"/">): Promise<Metadata> {
  // Shares the reads with the page through the cached loaders, so the metadata adds no API calls.
  const home = await readHome((await searchParams) as SearchParams);
  return home === null ? {} : homeMetadata(home);
}

export default async function Home({ searchParams }: PageProps<"/">) {
  // The tree is the header's (one read per request), read strictly: a page without the menu must fail, not be kept by Varnish.
  // The content of the page (a cached loader, strict as well) starts with them in the default state, so the three reads overlap.
  const query = (await searchParams) as SearchParams;
  const [home, tree] = await Promise.all([readHome(query), loadCategoryTreeForRequest(), isDefaultQuery(query) ? loadHomeContentForRequest() : null]);
  if (home === null) notFound();
  return <HomeListing home={home} introData={await readHomeIntro(home, tree)} />;
}

import { BUILD_PLACEHOLDER } from "@/catalog/cache-life";
import { readListingCacheQuery } from "@/catalog/listing-cache";
import SearchSlot from "../../../szukaj/page";

/** The search box of `/szukaj` kept in the HTML cache (src/catalog/listing-cache.ts): the phrase of its address. */
export default async function CachedSearchSlot({ params }: PageProps<"/listing-cache/[query]/szukaj">) {
  const { query } = await params;
  if (query === BUILD_PLACEHOLDER) return null;
  return SearchSlot({ params: Promise.resolve({}), searchParams: Promise.resolve(readListingCacheQuery(query)) });
}

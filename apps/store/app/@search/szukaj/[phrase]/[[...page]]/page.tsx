import { parseSearchPath } from "@/catalog/search-path";
import { SearchBox } from "@/catalog/SearchBox";

/**
 * The search box on `/szukaj/<phrase>`, a slot of the root layout: the field has the phrase in the server HTML, so it
 * works without JavaScript. A path that is no search (404, redirect) has the empty field.
 */
export default async function SearchSlot({ params }: PageProps<"/szukaj/[phrase]/[[...page]]">) {
  const { phrase, page } = await params;
  const path = parseSearchPath(phrase, page);
  return <SearchBox phrase={path.kind === "search" ? path.phrase : undefined} />;
}

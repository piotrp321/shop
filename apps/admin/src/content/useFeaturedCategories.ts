import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { toRead, useContentForm } from "./useContentForm";

export type FeaturedView = components["schemas"]["FeaturedCategoriesResponse"];
type Body = components["schemas"]["FeaturedCategoriesRequest"]["categoryIds"];
/** The most categories the list holds; the API refuses more. */
export const FEATURED_LIMIT = 12;

export interface FeaturedFormData {
  categoryIds: string[];
}

/** The list is one object with its own version (0 until the first save), never created or deleted. */
const KEY = "featured";

/**
 * The list of the featured categories of the home page: sent whole, based on the version seen
 * (docs/features/content/spec.md, „Model”). The violations are at `categoryIds` and `categoryIds[i]`.
 */
export function useFeaturedCategories(options: { onSaved: () => void; onLateSaved?: (message: string) => void }) {
  return useContentForm<FeaturedView, FeaturedFormData, Body>({
    key: () => KEY,
    empty: () => ({ categoryIds: [] }),
    fromView: (view) => ({ categoryIds: [...view.categoryIds] }),
    buildBody: (typed) => [...typed.categoryIds],
    isField: (path) => path === "categoryIds" || path.startsWith("categoryIds["),
    read: () => toRead(getApiClient().GET("/api/v1/admin/content/featured-categories")),
    revise: (_key, categoryIds, version) => getApiClient().PUT("/api/v1/admin/content/featured-categories", { body: { categoryIds, version } }),
    texts: {
      saved: "Wyróżnione kategorie zapisane.",
      noun: "wyróżnionych kategorii",
      notFound: "Nie znaleziono listy wyróżnionych kategorii.",
      gone: "Nie znaleziono listy wyróżnionych kategorii.",
      unknownCreate: "Nie wiemy, czy lista została zapisana.",
    },
    onSaved: options.onSaved,
    onLateSaved: options.onLateSaved,
  });
}

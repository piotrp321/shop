import type { components } from "@/api/schema";
import { categoryHref } from "@/catalog/catalog-href";
import { DEPARTMENT_IMAGE_IDS } from "./home-content";

type CategoryNode = components["schemas"]["CategoryNode"];

/** A department of the home page: its link, its photo (picked by the slug) and the links of its first categories. */
export type DepartmentTile = {
  id: string;
  slug: string;
  name: string;
  href: string;
  imageId: string | undefined;
  categories: { id: string; name: string; href: string }[];
};

// The card of a department lists this many of its categories, as the template.
const CATEGORIES_PER_CARD = 3;

/** A tile for every root category of the tree, in the order of the tree. */
export function departmentTiles(tree: CategoryNode[]): DepartmentTile[] {
  return tree.map((category) => ({
    id: category.id,
    slug: category.slug,
    name: category.name,
    href: categoryHref(category.path),
    imageId: DEPARTMENT_IMAGE_IDS[category.slug],
    categories: category.children.slice(0, CATEGORIES_PER_CARD).map((child) => ({ id: child.id, name: child.name, href: categoryHref(child.path) })),
  }));
}

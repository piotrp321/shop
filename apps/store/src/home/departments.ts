import type { components } from "@/api/schema";
import { categoryHref } from "@/catalog/catalog-href";

type CategoryNode = components["schemas"]["CategoryNode"];

/**
 * The photo of a department by the slug of its category (an id of `marketing-images.ts`): static files of the store.
 * A category that is not here has no photo (the banners are the content's, from the API).
 */
export const DEPARTMENT_IMAGE_IDS: Readonly<Record<string, string>> = {
  bieganie: "dept-bieganie",
  rower: "dept-rower",
  turystyka: "dept-turystyka",
  "sporty-zimowe": "dept-sporty-zimowe",
  fitness: "dept-fitness",
  "sporty-wodne": "dept-sporty-wodne",
  "sporty-druzynowe": "dept-sporty-druzynowe",
};

/** A department of the home page: a featured category with its link, its photo (by the slug) and the links of its first categories. */
export type DepartmentTile = {
  id: string;
  name: string;
  href: string;
  imageId: string | undefined;
  categories: { id: string; name: string; href: string }[];
};

// The card of a department lists this many of its categories, as the template.
const CATEGORIES_PER_CARD = 3;

/** Every category of the tree, whatever its depth, by id. */
export function categoriesById(tree: CategoryNode[]): Map<string, CategoryNode> {
  const byId = new Map<string, CategoryNode>();
  const visit = (nodes: CategoryNode[]) => {
    for (const node of nodes) {
      byId.set(node.id, node);
      visit(node.children);
    }
  };
  visit(tree);
  return byId;
}

/**
 * The departments of the home page: the featured categories of the content, in their order. An id the tree does not
 * have (the category was removed or is not in the catalog) is left out, and so is a repeated one.
 */
export function departmentTiles(tree: CategoryNode[], featuredIds: string[]): DepartmentTile[] {
  const byId = categoriesById(tree);
  const tiles: DepartmentTile[] = [];
  for (const id of new Set(featuredIds)) {
    const category = byId.get(id);
    if (category === undefined) continue;
    tiles.push({
      id: category.id,
      name: category.name,
      href: categoryHref(category.path),
      imageId: DEPARTMENT_IMAGE_IDS[category.slug],
      categories: category.children.slice(0, CATEGORIES_PER_CARD).map((child) => ({ id: child.id, name: child.name, href: categoryHref(child.path) })),
    });
  }
  return tiles;
}

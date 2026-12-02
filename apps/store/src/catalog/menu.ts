import type { components } from "@/api/schema";

type CategoryNode = components["schemas"]["CategoryNode"];

/** A department of the menu bar: what every page carries in its HTML and RSC payload, nothing of its subtree. */
export type MenuDepartment = Pick<CategoryNode, "id" | "name" | "path">;

/** A category of the panels of the menu (levels 1 to 3), the body of `GET /api/menu`. */
export type MenuCategory = MenuDepartment & { children: MenuCategory[] };

// The menu shows the department (level 1) and levels 2 and 3; deeper categories are reached from the category page.
const LAST_LEVEL = 3;

/** The departments (the top categories) of the tree, for the bar of the menu on every page. */
export function menuDepartments(tree: CategoryNode[]): MenuDepartment[] {
  return tree.map(({ id, name, path }) => ({ id, name, path }));
}

/** The tree cut to the levels of the menu, with only what the links need. */
export function menuTree(tree: CategoryNode[], level = 1): MenuCategory[] {
  return tree.map(({ id, name, path, children }) => ({ id, name, path, children: level < LAST_LEVEL ? menuTree(children, level + 1) : [] }));
}

function isMenuCategory(value: unknown): value is MenuCategory {
  if (typeof value !== "object" || value === null) return false;
  const { id, name, path, children } = value as Record<string, unknown>;
  return typeof id === "string" && typeof name === "string" && typeof path === "string" && isMenuTree(children);
}

/** Whether a body is a menu tree: the browser checks the answer of `GET /api/menu` before it renders it. */
export function isMenuTree(value: unknown): value is MenuCategory[] {
  return Array.isArray(value) && value.every(isMenuCategory);
}

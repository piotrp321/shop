import type { components } from "@/api/schema";
import type { CategoryTreeNode } from "@/composables/useCategoryTree";

type CategoryNode = components["schemas"]["CategoryNode"];
type Count = components["schemas"]["BoundedCountResponse"];

/** A category of the screen: what the API gave for it (`withCounts=true`), siblings in the order of the store. */
export interface CategoryRow {
  id: string;
  name: string;
  slug: string;
  path: string;
  version: number;
  /** The products directly in the category; null when the API did not count. */
  productCount: Count | null;
  children: CategoryRow[];
}

/** A change of the place of a category: under `parentId` (null: among the roots) at `position` among the children without the category itself. */
export interface MoveCommand {
  id: string;
  parentId: string | null;
  position: number;
}

export function toRows(nodes: CategoryNode[]): CategoryRow[] {
  return nodes.map((node) => ({
    id: node.id,
    name: node.name,
    slug: node.slug,
    path: node.path,
    version: node.version,
    productCount: node.productCount,
    children: toRows(node.children),
  }));
}

export interface RowLocation {
  row: CategoryRow;
  parent: CategoryRow | null;
  siblings: CategoryRow[];
  index: number;
}

export function findRow(rows: CategoryRow[], id: string, parent: CategoryRow | null = null): RowLocation | null {
  for (const [index, row] of rows.entries()) {
    if (row.id === id) {
      return { row, parent, siblings: rows, index };
    }
    const inside = findRow(row.children, id, row);
    if (inside !== null) {
      return inside;
    }
  }
  return null;
}

/** The ids of the category and of everything below it. */
export function subtreeIds(row: CategoryRow): string[] {
  return [row.id, ...row.children.flatMap(subtreeIds)];
}

/** One place up or down among the siblings; null at the edge (the API decides on everything else). */
export function moveCommand(rows: CategoryRow[], id: string, direction: "up" | "down"): MoveCommand | null {
  const found = findRow(rows, id);
  if (found === null) {
    return null;
  }
  const position = direction === "up" ? found.index - 1 : found.index + 1;
  if (position < 0 || position >= found.siblings.length) {
    return null;
  }
  return { id, parentId: found.parent?.id ?? null, position };
}

/** The deepest tree the API takes (`CategoryTree::MAX_DEPTH`): the panel only says it before the drop, the API decides. */
export const MAX_DEPTH = 4;
export const CYCLE_MESSAGE = "Nie można przenieść kategorii do niej samej ani do jej podkategorii.";
export const DEPTH_MESSAGE = `Drzewo kategorii może mieć najwyżej ${MAX_DEPTH} poziomy.`;

/** The level of a category, 1 for a root. */
export function depthOf(rows: CategoryRow[], id: string): number {
  let depth = 0;
  for (let found = findRow(rows, id); found !== null; found = found.parent === null ? null : findRow(rows, found.parent.id)) {
    depth++;
  }
  return depth;
}

/** The levels of the subtree, 1 for a leaf. */
export function heightOf(row: CategoryRow): number {
  return 1 + Math.max(0, ...row.children.map(heightOf));
}

/**
 * The place of a drop against the target: before or after it among its siblings, or inside it as its first or last child.
 */
export type DropZone = "before" | "after" | "inside-first" | "inside-last";

export type DropOutcome =
  | { kind: "move"; command: MoveCommand; /** The level the category lands on, 1 for a root. */ level: number }
  | { kind: "blocked"; reason: string }
  | { kind: "none" };

/**
 * What a drop does: the same command as „Przenieś…”, „W górę” and „W dół” would give, so dragging is a shortcut and never
 * another way to change the tree. Blocked for the category's own subtree (a cycle) and for a tree deeper than the API takes;
 * nothing for a drop that changes nothing.
 */
export function dropOutcome(rows: CategoryRow[], draggedId: string, targetId: string, zone: DropZone): DropOutcome {
  const dragged = findRow(rows, draggedId);
  const target = findRow(rows, targetId);
  if (dragged === null || target === null) {
    return { kind: "none" };
  }
  if (draggedId === targetId) {
    return { kind: "none" };
  }
  const inside = zone === "inside-first" || zone === "inside-last";
  if (subtreeIds(dragged.row).includes(targetId)) {
    return { kind: "blocked", reason: CYCLE_MESSAGE };
  }
  const others = (children: CategoryRow[]) => children.filter((child) => child.id !== draggedId);
  const parent = inside ? target.row : target.parent;
  const siblings = others(parent?.children ?? rows);
  const position = zone === "inside-first" ? 0 : zone === "inside-last" ? siblings.length : siblings.findIndex((sibling) => sibling.id === targetId) + (zone === "after" ? 1 : 0);
  const parentId = parent?.id ?? null;
  if (parentId === (dragged.parent?.id ?? null) && position === dragged.index) {
    return { kind: "none" };
  }
  const level = (parent === null ? 0 : depthOf(rows, parent.id)) + 1;
  if (level + heightOf(dragged.row) - 1 > MAX_DEPTH) {
    return { kind: "blocked", reason: DEPTH_MESSAGE };
  }
  return { kind: "move", command: { id: draggedId, parentId, position }, level };
}

/** The ancestor of a category on a level (1 for a root), the category itself on its own level; null below it. */
export function ancestorAt(rows: CategoryRow[], id: string, level: number): CategoryRow | null {
  const chain: CategoryRow[] = [];
  for (let found = findRow(rows, id); found !== null; found = found.parent === null ? null : findRow(rows, found.parent.id)) {
    chain.unshift(found.row);
  }
  return chain[level - 1] ?? null;
}

/** The places among the children of a parent (null: the roots) for „Przenieś…”: the start, then after each child other than the category. */
export function positionOptions(rows: CategoryRow[], id: string, parentId: string | null): { position: number; label: string }[] {
  const children = parentId === null ? rows : (findRow(rows, parentId)?.row.children ?? []);
  const others = children.filter((child) => child.id !== id);
  return [{ position: 0, label: "Na początku" }, ...others.map((child, index) => ({ position: index + 1, label: `Za: ${child.name}` }))];
}

/** The command of „Przenieś…”: the chosen parent (null: the roots) and the place among its children; null when nothing would change. */
export function moveToCommand(rows: CategoryRow[], id: string, parentId: string | null, position: number): MoveCommand | null {
  const found = findRow(rows, id);
  if (found === null) {
    return null;
  }
  return parentId === (found.parent?.id ?? null) && position === found.index ? null : { id, parentId, position };
}

/** The address of the category page in the store: the slugs of the path (docs/features/storefront-urls/spec.md). */
export function categoryStoreUrl(storeUrl: string, rows: CategoryRow[], id: string): string {
  const slugs: string[] = [];
  for (let found = findRow(rows, id); found !== null; found = found.parent === null ? null : findRow(rows, found.parent.id)) {
    slugs.unshift(encodeURIComponent(found.row.slug));
  }
  return `${storeUrl}/${slugs.join("/")}`;
}

export interface TreeFilter {
  /** The matching categories with their ancestors, in the order of the tree. */
  rows: CategoryRow[];
  matches: Set<string>;
  /** The ancestors of the matches, to open. */
  open: string[];
}

/** The categories whose name or slug has the text (case and Unicode form ignored), with their ancestors. */
export function filterRows(rows: CategoryRow[], text: string, fold: (value: string) => string): TreeFilter {
  const term = fold(text);
  const matches = new Set<string>();
  const open: string[] = [];
  const visit = (level: CategoryRow[]): CategoryRow[] =>
    level.flatMap((row) => {
      const children = visit(row.children);
      const hit = fold(row.name).includes(term) || fold(row.slug).includes(term);
      if (hit) {
        matches.add(row.id);
      }
      if (children.length > 0) {
        open.push(row.id);
      }
      return hit || children.length > 0 ? [{ ...row, children }] : [];
    });
  return { rows: visit(rows), matches, open };
}

/** The tree in the shape of `CategoryCombobox`. */
export function comboboxNodes(rows: CategoryRow[]): CategoryTreeNode[] {
  return rows.map((row) => ({ key: row.id, label: row.name, children: comboboxNodes(row.children) }));
}

/** The count of products of a category as text: the number, „ponad 1000” when the API stopped counting, a dash without a count. */
export function formatProductCount(count: Count | null): string {
  if (count === null) {
    return "—";
  }
  return count.capped ? `ponad ${count.value}` : String(count.value);
}

export const ROOT_PLACE = "Poziom główny";

/** The place of a category: the names of its parents („Turystyka › Biwak”), or the top level for a root. */
export function placeOf(rows: CategoryRow[], id: string): string {
  const names: string[] = [];
  for (let parent = findRow(rows, id)?.parent ?? null; parent !== null; parent = findRow(rows, parent.id)?.parent ?? null) {
    names.unshift(parent.name);
  }
  return names.length === 0 ? ROOT_PLACE : names.join(" › ");
}

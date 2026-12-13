import { ArrowDown, ArrowUp, ExternalLink, FolderInput, Pencil, Plus, Trash2 } from "lucide-vue-next";
import type { Component } from "vue";
import { type CategoryRow, categoryStoreUrl, moveCommand } from "./tree";

export type CategoryActionKey = "add" | "edit" | "move" | "up" | "down" | "store" | "delete";

export interface CategoryAction {
  key: CategoryActionKey;
  label: string;
  icon: Component;
  destructive?: boolean;
  /** An address outside the panel, opened in a new tab. */
  href?: string;
  /** A square button of the row from 640 px (like the eye, the pencil and the bin of the template); below, only in the menus. */
  inline?: boolean;
}

/**
 * The actions of a category, one list for the buttons of the row, „Więcej” and the context menu, so each way offers the
 * same: add a subcategory, edit, move with a choice of the place, one place up or down (only where there is room), the
 * page in the store and delete. The API decides whether a change is allowed.
 */
export function categoryActions(rows: CategoryRow[], row: CategoryRow, storeUrl: string, canManage: boolean): CategoryAction[] {
  const store: CategoryAction = { key: "store", label: "Zobacz w sklepie", icon: ExternalLink, href: categoryStoreUrl(storeUrl, rows, row.id) };
  if (!canManage) {
    return [store];
  }
  return [
    { key: "add", label: "Dodaj podkategorię", icon: Plus, inline: true },
    { key: "edit", label: "Edytuj", icon: Pencil, inline: true },
    { key: "move", label: "Przenieś…", icon: FolderInput },
    ...(moveCommand(rows, row.id, "up") === null ? [] : [{ key: "up", label: "W górę", icon: ArrowUp } satisfies CategoryAction]),
    ...(moveCommand(rows, row.id, "down") === null ? [] : [{ key: "down", label: "W dół", icon: ArrowDown } satisfies CategoryAction]),
    store,
    { key: "delete", label: "Usuń", icon: Trash2, destructive: true, inline: true },
  ];
}

/**
 * The columns of the tree, the same for the header and every row: the category (the tree), the slug, the products and the
 * actions (four 30 px buttons from 640 px, only „Więcej” below). Narrower than the columns, the tree scrolls in its region.
 */
export const TREE_COLUMNS = "grid grid-cols-[minmax(15rem,1fr)_minmax(8rem,14rem)_6.5rem_4.5rem] sm:grid-cols-[minmax(18rem,1fr)_minmax(9rem,16rem)_7rem_10rem]";

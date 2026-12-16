import type { Instruction } from "@atlaskit/pragmatic-drag-and-drop-hitbox/tree-item";
import { type InjectionKey, reactive } from "vue";
import { ancestorAt, type CategoryRow, type DropOutcome, dropOutcome, type DropZone } from "./tree";

/** The width of one level of the tree in pixels: the column of a guide (the toggle of jsTree is 24 px wide). */
export const INDENT = 24;

/** The data of a dragged category; the type tells it from anything else dragged over the page. */
export interface DraggedCategory {
  [key: string | symbol]: unknown;
  type: "category";
  id: string;
}

export const isDraggedCategory = (data: Record<string | symbol, unknown>): data is DraggedCategory => data.type === "category" && typeof data.id === "string";

/** Where the dragged category is now: the row under the pointer, the place against it and what a drop there would do. */
export interface DropTarget {
  /** The row under the pointer, which shows the mark; the target differs from it after „reparent”. */
  rowId: string;
  targetId: string;
  zone: DropZone;
  outcome: DropOutcome;
}

/** The drag in progress, shared by the rows of one tree. */
export interface DragState {
  id: string | null;
  name: string;
  over: DropTarget | null;
  /** The pointer, for the helper next to it. */
  x: number;
  y: number;
}

export function createDragState(): DragState {
  return reactive<DragState>({ id: null, name: "", over: null, x: 0, y: 0 });
}

/**
 * The place of an instruction of the tree hitbox against the target: above and below are before and after it, „make
 * child” is its first child when it is open (the children are right under it) and the last one when it is closed, and
 * „reparent” (left of the last row of a group) is after the ancestor on the level the pointer chose.
 */
export function targetOf(rows: CategoryRow[], targetId: string, instruction: Instruction, expanded: boolean): { targetId: string; zone: DropZone } | null {
  switch (instruction.type) {
    case "reorder-above":
      return { targetId, zone: "before" };
    case "reorder-below":
      return { targetId, zone: "after" };
    case "make-child":
      return { targetId, zone: expanded ? "inside-first" : "inside-last" };
    case "reparent": {
      const ancestor = ancestorAt(rows, targetId, instruction.desiredLevel + 1);
      return { targetId: ancestor?.id ?? targetId, zone: "after" };
    }
    default:
      return null;
  }
}

export function dropTargetOf(rows: CategoryRow[], draggedId: string, targetId: string, instruction: Instruction, expanded: boolean): DropTarget | null {
  const place = targetOf(rows, targetId, instruction, expanded);
  return place === null ? null : { rowId: targetId, ...place, outcome: dropOutcome(rows, draggedId, place.targetId, place.zone) };
}

/** The drag of the tree, given by `CategoryTree` to its rows. */
export const DRAG_STATE: InjectionKey<DragState> = Symbol("category-drag");

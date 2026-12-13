import { describe, expect, it } from "vitest";
import type { components } from "@/api/schema";
import type { Instruction } from "@atlaskit/pragmatic-drag-and-drop-hitbox/tree-item";
import { targetOf } from "@/categories/dnd";
import {
  categoryStoreUrl,
  comboboxNodes,
  CYCLE_MESSAGE,
  DEPTH_MESSAGE,
  dropOutcome,
  type DropZone,
  filterRows,
  findRow,
  formatProductCount,
  moveCommand,
  moveToCommand,
  placeOf,
  positionOptions,
  subtreeIds,
  toRows,
} from "@/categories/tree";
import { foldText } from "@/lib/fold";

type CategoryNode = components["schemas"]["CategoryNode"];

function node(id: string, name: string, children: CategoryNode[] = [], productCount: CategoryNode["productCount"] = { value: 3, capped: false }): CategoryNode {
  return { id, name, slug: name.toLowerCase(), path: name.toLowerCase(), version: 1, productCount, children };
}

// Turystyka > (Biwak > (Namioty, Śpiwory), Plecaki); Sport > Bieganie; Outlet.
const api: CategoryNode[] = [
  node("t", "Turystyka", [node("b", "Biwak", [node("n", "Namioty"), node("s", "Śpiwory")]), node("p", "Plecaki")]),
  node("sp", "Sport", [node("r", "Bieganie")]),
  node("o", "Outlet", [], null),
];
const rows = toRows(api);

describe("toRows", () => {
  it("keeps the name, slug, path, version, count and the order of the siblings", () => {
    expect(rows.map((row) => row.id)).toEqual(["t", "sp", "o"]);
    expect(rows[0]).toMatchObject({ id: "t", name: "Turystyka", slug: "turystyka", path: "turystyka", version: 1, productCount: { value: 3, capped: false } });
    expect(rows[0]!.children.map((child) => child.id)).toEqual(["b", "p"]);
    expect(rows[2]!.productCount).toBeNull();
  });
});

describe("findRow", () => {
  it("gives the row with its parent, siblings and index at any level", () => {
    const found = findRow(rows, "s");
    expect(found?.row.id).toBe("s");
    expect(found?.parent?.id).toBe("b");
    expect(found?.siblings.map((row) => row.id)).toEqual(["n", "s"]);
    expect(found?.index).toBe(1);
  });

  it("gives a root with no parent and null for an unknown id", () => {
    expect(findRow(rows, "sp")?.parent).toBeNull();
    expect(findRow(rows, "sp")?.index).toBe(1);
    expect(findRow(rows, "nope")).toBeNull();
  });
});

describe("moveCommand (up and down among the siblings)", () => {
  it("moves one place up and down under the same parent", () => {
    expect(moveCommand(rows, "s", "up")).toEqual({ id: "s", parentId: "b", position: 0 });
    expect(moveCommand(rows, "n", "down")).toEqual({ id: "n", parentId: "b", position: 1 });
    expect(moveCommand(rows, "t", "down")).toEqual({ id: "t", parentId: null, position: 1 });
    expect(moveCommand(rows, "o", "up")).toEqual({ id: "o", parentId: null, position: 1 });
  });

  it("has no command at the edge of the siblings or for an unknown id", () => {
    expect(moveCommand(rows, "n", "up")).toBeNull();
    expect(moveCommand(rows, "s", "down")).toBeNull();
    expect(moveCommand(rows, "t", "up")).toBeNull();
    expect(moveCommand(rows, "o", "down")).toBeNull();
    expect(moveCommand(rows, "nope", "up")).toBeNull();
  });
});

describe("dropOutcome (the same commands as the menu)", () => {
  const move = (dragged: string, target: string, zone: DropZone) => dropOutcome(rows, dragged, target, zone);

  it("drops before a node: its parent and the place of the node among the siblings without the dragged one", () => {
    expect(move("n", "p", "before")).toEqual({ kind: "move", command: { id: "n", parentId: "t", position: 1 }, level: 2 });
    expect(move("o", "t", "before")).toEqual({ kind: "move", command: { id: "o", parentId: null, position: 0 }, level: 1 });
    expect(move("s", "n", "before")).toEqual({ kind: "move", command: { id: "s", parentId: "b", position: 0 }, level: 3 });
  });

  it("drops after a node", () => {
    expect(move("n", "s", "after")).toEqual({ kind: "move", command: { id: "n", parentId: "b", position: 1 }, level: 3 });
    expect(move("o", "t", "after")).toEqual({ kind: "move", command: { id: "o", parentId: null, position: 1 }, level: 1 });
    expect(move("r", "o", "before")).toEqual({ kind: "move", command: { id: "r", parentId: null, position: 2 }, level: 1 });
  });

  it("drops inside a node as its first or last child", () => {
    expect(move("n", "sp", "inside-last")).toEqual({ kind: "move", command: { id: "n", parentId: "sp", position: 1 }, level: 2 });
    expect(move("n", "sp", "inside-first")).toEqual({ kind: "move", command: { id: "n", parentId: "sp", position: 0 }, level: 2 });
    expect(move("o", "r", "inside-last")).toEqual({ kind: "move", command: { id: "o", parentId: "r", position: 0 }, level: 3 });
    expect(move("n", "b", "inside-last")).toEqual({ kind: "move", command: { id: "n", parentId: "b", position: 1 }, level: 3 });
  });

  it("does nothing for the node itself, a drop that changes nothing or an unknown node", () => {
    expect(move("b", "b", "inside-last")).toEqual({ kind: "none" });
    expect(move("s", "n", "after")).toEqual({ kind: "none" });
    expect(move("n", "s", "before")).toEqual({ kind: "none" });
    expect(move("s", "b", "inside-last")).toEqual({ kind: "none" });
    expect(move("n", "b", "inside-first")).toEqual({ kind: "none" });
    expect(move("nope", "t", "inside-last")).toEqual({ kind: "none" });
    expect(move("n", "nope", "inside-last")).toEqual({ kind: "none" });
  });

  it("blocks a drop into the node's own subtree", () => {
    expect(move("b", "n", "inside-last")).toEqual({ kind: "blocked", reason: CYCLE_MESSAGE });
    expect(move("t", "s", "after")).toEqual({ kind: "blocked", reason: CYCLE_MESSAGE });
  });

  it("blocks a drop that makes the tree deeper than the API takes, and allows the deepest level", () => {
    expect(move("b", "r", "inside-last")).toEqual({ kind: "move", command: { id: "b", parentId: "r", position: 0 }, level: 3 });
    expect(move("p", "n", "inside-last")).toEqual({ kind: "move", command: { id: "p", parentId: "n", position: 0 }, level: 4 });
    const deep = toRows([node("a", "A", [node("b2", "B", [node("c", "C", [node("d", "D")])])]), node("x", "X", [node("y", "Y")])]);
    expect(dropOutcome(deep, "x", "c", "inside-last")).toEqual({ kind: "blocked", reason: DEPTH_MESSAGE });
    expect(dropOutcome(deep, "y", "d", "inside-last")).toEqual({ kind: "blocked", reason: DEPTH_MESSAGE });
    expect(dropOutcome(deep, "y", "c", "inside-last")).toMatchObject({ kind: "move", level: 4 });
  });
});

describe("targetOf (the instruction of the tree hitbox as a drop)", () => {
  const instruction = (value: object) => value as Instruction;

  it("reads above and below as before and after the row", () => {
    expect(targetOf(rows, "p", instruction({ type: "reorder-above", currentLevel: 1, indentPerLevel: 24 }), false)).toEqual({ targetId: "p", zone: "before" });
    expect(targetOf(rows, "p", instruction({ type: "reorder-below", currentLevel: 1, indentPerLevel: 24 }), false)).toEqual({ targetId: "p", zone: "after" });
  });

  it("puts a child first into an open node and last into a closed one", () => {
    expect(targetOf(rows, "b", instruction({ type: "make-child", currentLevel: 1, indentPerLevel: 24 }), true)).toEqual({ targetId: "b", zone: "inside-first" });
    expect(targetOf(rows, "b", instruction({ type: "make-child", currentLevel: 1, indentPerLevel: 24 }), false)).toEqual({ targetId: "b", zone: "inside-last" });
  });

  it("places a drop left of the last row of a group after its ancestor on the chosen level", () => {
    expect(targetOf(rows, "s", instruction({ type: "reparent", currentLevel: 2, indentPerLevel: 24, desiredLevel: 1 }), false)).toEqual({ targetId: "b", zone: "after" });
    expect(targetOf(rows, "s", instruction({ type: "reparent", currentLevel: 2, indentPerLevel: 24, desiredLevel: 0 }), false)).toEqual({ targetId: "t", zone: "after" });
  });

  it("has no place for a blocked instruction", () => {
    expect(targetOf(rows, "s", instruction({ type: "instruction-blocked", desired: { type: "make-child", currentLevel: 2, indentPerLevel: 24 } }), false)).toBeNull();
  });
});

describe("subtreeIds and comboboxNodes", () => {
  it("lists the node and all its descendants", () => {
    expect(subtreeIds(rows[0]!).sort()).toEqual(["b", "n", "p", "s", "t"]);
    expect(subtreeIds(rows[2]!)).toEqual(["o"]);
  });

  it("gives the tree for the category picker", () => {
    expect(comboboxNodes(rows)[1]).toEqual({ key: "sp", label: "Sport", children: [{ key: "r", label: "Bieganie", children: [] }] });
  });
});

describe("formatProductCount", () => {
  it("shows the count, „ponad” when the API stopped counting and a dash without a count", () => {
    expect(formatProductCount({ value: 12, capped: false })).toBe("12");
    expect(formatProductCount({ value: 0, capped: false })).toBe("0");
    expect(formatProductCount({ value: 1000, capped: true })).toBe("ponad 1000");
    expect(formatProductCount(null)).toBe("—");
  });
});

describe("positionOptions and moveToCommand („Przenieś…”: a parent and a place)", () => {
  it("offers the start and a place after each other child", () => {
    expect(positionOptions(rows, "n", "t")).toEqual([
      { position: 0, label: "Na początku" },
      { position: 1, label: "Za: Biwak" },
      { position: 2, label: "Za: Plecaki" },
    ]);
    expect(positionOptions(rows, "n", "b")).toEqual([
      { position: 0, label: "Na początku" },
      { position: 1, label: "Za: Śpiwory" },
    ]);
    expect(positionOptions(rows, "n", "o")).toEqual([{ position: 0, label: "Na początku" }]);
  });

  it("gives the chosen parent and place", () => {
    expect(moveToCommand(rows, "n", "sp", 1)).toEqual({ id: "n", parentId: "sp", position: 1 });
    expect(moveToCommand(rows, "n", null, 0)).toEqual({ id: "n", parentId: null, position: 0 });
    expect(moveToCommand(rows, "n", "b", 1)).toEqual({ id: "n", parentId: "b", position: 1 });
  });

  it("has no command when the category stays where it is or is unknown", () => {
    expect(moveToCommand(rows, "s", "b", 1)).toBeNull();
    expect(moveToCommand(rows, "o", null, 2)).toBeNull();
    expect(moveToCommand(rows, "nope", null, 0)).toBeNull();
  });
});

describe("categoryStoreUrl", () => {
  it("joins the slugs of the path to the store address", () => {
    expect(categoryStoreUrl("https://sklep.test", rows, "n")).toBe("https://sklep.test/turystyka/biwak/namioty");
    expect(categoryStoreUrl("https://sklep.test", rows, "o")).toBe("https://sklep.test/outlet");
  });
});

describe("filterRows (the search of the tree)", () => {
  it("keeps the matches by name or slug with their ancestors and opens the ancestors", () => {
    const found = filterRows(rows, "śpiw", foldText);
    expect(found.rows.map((row) => row.id)).toEqual(["t"]);
    expect(found.rows[0]!.children.map((row) => row.id)).toEqual(["b"]);
    expect(found.rows[0]!.children[0]!.children.map((row) => row.id)).toEqual(["s"]);
    expect([...found.matches]).toEqual(["s"]);
    expect(found.open.sort()).toEqual(["b", "t"]);
  });

  it("ignores case and the Unicode form and matches a slug", () => {
    expect([...filterRows(rows, "  ŚPIWORY ", foldText).matches]).toEqual(["s"]);
    expect([...filterRows(rows, "S\u0301piw", foldText).matches]).toEqual(["s"]);
    expect([...filterRows(rows, "bieganie", foldText).matches]).toEqual(["r"]);
  });

  it("gives nothing for a text that matches nothing", () => {
    expect(filterRows(rows, "kajak", foldText)).toEqual({ rows: [], matches: new Set(), open: [] });
  });
});

describe("placeOf (where a category is, in words)", () => {
  it("names the path of the parents, or the top level for a root", () => {
    expect(placeOf(rows, "n")).toBe("Turystyka › Biwak");
    expect(placeOf(rows, "b")).toBe("Turystyka");
    expect(placeOf(rows, "o")).toBe("Poziom główny");
    expect(placeOf(rows, "nope")).toBe("Poziom główny");
  });
});

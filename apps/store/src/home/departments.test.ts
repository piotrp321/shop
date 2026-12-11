import { describe, expect, it } from "vitest";
import { node } from "@/catalog/fixtures";
import { departmentTiles } from "./departments";
import { MARKETING_IMAGES } from "./marketing-images";

describe("departmentTiles", () => {
  it("gives a tile per featured category, in the order of the content, with the name, the address and up to three categories", () => {
    const tree = [node("bieganie", "Bieganie", [node("buty", "Buty"), node("odziez", "Odzież"), node("zegarki", "Zegarki"), node("zele", "Żele")]), node("rower", "Rower")];
    expect(departmentTiles(tree, ["rower", "bieganie"])).toEqual([
      { id: "rower", name: "Rower", href: "/rower", imageId: "dept-rower", categories: [] },
      {
        id: "bieganie",
        name: "Bieganie",
        href: "/bieganie",
        imageId: "dept-bieganie",
        categories: [
          { id: "buty", name: "Buty", href: "/bieganie/buty" },
          { id: "odziez", name: "Odzież", href: "/bieganie/odziez" },
          { id: "zegarki", name: "Zegarki", href: "/bieganie/zegarki" },
        ],
      },
    ]);
  });

  it("leaves out an id the tree does not have, and repeats nothing", () => {
    const tree = [node("bieganie", "Bieganie"), node("rower", "Rower")];
    expect(departmentTiles(tree, ["nie-ma", "rower", "rower", "inna"]).map((tile) => tile.id)).toEqual(["rower"]);
  });

  it("takes a category of any depth, with its own address", () => {
    const tree = [node("turystyka", "Turystyka", [node("biwak", "Biwak")])];
    expect(departmentTiles(tree, ["biwak"])).toEqual([{ id: "biwak", name: "Biwak", href: "/turystyka/biwak", imageId: undefined, categories: [] }]);
  });

  it("does not list the root categories that are not featured", () => {
    expect(departmentTiles([node("bieganie", "Bieganie")], [])).toEqual([]);
  });

  it("assigns the photo by the slug of the category, and none to a category without one", () => {
    const tiles = departmentTiles([node("sporty-wodne", "Sporty wodne"), node("kemping", "Kemping")], ["sporty-wodne", "kemping"]);
    expect(tiles.map((tile) => tile.imageId)).toEqual(["dept-sporty-wodne", undefined]);
  });

  it("has a photo in the list for every department of the demo shop", () => {
    const ids = new Set(MARKETING_IMAGES.map((image) => image.id));
    for (const slug of ["bieganie", "rower", "turystyka", "sporty-zimowe", "fitness", "sporty-wodne", "sporty-druzynowe"]) {
      const imageId = departmentTiles([node(slug, slug)], [slug])[0]!.imageId;
      expect(imageId, slug).toBeDefined();
      expect(ids.has(imageId!), slug).toBe(true);
    }
  });
});

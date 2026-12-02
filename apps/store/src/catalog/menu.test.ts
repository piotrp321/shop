import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { TREE, node } from "./fixtures";
import { loadMenuTree } from "./category-tree";
import { isMenuTree, menuDepartments, menuTree } from "./menu";

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

beforeEach(() => {
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

const DEEP = [node("turystyka", "Turystyka", [node("biwak", "Biwak", [node("spanie", "Spanie", [node("maty", "Maty")])])])];

describe("menuDepartments", () => {
  it("keeps only the departments with their id, name and path: nothing of levels 2 and deeper", () => {
    expect(menuDepartments(TREE)).toEqual([
      { id: "bieganie", name: "Bieganie", path: "bieganie" },
      { id: "rower", name: "Rower", path: "rower" },
    ]);
  });
});

describe("menuTree", () => {
  it("keeps levels 1 to 3 with id, name and path, and drops the slug", () => {
    expect(menuTree(TREE)).toEqual([
      {
        id: "bieganie",
        name: "Bieganie",
        path: "bieganie",
        children: [
          { id: "buty", name: "Buty", path: "bieganie/buty", children: [{ id: "trailowe", name: "Trailowe", path: "bieganie/buty/trailowe", children: [] }] },
          { id: "odziez", name: "Odzież", path: "bieganie/odziez", children: [] },
        ],
      },
      { id: "rower", name: "Rower", path: "rower", children: [{ id: "kaski", name: "Kaski", path: "rower/kaski", children: [] }] },
    ]);
  });

  it("stops at level 3: level 4 is not in the menu", () => {
    const spanie = menuTree(DEEP)[0].children[0].children[0];
    expect(spanie).toEqual({ id: "spanie", name: "Spanie", path: "turystyka/biwak/spanie", children: [] });
  });
});

describe("isMenuTree", () => {
  it("accepts what menuTree gives, also an empty tree", () => {
    expect(isMenuTree(menuTree(TREE))).toBe(true);
    expect(isMenuTree([])).toBe(true);
  });

  it.each([
    ["not an array", { departments: [] }],
    ["null", null],
    ["an item without children", [{ id: "a", name: "A", path: "a" }]],
    ["a name that is not text", [{ id: "a", name: 1, path: "a", children: [] }]],
    ["a broken level 3", [{ id: "a", name: "A", path: "a", children: [{ id: "b", name: "B", path: "a/b", children: [{ id: "c", name: "C" }] }] }]],
  ])("refuses %s", (_, body) => {
    expect(isMenuTree(body)).toBe(false);
  });
});

describe("loadMenuTree", () => {
  it("reads the tree through API_CATALOG_URL into the data cache with the catalog tag and an hour's limit, and trims it to the menu", async () => {
    const fetchMock = vi.fn(async (input: Request | string | URL, init?: RequestInit) => {
      void input;
      void init;
      return json(DEEP);
    });
    vi.stubGlobal("fetch", fetchMock);
    expect(await loadMenuTree()).toEqual(menuTree(DEEP));
    const [input, init] = fetchMock.mock.calls[0];
    expect(input instanceof Request ? input.url : String(input)).toBe("http://catalog.test/api/v1/categories");
    // The time limit heals a missed revalidation and a cached 200 with a body that is not a tree.
    expect(init).toMatchObject({ next: { tags: ["catalog"], revalidate: 3600 } });
    expect(input instanceof Request ? input.cache : init?.cache).toBe("default");
  });

  it("throws on an error of the API and on an unexpected body", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => json({ detail: "x" }, 503)));
    await expect(loadMenuTree()).rejects.toThrow(/503/);
    vi.stubGlobal("fetch", vi.fn(async () => json({ unexpected: true })));
    await expect(loadMenuTree()).rejects.toThrow(/unexpected body/);
  });
});

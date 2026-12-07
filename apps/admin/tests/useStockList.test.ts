import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent, ref } from "vue";
import { createMemoryHistory, createRouter, type Router } from "vue-router";
import type { components } from "@/api/schema";
import type { CategoryTreeNode } from "@/composables/useCategoryTree";
import { SEARCH_DEBOUNCE_MS, useStockList } from "@/inventory/useStockList";
import { requestSignal, type WithOptionalTotal } from "./listPage";

type StockList = WithOptionalTotal<components["schemas"]["StockListResponse"]>;
type StockListItem = components["schemas"]["StockListItemResponse"];
type ListedStock = components["schemas"]["ListedStockResponse"];
type StockState = components["schemas"]["StockStateResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const STOCK = "/api/v1/admin/stock";

function listed(overrides: Partial<ListedStock> = {}): ListedStock {
  return { physical: 10, reserved: 4, available: 6, level: "in_stock", version: 3, updatedAt: "2026-11-02T12:30:00+00:00", ...overrides };
}

/** A product with one default variant (empty label) unless `variants` names others; `stock` is that variant's. */
function item(name: string, overrides: { stock?: ListedStock | null; variants?: StockListItem["variants"] } = {}): StockListItem {
  return {
    productId: `id-${name}`,
    name,
    variants: overrides.variants ?? [{ variantId: `var-${name}`, label: "", stock: overrides.stock === undefined ? listed() : overrides.stock, matchesLevel: false }],
  };
}

/** Answers the stock list by the `after` cursor of the request ("" for the first page). */
function serve(pages: Record<string, StockList>, status?: number) {
  mocks.get.mockImplementation(async (_path: string, options?: { params?: { query?: { after?: string } } }) =>
    status ? { data: undefined, response: { status } } : { data: pages[options?.params?.query?.after ?? ""], response: { status: 200 } },
  );
}

function queries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

async function settle() {
  await vi.advanceTimersByTimeAsync(0);
  await flushPromises();
}

async function mountList(address = "/inventory", tree?: CategoryTreeNode[] | null) {
  let list!: ReturnType<typeof useStockList>;
  const empty = { template: "<div />" };
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: "/inventory", name: "inventory", component: empty }] });
  const nodes = ref<CategoryTreeNode[]>(tree ?? []);
  const loaded = ref(tree !== undefined && tree !== null);
  await router.push(address);
  const wrapper = mount(
    defineComponent({
      setup() {
        list = useStockList(tree === undefined ? undefined : { nodes, loaded });
        return () => null;
      },
    }),
    { global: { plugins: [router] } },
  );
  return { wrapper, list, router };
}

describe("useStockList", () => {
  let wrapper: Awaited<ReturnType<typeof mountList>>["wrapper"] | undefined;
  let router: Router | undefined;

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    mocks.get.mockReset();
    mocks.post.mockReset();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    vi.useRealTimers();
  });

  async function start(pages: Record<string, StockList>, status?: number, address?: string) {
    serve(pages, status);
    const mounted = await mountList(address);
    wrapper = mounted.wrapper;
    router = mounted.router;
    await settle();
    return mounted.list;
  }

  it("has a row per variant in the order of the products and of their variants, the first one of a product marked", async () => {
    const list = await start({
      "": {
        items: [
          item("Kajak", { variants: [{ variantId: "v-green", label: "zielony", stock: null, matchesLevel: false }, { variantId: "v-orange", label: "pomarańczowy", stock: null, matchesLevel: false }] }),
          item("Bidon"),
        ],
        next: null,
      },
    });

    expect(list.rows.value.map((row) => [row.productId, row.name, row.variantId, row.label, row.first])).toEqual([
      ["id-Kajak", "Kajak", "v-green", "zielony", true],
      ["id-Kajak", "Kajak", "v-orange", "pomarańczowy", false],
      ["id-Bidon", "Bidon", "var-Bidon", "", true],
    ]);
  });

  it("asks for 10 products on the first page", async () => {
    const list = await start({ "": { items: [item("Bidon")], next: null } });

    expect(mocks.get).toHaveBeenCalledWith(STOCK, { params: { query: { perPage: 10 } }, signal: expect.any(AbortSignal) });
    expect(list.items.value.map((row) => row.name)).toEqual(["Bidon"]);
    expect(list.loaded.value).toBe(true);
    expect(list.hasNext.value).toBe(false);
    expect(list.hasPrevious.value).toBe(false);
  });

  it("numbers the products of a page, not its variants, for „Pokazano produkty X–Y”", async () => {
    const page = (prefix: string, next: string | null): StockList => ({
      items: Array.from({ length: 10 }, (_, index) =>
        item(`${prefix}${index}`, { variants: [{ variantId: `${prefix}${index}-a`, label: "a", stock: null, matchesLevel: false }, { variantId: `${prefix}${index}-b`, label: "b", stock: null, matchesLevel: false }] }),
      ),
      next,
    });
    const list = await start({ "": page("A", "c1"), c1: page("B", null) });
    expect(list.range.value).toEqual({ from: 1, to: 10 });

    await list.goNext();
    await settle();

    expect(list.rows.value).toHaveLength(20);
    expect(list.range.value).toEqual({ from: 11, to: 20 });
    expect(queries().at(-1)).toEqual({ perPage: 10, after: "c1" });
  });

  it("gives the total of products of the first page and keeps it on the next pages", async () => {
    const list = await start({
      "": { items: [item("Bidon")], next: "c1", total: { value: 42, capped: false } },
      c1: { items: [item("Kajak")], next: null, total: null },
    });
    expect(list.total.value).toEqual({ value: 42, capped: false });

    await list.goNext();
    await settle();
    expect(list.total.value).toEqual({ value: 42, capped: false });
  });

  it("pages forward and back with the cursors of the API, keeping the cursor stack", async () => {
    const list = await start({
      "": { items: [item("A")], next: "c1" },
      c1: { items: [item("B")], next: "c2" },
      c2: { items: [item("C")], next: null },
    });

    await list.goNext();
    await list.goNext();
    expect(list.items.value.map((row) => row.name)).toEqual(["C"]);
    expect(list.pageNumber.value).toBe(3);
    expect(list.hasNext.value).toBe(false);

    await list.goPrevious();
    expect(list.items.value.map((row) => row.name)).toEqual(["B"]);
    await list.goPrevious();
    expect(list.items.value.map((row) => row.name)).toEqual(["A"]);
    expect(queries()).toEqual([{ perPage: 10 }, { perPage: 10, after: "c1" }, { perPage: 10, after: "c2" }, { perPage: 10, after: "c1" }, { perPage: 10 }]);
    expect(list.hasPrevious.value).toBe(false);
  });

  describe("the state of the list is in the address", () => {
    it("starts from the search, the category and the page size of the address, with one request", async () => {
      const list = await start({ "": { items: [item("Bidon")], next: null } }, undefined, "/inventory?q=bidon&category=c-run&perPage=25");

      expect(queries()).toEqual([{ q: "bidon", category: "c-run", perPage: 25 }]);
      expect(list.search.value).toBe("bidon");
      expect(list.query.value).toEqual({ q: "bidon", category: "c-run", level: null, perPage: 25, sort: "name" });
      expect(list.filtered.value).toBe(true);
    });

    it("does not write the default page size (10) to the address, but writes the others, the category and the applied search", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      expect(router!.currentRoute.value.query).toEqual({});

      list.setPerPage(25);
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ perPage: "25" });
      expect(queries().at(-1)).toEqual({ perPage: 25 });

      list.setPerPage(10);
      await settle();
      expect(router!.currentRoute.value.query).toEqual({});
      expect(queries().at(-1)).toEqual({ perPage: 10 });

      list.selectCategory("c-run");
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ category: "c-run" });
      expect(queries().at(-1)).toEqual({ category: "c-run", perPage: 10 });

      list.search.value = "  bidon ";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 50);
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ category: "c-run", q: "bidon" });
      expect(queries().at(-1)).toEqual({ q: "bidon", category: "c-run", perPage: 10 });
    });

    it("does not ask for a search shorter than two characters and says so in the hint", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      const calls = queries().length;

      list.search.value = "a";
      await vi.advanceTimersByTimeAsync(1000);
      await settle();

      expect(queries()).toHaveLength(calls);
      expect(list.searchHint.value).toContain("2 znaki");
    });

    it("searches once after the typing pauses, and goes back to the full list when cleared", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });

      list.search.value = "bi";
      await vi.advanceTimersByTimeAsync(100);
      list.search.value = "  bidon ";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(queries()).toEqual([{ perPage: 10 }, { q: "bidon", perPage: 10 }]);

      list.search.value = "";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(queries().at(-1)).toEqual({ perPage: 10 });
    });

    it("starts from the first page when the search, the category or the page size changes", async () => {
      const list = await start({
        "": { items: [item("A")], next: "c1" },
        c1: { items: [item("B")], next: null },
      });
      await list.goNext();
      await settle();

      list.selectCategory("c-run");
      await settle();
      expect(queries().at(-1)).toEqual({ category: "c-run", perPage: 10 });
      expect(list.hasPrevious.value).toBe(false);

      list.search.value = "baton";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(queries().at(-1)).toEqual({ q: "baton", category: "c-run", perPage: 10 });

      list.selectCategory(null);
      await settle();
      expect(queries().at(-1)).toEqual({ q: "baton", perPage: 10 });

      serve({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } });
      list.search.value = "";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      await list.goNext();
      await settle();
      expect(list.pageNumber.value).toBe(2);

      list.setPerPage(50);
      await settle();
      expect(queries().at(-1)).toEqual({ perPage: 50 });
      expect(list.pageNumber.value).toBe(1);
    });

    it("clears the search, the category and the page size: one request for the whole list", async () => {
      const list = await start({ "": { items: [item("A")], next: null } }, undefined, "/inventory?q=bidon&category=c-run&perPage=50");
      const calls = queries().length;

      list.clearFilters();
      await settle();

      expect(router!.currentRoute.value.query).toEqual({});
      expect(list.search.value).toBe("");
      expect(queries().slice(calls)).toEqual([{ perPage: 10 }]);
      expect(list.filtered.value).toBe(false);
    });
  });

  describe("the filter of the level", () => {
    const one = { "": { items: [item("A")], next: null } };

    it("asks for the products at the level, without the search, the category and the sort, and writes the level to the address", async () => {
      const list = await start(one, undefined, "/inventory?q=buty&category=c-run&sort=-name&perPage=25");
      mocks.get.mockClear();

      list.selectLevel("out_of_stock");
      await settle();

      expect(queries()).toEqual([{ perPage: 25, level: "out_of_stock" }]);
      expect(router!.currentRoute.value.query).toEqual({ perPage: "25", level: "out_of_stock" });
      expect(list.search.value).toBe("");
      expect(list.query.value.q).toBeNull();
      expect(list.query.value.category).toBeNull();
      expect(list.filtered.value).toBe(true);
      expect(list.sortDisabled.value).toBe(true);
    });

    it("goes back to the whole list when the level is dropped, with the other filters empty", async () => {
      const list = await start(one, undefined, "/inventory?level=low_stock");

      list.selectLevel(null);
      await settle();

      expect(queries()).toEqual([{ perPage: 10, level: "low_stock" }, { perPage: 10 }]);
      expect(router!.currentRoute.value.query).toEqual({});
      expect(list.filtered.value).toBe(false);
      expect(list.sortDisabled.value).toBe(false);
    });

    it("reads the level of the address with one request and ignores what the level excludes", async () => {
      const list = await start(one, undefined, "/inventory?level=low_stock&q=buty&category=c-run&sort=-updatedAt");

      expect(queries()).toEqual([{ perPage: 10, level: "low_stock" }]);
      expect(list.level.value).toBe("low_stock");
      expect(list.search.value).toBe("");
    });

    it.each(["/inventory?level=in_stock", "/inventory?level=", "/inventory?level=LOW_STOCK", "/inventory?level=out_of_stock&level=low_stock"])(
      "skips a level that is none of the two (%s)",
      async (address) => {
        const list = await start(one, undefined, address);

        expect(queries()).toEqual([{ perPage: 10 }]);
        expect(list.level.value).toBeNull();
        expect(router!.currentRoute.value.query).toEqual({});
      },
    );

    it("applies a change of the level in the address from outside, from the first page and with one request", async () => {
      await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } });
      mocks.get.mockClear();

      await router!.push({ path: "/inventory", query: { level: "out_of_stock" } });
      await settle();

      expect(queries()).toEqual([{ perPage: 10, level: "out_of_stock" }]);
    });

    it("clears the level with the other filters", async () => {
      const list = await start(one, undefined, "/inventory?level=out_of_stock&perPage=50");
      mocks.get.mockClear();

      list.clearFilters();
      await settle();

      expect(router!.currentRoute.value.query).toEqual({});
      expect(queries()).toEqual([{ perPage: 10 }]);
    });

    it("drops the sort of the address when a level is chosen: the level has an order of its own and writes none", async () => {
      const list = await start(one, undefined, "/inventory?sort=-name");

      list.selectLevel("low_stock");
      await settle();

      expect(router!.currentRoute.value.query).toEqual({ level: "low_stock" });
      expect(queries().at(-1)).toEqual({ perPage: 10, level: "low_stock" });
    });

    it("marks the variants at the level in the rows and not the others", async () => {
      const list = await start({
        "": {
          items: [
            item("Kajak", {
              variants: [
                { variantId: "v-green", label: "zielony", stock: listed({ available: 0, level: "out_of_stock" }), matchesLevel: true },
                { variantId: "v-orange", label: "pomarańczowy", stock: listed(), matchesLevel: false },
              ],
            }),
          ],
          next: null,
        },
      }, undefined, "/inventory?level=out_of_stock");

      expect(list.rows.value.map((row) => [row.variantId, row.matchesLevel])).toEqual([["v-green", true], ["v-orange", false]]);
    });

    it("sends no level without one: the rows of a list without the filter match nothing", async () => {
      const list = await start(one);

      expect(queries()).toEqual([{ perPage: 10 }]);
      expect(list.rows.value.map((row) => row.matchesLevel)).toEqual([false]);
    });
  });

  describe("the sort", () => {
    const one = { "": { items: [item("A")], next: null } };

    it("lists by name without a sort, and does not send the default", async () => {
      const list = await start(one);

      expect(queries()).toEqual([{ perPage: 10,  }]);
      expect(list.query.value.sort).toBe("name");
      expect(list.sortOptions.value.map((option) => [option.value, option.label])).toEqual([
        ["name", "Nazwa A–Z"],
        ["-name", "Nazwa Z–A"],
        ["-updatedAt", "Ostatnio zmienione"],
        ["updatedAt", "Najdawniej zmienione"],
      ]);
    });

    it.each(["-name", "-updatedAt", "updatedAt"])("reads the sort %s of the address with one request", async (sort) => {
      const list = await start(one, undefined, "/inventory?sort=" + sort);

      expect(queries()).toEqual([{ perPage: 10, sort }]);
      expect(list.query.value.sort).toBe(sort);
    });

    it("writes the chosen sort to the address without a new entry, asks once from the first page and drops the default", async () => {
      const list = await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } });
      await list.goNext();
      expect(list.pageNumber.value).toBe(2);
      const push = vi.spyOn(router!, "push");

      list.setSort("-updatedAt");
      await settle();

      expect(router!.currentRoute.value.query).toEqual({ sort: "-updatedAt" });
      expect(queries().at(-1)).toEqual({ perPage: 10, sort: "-updatedAt" });
      expect(list.pageNumber.value).toBe(1);
      expect(queries().filter((query) => query.sort === "-updatedAt")).toHaveLength(1);

      list.setSort("name");
      await settle();
      expect(router!.currentRoute.value.query).toEqual({});
      expect(queries().at(-1)).toEqual({ perPage: 10,  });
      expect(push).not.toHaveBeenCalled();
    });

    it("applies a change of the address from outside with one request", async () => {
      await start(one);
      mocks.get.mockClear();

      await router!.push({ path: "/inventory", query: { sort: "updatedAt" } });
      await settle();

      expect(queries()).toEqual([{ perPage: 10, sort: "updatedAt" }]);
    });

    it.each(["/inventory?sort=price", "/inventory?sort=", "/inventory?sort=--name", "/inventory?sort=Name", "/inventory?sort=-placedAt"])(
      "skips the invalid sort of %s and corrects the address",
      async (address) => {
        const list = await start(one, undefined, address);

        expect(queries()).toEqual([{ perPage: 10,  }]);
        expect(list.query.value.sort).toBe("name");
        expect(router!.currentRoute.value.fullPath).toBe("/inventory");
      },
    );

    it("does not take a parameter of another name (sort[]) as the sort", async () => {
      const list = await start(one, undefined, "/inventory?sort[]=-name");

      expect(queries()).toEqual([{ perPage: 10 }]);
      expect(list.query.value.sort).toBe("name");
    });

    it("is no filter: „Wyczyść filtry” does not show for it, but clearing drops it", async () => {
      const list = await start(one, undefined, "/inventory?sort=-name");
      expect(list.filtered.value).toBe(false);

      list.clearFilters();
      await settle();

      expect(list.query.value.sort).toBe("name");
      expect(router!.currentRoute.value.query).toEqual({});
    });

    it("keeps the sort when a filter changes", async () => {
      const list = await start(one, undefined, "/inventory?sort=-name");

      list.setPerPage(50);
      await settle();

      expect(queries().at(-1)).toEqual({ perPage: 50, sort: "-name" });
    });
  });

  describe("errors", () => {
    it("keeps the page that is shown and explains a failed change of the page, then retries", async () => {
      const list = await start({ "": { items: [item("A")], next: "c1" } });

      serve({}, 500);
      await list.goNext();
      expect(list.error.value).toContain("HTTP 500");
      expect(list.items.value.map((row) => row.name)).toEqual(["A"]);
      expect(list.pageNumber.value).toBe(1);

      serve({ c1: { items: [item("B")], next: null } });
      await list.retry();
      expect(list.error.value).toBeNull();
      expect(list.items.value.map((row) => row.name)).toEqual(["B"]);
    });

    it("shows no rows after a failed search, so rows of the old list are not taken for its result (#272)", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      serve({}, 500);

      list.search.value = "bidon";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 50);
      await settle();

      expect(list.error.value).toBe("Nie udało się pobrać stanów magazynowych (HTTP 500).");
      expect(list.rows.value).toEqual([]);
      expect(list.loaded.value).toBe(false);
    });

    it("tells that the chosen category no longer exists on a 404", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });

      serve({}, 404);
      list.selectCategory("gone");
      await settle();

      expect(list.error.value).toContain("kategoria");
    });

    it("reports a 403 as forbidden, without a retry to offer", async () => {
      const list = await start({}, 403);

      expect(list.error.value).toBe("Nie masz dostępu do stanów magazynowych.");
      expect(list.forbidden.value).toBe(true);
    });

    it("reports a network failure", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });

      mocks.get.mockRejectedValue(new Error("offline"));
      list.selectCategory("c1");
      await settle();

      expect(list.error.value).toContain("połączenie");
    });

    it("ignores an older response that arrives after a newer request", async () => {
      serve({ "": { items: [item("A")], next: null } });
      const mounted = await mountList();
      wrapper = mounted.wrapper;
      await settle();

      let finishFirst!: (value: unknown) => void;
      mocks.get.mockImplementationOnce(() => new Promise((resolve) => (finishFirst = resolve)));
      mocks.get.mockImplementationOnce(async () => ({ data: { items: [item("Nowy")], next: null }, response: { status: 200 } }));
      mounted.list.selectCategory("c1");
      await settle();
      mounted.list.selectCategory("c2");
      await settle();
      finishFirst({ data: { items: [item("Stary")], next: null }, response: { status: 200 } });
      await settle();

      expect(mounted.list.items.value.map((row) => row.name)).toEqual(["Nowy"]);
    });
  });

  describe("the saved stock is an overlay over the items of the pager", () => {
    const state = (overrides: Partial<StockState> = {}): StockState => ({
      variantId: "var-A",
      physical: 15,
      reserved: 4,
      available: 11,
      level: "in_stock",
      version: 4,
      updatedAt: "2026-11-02T13:00:00+00:00",
      warehouse: null,
      ...overrides,
    });

    it("does not write to the items of the pager, the rows show the saved stock", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      mocks.post.mockResolvedValue({ data: state(), response: { status: 201 } });

      await list.receiveStock("var-A", { warehouseId: "w-2", quantity: 5, note: null, key: "k" });

      expect(list.rows.value[0]!.stock).toMatchObject({ physical: 15, version: 4 });
      expect(list.items.value[0]!.variants[0]!.stock).toMatchObject({ physical: 15, version: 4 });
      expect(mocks.get).toHaveBeenCalledTimes(1);
    });

    it("drops the level mark of a variant whose saved stock wins, and keeps it on the other variants and on a newer stock of the list", async () => {
      const marked = (name: string, stock: ListedStock) => item(name, { variants: [{ variantId: `var-${name}`, label: "", stock, matchesLevel: true }] });
      const list = await start(
        { "": { items: [marked("A", listed({ available: 0, level: "out_of_stock" })), marked("B", listed({ available: 0, level: "out_of_stock" }))], next: null } },
        undefined,
        "/inventory?level=out_of_stock",
      );
      mocks.post.mockResolvedValue({ data: state(), response: { status: 201 } });

      await list.receiveStock("var-A", { warehouseId: "w-2", quantity: 5, note: null, key: "k" });

      expect(list.rows.value.map((row) => [row.variantId, row.stock?.physical, row.matchesLevel])).toEqual([["var-A", 15, false], ["var-B", 10, true]]);
      expect(list.items.value[0]!.variants[0]!.matchesLevel).toBe(false);

      serve({ "": { items: [marked("A", listed({ available: 0, level: "out_of_stock", version: 5 })), marked("B", listed({ available: 0, level: "out_of_stock" }))], next: null } });
      await list.retry();
      await settle();
      expect(list.rows.value[0]!.matchesLevel, "a newer stock of the list brings the mark of the API back").toBe(true);
    });

    it("keeps the saved stock while the list is being refreshed, and when the refresh answers with the old one", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      mocks.post.mockResolvedValue({ data: state(), response: { status: 201 } });
      await list.receiveStock("var-A", { warehouseId: "w-2", quantity: 5, note: null, key: "k" });

      let respond: (page: StockList) => void = () => undefined;
      mocks.get.mockImplementation(() => new Promise((resolve) => (respond = (page) => resolve({ data: page, response: { status: 200 } }))));
      const retrying = list.retry();
      await settle();
      expect(list.rows.value[0]!.stock?.physical, "during the request the row does not go back to the old stock").toBe(15);

      respond({ items: [item("A")], next: null });
      await retrying;
      await settle();
      expect(list.rows.value[0]!.stock?.physical).toBe(15);

      serve({ "": { items: [item("A", { stock: listed({ physical: 20, version: 5 }) })], next: null } });
      await list.retry();
      await settle();
      expect(list.rows.value[0]!.stock?.physical, "a newer version from the list wins").toBe(20);
    });
  });
});

describe("useStockList: receipts and corrections", () => {
  const RECEIPTS = "/api/v1/admin/variants/{variantId}/stock/receipts";
  const CORRECTIONS = "/api/v1/admin/variants/{variantId}/stock/corrections";
  let wrapper: Awaited<ReturnType<typeof mountList>>["wrapper"] | undefined;

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    mocks.get.mockReset();
    mocks.post.mockReset();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    vi.useRealTimers();
  });

  async function start(pages: Record<string, StockList>) {
    serve(pages);
    const mounted = await mountList();
    wrapper = mounted.wrapper;
    await settle();
    return mounted.list;
  }

  function state(overrides: Partial<StockState> = {}): StockState {
    return {
      variantId: "var-A",
      physical: 15,
      reserved: 4,
      available: 11,
      level: "in_stock",
      version: 4,
      updatedAt: "2026-11-02T13:00:00+00:00",
      warehouse: null,
      ...overrides,
    };
  }

  function respond(status: number, body?: unknown) {
    const ok = status < 300;
    mocks.post.mockResolvedValue({ data: ok ? body : undefined, error: ok ? undefined : body, response: { status } });
  }

  const receipt = { warehouseId: "w-2", quantity: 5, note: "Dostawa", key: "key-1" };
  const correction = { warehouseId: "w-2", physical: 15, reason: "inventory_count" as const, note: null, version: 3 };

  describe("receiveStock", () => {
    it("posts the quantity and note with the key as Idempotency-Key and puts the stock of the API into the row", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(201, state());

      const result = await list.receiveStock("var-A", receipt);

      expect(mocks.post).toHaveBeenCalledWith(RECEIPTS, {
        params: { path: { variantId: "var-A" }, header: { "Idempotency-Key": "key-1" } },
        body: { warehouseId: "w-2", quantity: 5, note: "Dostawa" },
      });
      expect(result).toEqual({ status: "saved" });
      expect(list.rows.value[0]!.stock).toEqual({
        physical: 15,
        reserved: 4,
        available: 11,
        level: "in_stock",
        version: 4,
        updatedAt: "2026-11-02T13:00:00+00:00",
      });
    });

    it("takes the 200 of a repeated receipt the same way", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(200, state({ physical: 15 }));

      expect(await list.receiveStock("var-A", receipt)).toEqual({ status: "saved" });
      expect(list.rows.value[0]!.stock?.physical).toBe(15);
    });

    it("gives a row without a stock record the stock the API created", async () => {
      const list = await start({ "": { items: [item("A", { stock: null })], next: null } });
      respond(201, state({ physical: 5, reserved: 0, available: 5, version: 1 }));

      await list.receiveStock("var-A", receipt);

      expect(list.rows.value[0]!.stock).toMatchObject({ physical: 5, available: 5, version: 1 });
    });

    it("does not let a list answer that started before the receipt bring back the old stock", async () => {
      const list = await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("A")], next: null } });
      let answerList!: (value: unknown) => void;
      mocks.get.mockImplementationOnce(() => new Promise((done) => (answerList = done)));
      const reload = list.goNext();
      respond(201, state());

      await list.receiveStock("var-A", receipt);
      answerList({ data: { items: [item("A")], next: null }, response: { status: 200 } });
      await reload;

      expect(list.rows.value[0]!.stock).toMatchObject({ physical: 15, version: 4 });
    });

    it("takes a newer stock from a list answer over the receipt's", async () => {
      const list = await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("A")], next: null } });
      let answerList!: (value: unknown) => void;
      mocks.get.mockImplementationOnce(() => new Promise((done) => (answerList = done)));
      const reload = list.goNext();
      respond(201, state());
      await list.receiveStock("var-A", receipt);

      answerList({
        data: { items: [item("A", { stock: { physical: 20, reserved: 4, available: 16, level: "in_stock", version: 5, updatedAt: "2026-11-02T14:00:00+00:00" } })], next: null },
        response: { status: 200 },
      });
      await reload;

      expect(list.rows.value[0]!.stock).toMatchObject({ physical: 20, version: 5 });
    });

    it("sends a blank note as null", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(201, state());

      await list.receiveStock("var-A", { ...receipt, note: "   " });

      expect(mocks.post.mock.calls[0]![1].body).toEqual({ warehouseId: "w-2", quantity: 5, note: null });
    });

    it("shows the violations of a 422 at their fields", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(422, {
        status: 422,
        violations: [
          { propertyPath: "quantity", title: "Ilość musi wynosić od 1 do 100 000." },
          { propertyPath: "note", title: "Notatka jest za długa." },
        ],
      });

      expect(await list.receiveStock("var-A", receipt)).toEqual({
        status: "invalid",
        fields: { quantity: "Ilość musi wynosić od 1 do 100 000.", note: "Notatka jest za długa." },
        message: null,
      });
      expect(list.rows.value[0]!.stock?.physical).toBe(10);
    });

    it("keeps a violation of an unknown path as a message of the dialog", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(422, { status: 422, violations: [{ propertyPath: "Idempotency-Key", title: "Klucz jest nieprawidłowy." }] });

      expect(await list.receiveStock("var-A", receipt)).toEqual({ status: "invalid", fields: {}, message: "Klucz jest nieprawidłowy." });
    });

    it("shows the detail of a 422 without violations as the dialog's message", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(422, { status: 422, detail: "Stan fizyczny nie może przekroczyć 1 000 000." });

      expect(await list.receiveStock("var-A", receipt)).toEqual({
        status: "invalid",
        fields: {},
        message: "Stan fizyczny nie może przekroczyć 1 000 000.",
      });
    });

    it("shows the detail of a 409 about the key and reloads the page, so a receipt whose answer was lost shows in the row", async () => {
      const list = await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("A")], next: null } });
      await list.goNext();
      respond(409, { status: 409, detail: "Ten klucz został użyty dla innego przyjęcia." });
      serve({ c1: { items: [item("A", { stock: { physical: 15, reserved: 4, available: 11, level: "in_stock", version: 4, updatedAt: "2026-11-02T13:00:00+00:00" } })], next: null } });

      expect(await list.receiveStock("var-A", receipt)).toEqual({ status: "failed", message: "Ten klucz został użyty dla innego przyjęcia." });
      expect(queries().at(-1)).toEqual({ perPage: 10, after: "c1" });
      expect(list.rows.value[0]!.stock).toMatchObject({ physical: 15, version: 4 });
    });

    it("shows the detail of a 409 about the key also when the reload fails", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(409, { status: 409, detail: "Ten klucz został użyty dla innego przyjęcia." });
      serve({}, 500);

      expect(await list.receiveStock("var-A", receipt)).toEqual({ status: "failed", message: "Ten klucz został użyty dla innego przyjęcia." });
    });

    it("says the staff member may not receive stock on a 403", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(403, { status: 403 });

      const result = await list.receiveStock("var-A", receipt);

      expect(result).toMatchObject({ status: "failed" });
      expect((result as { message: string }).message).toContain("Nie masz uprawnień");
    });

    it("says the product is gone on a 404", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(404, { status: 404 });

      expect(await list.receiveStock("var-A", receipt)).toEqual({ status: "failed", message: "Ten wariant już nie istnieje." });
    });

    it("says so when the request itself fails", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      mocks.post.mockRejectedValue(new TypeError("network down"));

      const result = await list.receiveStock("var-A", receipt);

      expect(result).toMatchObject({ status: "failed" });
      expect((result as { message: string }).message).toContain("połączenie");
    });
  });

  describe("correctStock", () => {
    it("posts the count, reason, note and the version of the row and puts the stock of the API into the row", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(200, state({ physical: 15 }));

      const result = await list.correctStock("var-A", { ...correction, reason: "other", note: "Policzone ręcznie" });

      expect(mocks.post).toHaveBeenCalledWith(CORRECTIONS, {
        params: { path: { variantId: "var-A" } },
        body: { warehouseId: "w-2", physical: 15, reason: "other", note: "Policzone ręcznie", version: 3 },
      });
      expect(result).toEqual({ status: "saved" });
      expect(list.rows.value[0]!.stock).toMatchObject({ physical: 15, version: 4 });
    });

    it("sends version null for a product without a stock record", async () => {
      const list = await start({ "": { items: [item("A", { stock: null })], next: null } });
      respond(200, state({ physical: 7, reserved: 0, available: 7, version: 1 }));

      await list.correctStock("var-A", { ...correction, physical: 7, version: null });

      expect(mocks.post.mock.calls[0]![1].body).toMatchObject({ physical: 7, version: null });
      expect(list.rows.value[0]!.stock).toMatchObject({ physical: 7, version: 1 });
    });

    it("leaves a row without a stock record without one when the API still has none (counted zero)", async () => {
      const list = await start({ "": { items: [item("A", { stock: null })], next: null } });
      respond(200, state({ physical: 0, reserved: 0, available: 0, level: "out_of_stock", version: null, updatedAt: null }));

      expect(await list.correctStock("var-A", { ...correction, physical: 0, version: null })).toEqual({ status: "saved" });
      expect(list.rows.value[0]!.stock).toBeNull();
    });

    it("on a 409 reloads the page and, when the row's version changed, reports a version conflict", async () => {
      const list = await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("A")], next: null } });
      await list.goNext();
      respond(409, { type: "about:blank", status: 409, detail: "The stock was changed." });
      serve({ c1: { items: [item("A", { stock: { physical: 12, reserved: 4, available: 8, level: "in_stock", version: 4, updatedAt: "2026-11-02T13:00:00+00:00" } })], next: null } });

      const result = await list.correctStock("var-A", correction);

      expect(result).toEqual({ status: "conflict", message: "Stan został w międzyczasie zmieniony – odśwież" });
      expect(queries().at(-1)).toEqual({ perPage: 10, after: "c1" });
      expect(list.rows.value[0]!.stock).toMatchObject({ physical: 12, version: 4 });
    });

    it("on a 409 reports a version conflict when a row without a record got one meanwhile", async () => {
      const list = await start({ "": { items: [item("A", { stock: null })], next: null } });
      respond(409, { status: 409, detail: "x" });
      serve({ "": { items: [item("A")], next: null } });

      expect(await list.correctStock("var-A", { ...correction, version: null })).toMatchObject({ status: "conflict" });
    });

    it("on a 409 with the version unchanged shows the detail of the API (below the reserved units)", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(409, { status: 409, detail: "Nie można ustawić stanu poniżej zarezerwowanych: 4 szt." });

      const result = await list.correctStock("var-A", { ...correction, physical: 2 });

      expect(result).toEqual({ status: "failed", message: "Nie można ustawić stanu poniżej zarezerwowanych: 4 szt." });
      expect(mocks.get).toHaveBeenCalledTimes(2);
    });

    it("on a 409 says to reload, in Polish, when the row cannot be reread (the API detail may be English)", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(409, { type: "about:blank", status: 409, detail: "The stock was modified concurrently. Reload it and try again." });
      serve({}, 500);

      expect(await list.correctStock("var-A", correction)).toEqual({ status: "conflict", message: "Stan został w międzyczasie zmieniony – odśwież" });
    });

    it("on a 409 says to reload, in Polish, when the row is no longer on the reread page", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(409, { type: "about:blank", status: 409, detail: "The stock was modified concurrently. Reload it and try again." });
      serve({ "": { items: [item("B")], next: null } });

      expect(await list.correctStock("var-A", correction)).toEqual({ status: "conflict", message: "Stan został w międzyczasie zmieniony – odśwież" });
    });

    it("on a 409 without a detail still says the correction was rejected", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(409, undefined);

      expect(await list.correctStock("var-A", correction)).toEqual({ status: "failed", message: "API odrzuciło korektę (HTTP 409)." });
    });

    it("shows the violations of a 422 at their fields", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(422, {
        status: 422,
        violations: [
          { propertyPath: "physical", title: "Stan musi wynosić od 0 do 1 000 000." },
          { propertyPath: "reason", title: "Nieznany powód." },
          { propertyPath: "note", title: "Podaj notatkę." },
        ],
      });

      expect(await list.correctStock("var-A", correction)).toEqual({
        status: "invalid",
        fields: { physical: "Stan musi wynosić od 0 do 1 000 000.", reason: "Nieznany powód.", note: "Podaj notatkę." },
        message: null,
      });
    });

    it("says the staff member may not correct stock on a 403", async () => {
      const list = await start({ "": { items: [item("A")], next: null } });
      respond(403, { status: 403 });

      const result = await list.correctStock("var-A", correction);

      expect(result).toMatchObject({ status: "failed" });
      expect((result as { message: string }).message).toContain("Nie masz uprawnień");
    });
  });
});

describe("useStockList request abort", () => {
  let wrapper: { unmount: () => void } | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
  });

  it("gives the request an abort signal and aborts it when the list is gone", async () => {
    mocks.get.mockImplementation(() => new Promise(() => {}));
    const mounted = await mountList();
    wrapper = mounted.wrapper;
    await flushPromises();

    const signal = requestSignal(mocks.get, STOCK);
    expect(signal).toBeInstanceOf(AbortSignal);
    expect(signal!.aborted).toBe(false);

    wrapper.unmount();
    wrapper = undefined;
    expect(signal!.aborted).toBe(true);
  });
});

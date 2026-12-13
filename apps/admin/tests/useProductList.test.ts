import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent, ref } from "vue";
import { createMemoryHistory, createRouter, type Router } from "vue-router";
import type { components } from "@/api/schema";
import type { CategoryTreeNode } from "@/composables/useCategoryTree";
import { SEARCH_DEBOUNCE_MS, useProductList } from "@/products/useProductList";
import { type WithOptionalTotal } from "./listPage";

type ProductList = WithOptionalTotal<components["schemas"]["ProductListResponse"]>;
type ProductListItem = components["schemas"]["ProductListItemResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

const PRODUCTS = "/api/v1/admin/products";

function item(name: string, overrides: Partial<ProductListItem> = {}): ProductListItem {
  return {
    id: `id-${name}`,
    name,
    publicId: 4711,
    slug: name.toLowerCase(),
    status: "published",
    code: "P-1",
    mainCategory: { id: "c-main", name: "Sport" },
    variantCount: 1,
    image: null,
    updatedAt: "2026-11-01T12:30:00+00:00",
    brand: null,
    publishedAt: null,
    price: null,
    purchasable: false,
    rating: null,
    ...overrides,
  };
}

/** Answers the product list by the `after` cursor of the request ("" for the first page). */
function serve(pages: Record<string, ProductList>, status?: number) {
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

/** The tree of the category filter: loaded (with these categories) or still loading (null). */
type Tree = CategoryTreeNode[] | null;

async function mountList(address = "/products", tree?: Tree) {
  let list!: ReturnType<typeof useProductList>;
  const empty = { template: "<div />" };
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: "/products", name: "products", component: empty }] });
  const nodes = ref<CategoryTreeNode[]>(tree ?? []);
  const loaded = ref(tree !== undefined && tree !== null);
  // The router is on its address before the view is mounted, as the guard of the app leaves it.
  await router.push(address);
  const wrapper = mount(
    defineComponent({
      setup() {
        list = useProductList(tree === undefined ? undefined : { nodes, loaded });
        return () => null;
      },
    }),
    { global: { plugins: [router] } },
  );
  return { wrapper, list, router, nodes, loaded };
}

const leaf = (key: string): CategoryTreeNode => ({ key, label: key, children: [] });

describe("useProductList", () => {
  let wrapper: Awaited<ReturnType<typeof mountList>>["wrapper"] | undefined;
  let router: Router | undefined;

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    mocks.get.mockReset();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    vi.useRealTimers();
  });

  async function start(pages: Record<string, ProductList>, status?: number, address?: string, tree?: Tree) {
    serve(pages, status);
    const mounted = await mountList(address, tree);
    wrapper = mounted.wrapper;
    router = mounted.router;
    await settle();
    return mounted.list;
  }

  it("loads the first page of the product list on mount", async () => {
    const list = await start({ "": { items: [item("Bidon")], next: null } });

    expect(mocks.get).toHaveBeenCalledWith(PRODUCTS, { params: { query: {} }, signal: expect.any(AbortSignal) });
    expect(list.items.value.map((product) => product.name)).toEqual(["Bidon"]);
    expect(list.loaded.value).toBe(true);
    expect(list.hasNext.value).toBe(false);
    expect(list.hasPrevious.value).toBe(false);
  });

  it("does not ask for a search shorter than two characters", async () => {
    const list = await start({ "": { items: [item("A")], next: null } });

    list.search.value = "a";
    await vi.advanceTimersByTimeAsync(1000);
    await settle();

    expect(queries()).toHaveLength(1);
    expect(list.searchTooShort.value).toBe(true);
  });

  it("counts characters, not UTF-16 units", async () => {
    const list = await start({ "": { items: [item("A")], next: null } });

    list.search.value = "😀";
    await vi.advanceTimersByTimeAsync(1000);
    expect(queries()).toHaveLength(1);

    list.search.value = "😀😀";
    await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
    await settle();
    expect(queries().at(-1)).toEqual({ q: "😀😀" });
  });

  it("searches once after the typing pauses, with the trimmed term, and goes back to the full list when cleared", async () => {
    const list = await start({ "": { items: [item("A")], next: null } });

    list.search.value = "bi";
    await vi.advanceTimersByTimeAsync(100);
    list.search.value = "  bidon ";
    await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
    await settle();
    expect(queries()).toEqual([{}, { q: "bidon" }]);

    list.search.value = "";
    await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
    await settle();
    expect(queries().at(-1)).toEqual({});
  });

  it("filters by category and by status, and starts from the first page when a filter or the search changes", async () => {
    const list = await start({
      "": { items: [item("A")], next: "c1" },
      c1: { items: [item("B")], next: null },
    });
    await list.goNext();

    list.selectCategory("c-run");
    await settle();
    expect(queries().at(-1)).toEqual({ category: "c-run" });
    expect(list.hasPrevious.value).toBe(false);

    list.selectStatus("draft");
    await settle();
    expect(queries().at(-1)).toEqual({ category: "c-run", status: "draft" });

    list.search.value = "baton";
    await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
    await settle();
    expect(queries().at(-1)).toEqual({ q: "baton", category: "c-run", status: "draft" });

    list.selectCategory(null);
    list.selectStatus(null);
    await settle();
    expect(queries().at(-1)).toEqual({ q: "baton" });
  });

  it("filters the products without images, together with the search, the category and the status", async () => {
    const list = await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } });
    await list.goNext();

    list.selectImages("none");
    await settle();
    expect(queries().at(-1)).toEqual({ images: "none" });
    expect(list.hasPrevious.value).toBe(false);
    expect(list.filtered.value).toBe(true);

    list.selectCategory("c-run");
    list.selectStatus("draft");
    await settle();
    expect(queries().at(-1)).toEqual({ category: "c-run", status: "draft", images: "none" });

    list.search.value = "baton";
    await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
    await settle();
    expect(queries().at(-1)).toEqual({ q: "baton", category: "c-run", status: "draft", images: "none" });

    list.selectImages(null);
    await settle();
    expect(queries().at(-1)).toEqual({ q: "baton", category: "c-run", status: "draft" });
  });

  it("drops the cursor of the old filter, so a failed filter change cannot be paged with it", async () => {
    const list = await start({ "": { items: [item("A")], next: "c1" } });

    serve({}, 500);
    list.selectStatus("draft");
    await settle();

    expect(list.hasNext.value).toBe(false);
    expect(list.hasPrevious.value).toBe(false);
    expect(list.error.value).toContain("HTTP 500");
  });

  it("says that the list is overloaded for a 503 of the API (no free place, spec overload-protection R1, R4)", async () => {
    const list = await start({ "": { items: [item("A")], next: "c1" } });

    serve({}, 503);
    await list.goNext();

    expect(list.error.value).toBe("Lista jest chwilowo przeciążona. Spróbuj ponownie za chwilę.");
    expect(list.items.value.map((product) => product.name)).toEqual(["A"]);
  });

  it("keeps the page that is shown and explains a failure, then retries", async () => {
    const list = await start({ "": { items: [item("A")], next: "c1" } });

    serve({}, 500);
    await list.goNext();
    expect(list.error.value).toContain("HTTP 500");
    expect(list.items.value.map((product) => product.name)).toEqual(["A"]);
    expect(list.pageNumber.value).toBe(1);

    serve({ c1: { items: [item("B")], next: null } });
    await list.retry();
    expect(list.error.value).toBeNull();
    expect(list.items.value.map((product) => product.name)).toEqual(["B"]);
  });

  it("tells that the chosen category no longer exists on a 404", async () => {
    const list = await start({ "": { items: [item("A")], next: null } });

    serve({}, 404);
    list.selectCategory("gone");
    await settle();

    expect(list.error.value).toContain("kategoria");
  });

  it("reports a network failure", async () => {
    const list = await start({ "": { items: [item("A")], next: null } });

    mocks.get.mockRejectedValue(new Error("offline"));
    list.selectCategory("c1");
    await settle();

    expect(list.error.value).toContain("połączenie");
  });

  describe("the state of the list is in the address", () => {
    const one = { "": { items: [item("A")], next: null } };

    it("starts from the search, the filters and the page size of the address, with one request", async () => {
      const list = await start(one, undefined, "/products?q=buty&category=c-run&status=draft&perPage=10", [leaf("c-run")]);

      expect(queries()).toEqual([{ q: "buty", category: "c-run", status: "draft", perPage: 10 }]);
      expect(list.search.value).toBe("buty");
    });

    it("shows a search that is too short in the field, with the hint, and does not filter by it", async () => {
      const list = await start(one, undefined, "/products?q=a");

      expect(list.search.value).toBe("a");
      expect(list.searchTooShort.value).toBe(true);
      expect(list.searchHint.value).toBe("Wpisz co najmniej 2 znaki, aby wyszukać.");
      expect(queries()).toEqual([{}]);
    });

    it("shows a search that is too long in the field, with a hint, and does not filter by it", async () => {
      const long = "a".repeat(101);
      const list = await start(one, undefined, `/products?q=${long}`);

      expect(list.search.value).toBe(long);
      expect(list.searchHint.value).toBe("Wpisz najwyżej 100 znaków, aby wyszukać.");
      expect(queries()).toEqual([{}]);
    });

    it("skips a category that the tree does not have, before the first request", async () => {
      await start(one, undefined, "/products?category=gone&status=draft", [leaf("c-run")]);

      expect(queries()).toEqual([{ status: "draft" }]);
      expect(router!.currentRoute.value.query).toEqual({ status: "draft" });
    });

    it("waits for the tree before it asks, when the address has a category", async () => {
      serve(one);
      const mounted = await mountList("/products?category=c-run", null);
      wrapper = mounted.wrapper;
      await settle();
      expect(mocks.get).not.toHaveBeenCalled();

      mounted.nodes.value = [leaf("c-run")];
      mounted.loaded.value = true;
      await settle();
      expect(queries()).toEqual([{ category: "c-run" }]);
    });

    it("skips every category when the tree failed to load", async () => {
      serve(one);
      const mounted = await mountList("/products?category=c-run", null);
      wrapper = mounted.wrapper;

      mounted.loaded.value = true;
      await settle();

      expect(queries()).toEqual([{}]);
    });

    it("writes the applied search to the address, not what is typed, and the filters and the page size", async () => {
      const list = await start(one);

      list.search.value = "b";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(router!.currentRoute.value.query).toEqual({});

      list.search.value = "  bidon ";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ q: "bidon" });

      list.selectStatus("published");
      list.selectCategory("c-run");
      list.setPerPage(10);
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ q: "bidon", status: "published", category: "c-run", perPage: "10" });
    });

    it("reads the filter of the products without images from the address with one request and writes it back", async () => {
      const list = await start(one, undefined, "/products?images=none&status=draft");

      expect(queries()).toEqual([{ status: "draft", images: "none" }]);
      expect(list.query.value.images).toBe("none");

      list.selectImages(null);
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ status: "draft" });

      list.selectImages("none");
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ status: "draft", images: "none" });
    });

    it.each(["/products?images=all", "/products?images=", "/products?images=NONE", "/products?images=none&images=some"])(
      "skips a filter of the images that is not „none” (%s), without asking for it",
      async (address) => {
        const list = await start(one, undefined, address);

        expect(queries()).toEqual([{}]);
        expect(list.query.value.images).toBeNull();
        expect(router!.currentRoute.value.query).toEqual({});
      },
    );

    it("clears the filter of the images with the rest of the filters", async () => {
      const list = await start(one, undefined, "/products?images=none&q=buty");
      mocks.get.mockClear();

      list.clearFilters();
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();

      expect(router!.currentRoute.value.query).toEqual({});
      expect(queries()).toEqual([{}]);
    });

    it("sends the page size only when it is not the default of the API", async () => {
      const list = await start(one);

      list.setPerPage(50);
      await settle();
      expect(queries().at(-1)).toEqual({ perPage: 50 });

      list.setPerPage(25);
      await settle();
      expect(queries().at(-1)).toEqual({});
    });

    it("goes back to the first page when the page size changes", async () => {
      const list = await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } });
      await list.goNext();
      expect(list.hasPrevious.value).toBe(true);

      list.setPerPage(10);
      await settle();

      expect(queries().at(-1)).toEqual({ perPage: 10 });
      expect(list.hasPrevious.value).toBe(false);
    });

    it("clears the search, the filters and the page size, with one request for the whole list", async () => {
      const list = await start(one, undefined, "/products?q=buty&status=draft&perPage=10");
      mocks.get.mockClear();

      list.clearFilters();
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();

      expect(list.search.value).toBe("");
      expect(router!.currentRoute.value.query).toEqual({});
      expect(queries()).toEqual([{}]);
    });

    it("is filtered while a search or a filter is set, and the page size is not a filter", async () => {
      const list = await start(one, undefined, "/products?perPage=10");
      expect(list.filtered.value).toBe(false);

      list.selectStatus("draft");
      await settle();
      expect(list.filtered.value).toBe(true);

      list.selectStatus(null);
      list.search.value = "buty";
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(list.filtered.value).toBe(true);
    });

    it("follows a change of the address from outside with one request from the first page, and shows its search", async () => {
      const list = await start({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } });
      await list.goNext();
      mocks.get.mockClear();

      await router!.push({ path: "/products", query: { q: "buty" } });
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();

      expect(queries()).toEqual([{ q: "buty" }]);
      expect(list.search.value).toBe("buty");
      expect(list.hasPrevious.value).toBe(false);
    });
  });

  describe("the filters of the search index", () => {
    const one = { "": { items: [item("A")], next: null } };

    it("sends availability, the price in grosze and the brands from the address, and the grid asks for the listing images", async () => {
      const list = await start(one, undefined, "/products?availability=available&priceMin=1000&priceMax=25000&brand=Halny,Norvane%252C%2520Co&view=grid");

      expect(queries()).toEqual([{ availability: "available", priceMin: 1000, priceMax: 25000, brand: ["Halny", "Norvane, Co"], imageSize: "listing" }]);
      expect(list.filtered.value).toBe(true);
      expect(list.exportFilters()).toEqual({ availability: "available", priceMin: "1000", priceMax: "25000", brand: "Halny\nNorvane, Co" });
    });

    it("writes the chosen filters to the address, and „Wyczyść filtry” drops them but keeps the view", async () => {
      const list = await start(one, undefined, "/products?view=grid&status=draft");

      list.selectAvailability("unavailable");
      list.selectPrice(500, null);
      list.selectBrands(["Halny"]);
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ view: "grid", status: "draft", availability: "unavailable", priceMin: "500", brand: "Halny" });
      expect(queries().at(-1)).toEqual({ status: "draft", availability: "unavailable", priceMin: 500, brand: ["Halny"], imageSize: "listing" });

      list.clearFilters();
      await settle();
      expect(router!.currentRoute.value.query).toEqual({ view: "grid" });
      expect(queries().at(-1)).toEqual({ imageSize: "listing" });
      expect(list.filtered.value).toBe(false);
    });

    it("says what the 503 of a new filter is in the words of the API, and offers clearing the filters; the price sort is not a filter", async () => {
      mocks.get.mockImplementation(async () => ({ data: undefined, error: { detail: "Ten filtr wymaga indeksu wyszukiwania." }, response: { status: 503 } }));
      const mounted = await mountList("/products?sort=-price");
      wrapper = mounted.wrapper;
      await settle();

      expect(mounted.list.error.value).toBe("Ten filtr wymaga indeksu wyszukiwania.");
      expect(mounted.list.indexRefusal.value).toBe(true);
      expect(mounted.list.filtered.value).toBe(false);
    });

    it("keeps the overload message for a 503 of a request without a new filter", async () => {
      const list = await start(one, 503);

      expect(list.error.value).toContain("przeciążona");
      expect(list.indexRefusal.value).toBe(false);
    });
  });

  describe("the sort", () => {
    const one = { "": { items: [item("A")], next: null } };

    it("lists by name without a sort, and does not send the default", async () => {
      const list = await start(one);

      expect(queries()).toEqual([{  }]);
      expect(list.query.value.sort).toBe("name");
      expect(list.sortOptions.map((option) => [option.value, option.label])).toEqual([
        ["name", "Nazwa A–Z"],
        ["-name", "Nazwa Z–A"],
        ["-updatedAt", "Ostatnio zmienione"],
        ["updatedAt", "Najdawniej zmienione"],
        ["price", "Cena rosnąco"],
        ["-price", "Cena malejąco"],
      ]);
    });

    it.each(["-name", "-updatedAt", "updatedAt", "price", "-price"])("reads the sort %s of the address with one request", async (sort) => {
      const list = await start(one, undefined, "/products?sort=" + sort);

      expect(queries()).toEqual([{ sort }]);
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
      expect(queries().at(-1)).toEqual({ sort: "-updatedAt" });
      expect(list.pageNumber.value).toBe(1);
      expect(queries().filter((query) => query.sort === "-updatedAt")).toHaveLength(1);

      list.setSort("name");
      await settle();
      expect(router!.currentRoute.value.query).toEqual({});
      expect(queries().at(-1)).toEqual({  });
      expect(push).not.toHaveBeenCalled();
    });

    it("applies a change of the address from outside with one request", async () => {
      await start(one);
      mocks.get.mockClear();

      await router!.push({ path: "/products", query: { sort: "updatedAt" } });
      await settle();

      expect(queries()).toEqual([{ sort: "updatedAt" }]);
    });

    it.each(["/products?sort=cena", "/products?sort=", "/products?sort=--name", "/products?sort=Name", "/products?sort=-placedAt"])(
      "skips the invalid sort of %s and corrects the address",
      async (address) => {
        const list = await start(one, undefined, address);

        expect(queries()).toEqual([{  }]);
        expect(list.query.value.sort).toBe("name");
        expect(router!.currentRoute.value.fullPath).toBe("/products");
      },
    );

    it("is no filter: „Wyczyść filtry” does not show for it, but clearing drops it", async () => {
      const list = await start(one, undefined, "/products?sort=-name");
      expect(list.filtered.value).toBe(false);

      list.clearFilters();
      await settle();

      expect(list.query.value.sort).toBe("name");
      expect(router!.currentRoute.value.query).toEqual({});
    });

    it("keeps the sort when a filter changes", async () => {
      const list = await start(one, undefined, "/products?sort=-name");

      list.setPerPage(50);
      await settle();

      expect(queries().at(-1)).toEqual({ perPage: 50, sort: "-name" });
    });
  });

});

import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import CategoryCombobox from "@/components/CategoryCombobox.vue";
import { Select } from "@/components/ui/select";
import { SEARCH_DEBOUNCE_MS } from "@/inventory/useStockList";
import { useAuthStore } from "@/stores/auth";
import { DEGRADED_MESSAGE } from "@/components/list/DegradedNotice.vue";
import InventoryView from "@/views/InventoryView.vue";
import type { WithOptionalTotal } from "./listPage";

type StockList = WithOptionalTotal<components["schemas"]["StockListResponse"]>;
type StockListItem = components["schemas"]["StockListItemResponse"];
type ListedStock = components["schemas"]["ListedStockResponse"];
type CategoryNode = components["schemas"]["CategoryNode"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const STOCK = "/api/v1/admin/stock";
const CATEGORIES = "/api/v1/admin/categories";
const WAREHOUSES = "/api/v1/admin/warehouses";
const WAREHOUSE = { warehouseId: "0193a000-0000-7000-8000-000000000001", code: "WAW", name: "Warszawa", priority: 1, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version: 1 };

function stock(overrides: Partial<ListedStock> = {}): ListedStock {
  return { physical: 10, reserved: 4, available: 6, level: "in_stock", version: 3, updatedAt: "2026-11-02T12:30:00+00:00", ...overrides };
}

/** A product with one default variant (empty label) unless `variants` names others; `stock` is that variant's. */
function item(name: string, overrides: { stock?: ListedStock | null; variants?: StockListItem["variants"] } = {}): StockListItem {
  return {
    productId: `id-${name}`,
    name,
    image: null,
    variants: overrides.variants ?? [{ variantId: `var-${name}`, sku: "", label: "", stock: overrides.stock === undefined ? stock() : overrides.stock, matchesLevel: false, inTransit: 0, warehouse: null }],
  };
}

const tree: CategoryNode[] = [
  { id: "c-sport", name: "Sport", slug: "sport", path: "sport", version: 1, productCount: null, children: [{ id: "c-run", name: "Bieganie", slug: "bieganie", path: "sport/bieganie", version: 1, productCount: null, children: [] }] },
  { id: "c-food", name: "Jedzenie", slug: "jedzenie", path: "jedzenie", version: 1, productCount: null, children: [] },
];

interface Backend {
  pages: Record<string, StockList>;
  status?: number;
  categories?: CategoryNode[] | "error";
  warehouses?: null;
}

function serve(backend: Backend) {
  mocks.get.mockImplementation(async (path: string, options?: { params?: { query?: { after?: string } } }) => {
    if (path === WAREHOUSES) {
      return backend.warehouses === null ? { data: undefined, response: { status: 500 } } : { data: { items: [WAREHOUSE] }, response: { status: 200 } };
    }
    if (path === CATEGORIES) {
      return backend.categories === "error"
        ? { data: undefined, response: { status: 500 } }
        : { data: backend.categories ?? tree, response: { status: 200 } };
    }
    if (backend.status) {
      return { data: undefined, response: { status: backend.status } };
    }
    return { data: backend.pages[options?.params?.query?.after ?? ""], response: { status: 200 } };
  });
}

function stockQueries(): Record<string, unknown>[] {
  return mocks.get.mock.calls
    .filter(([path]) => path === STOCK)
    .map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

async function settle() {
  await vi.advanceTimersByTimeAsync(0);
  await flushPromises();
}

/** Everything is in the body: the windows are teleported there, so a query goes through the whole document. */
const page = () => new DOMWrapper(document.body);

async function mountView(roles: string[] = ["support"], address = "/inventory") {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/inventory", name: "inventory", component: empty },
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
    ],
  });
  await router.push(address);
  const wrapper = mount(InventoryView, { global: { plugins: [pinia, router] }, attachTo: document.body });
  await settle();
  return Object.assign(wrapper, { router });
}

type Mounted = Awaited<ReturnType<typeof mountView>>;

function phoneScreen() {
  vi.stubGlobal("matchMedia", (query: string) => ({
    matches: query === "(max-width: 639.98px)",
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
    addListener: () => {},
    removeListener: () => {},
  }));
}

describe("InventoryView", () => {
  let wrapper: Mounted | undefined;

  beforeEach(() => {
    mocks.post.mockReset();
    mocks.post.mockResolvedValue({ data: { id: "e-1", status: "pending" }, response: { status: 202 } });
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    mocks.get.mockReset();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.useRealTimers();
  });

  describe("„Eksportuj CSV”", () => {
    it("starts an export with the filters of the list as the API takes them, without paging", async () => {
      serve({ pages: { "": { items: [item("Bidon")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?q=tatry&sort=-name&level=low_stock");

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await settle();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "stock", filters: { level: "low_stock" } } });
      expect(wrapper.get("[data-testid=csv-export-status]").text()).toContain("Eksport dodany do kolejki.");
    });

    it("starts the export of a list scoped to a warehouse with that warehouse, like the list's query", async () => {
      serve({ pages: { "": { items: [item("Bidon")], next: null } } });
      wrapper = await mountView(["support"], `/inventory?q=tatry&warehouse=${WAREHOUSE.warehouseId}`);

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await settle();

      expect(stockQueries().at(-1)).toMatchObject({ q: "tatry", warehouseId: WAREHOUSE.warehouseId });
      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "stock", filters: { q: "tatry", warehouseId: WAREHOUSE.warehouseId } } });
    });
  });

  it("loads the first page of 10 products and shows physical, reserved, available and the level the API gave", async () => {
    serve({
      pages: {
        "": {
          items: [
            item("Bidon"),
            item("Żel", { stock: stock({ physical: 3, reserved: 3, available: 0, level: "out_of_stock" }) }),
            item("Baton", { stock: stock({ physical: 9, reserved: 4, available: 5, level: "low_stock" }) }),
          ],
          next: null,
        },
      },
    });
    wrapper = await mountView();

    expect(stockQueries()).toEqual([{ perPage: 10 }]);
    const rows = page().findAll("[data-testid=stock-row]");
    const cells = (row: (typeof rows)[number]) => ["physical", "reserved", "available", "level"].map((id) => row.get(`[data-testid=${id}]`).text());
    expect(cells(rows[0]!)).toEqual(["10", "4", "6", "Dostępny"]);
    expect(cells(rows[1]!)).toEqual(["3", "3", "0", "Niedostępny"]);
    expect(cells(rows[2]!)).toEqual(["9", "4", "5", "Ostatnie sztuki"]);
  });

  it("says in a live region that the list comes from the database when the API says it degraded, and says nothing otherwise", async () => {
    serve({ pages: { "": { items: [item("Bidon")], next: null } } });
    wrapper = await mountView();
    expect(page().get("[data-testid=degraded-notice]").text()).toBe("");
    wrapper.unmount();

    serve({ pages: { "": { items: [item("Bidon")], next: null, degraded: true } } });
    wrapper = await mountView();

    const notice = page().get("[data-testid=degraded-notice]");
    expect(notice.text()).toBe(DEGRADED_MESSAGE);
    expect(notice.attributes("aria-live")).toBe("polite");
    expect(page().findAll("[data-testid=stock-row]")).toHaveLength(1);
  });

  it("shows a card per variant with its product, stock, level and actions below 640 px, without the table", async () => {
    phoneScreen();
    serve({ pages: { "": { items: [item("Bidon")], next: null } } });
    wrapper = await mountView();

    expect(page().find("table").exists()).toBe(false);
    const card = page().get("li[data-testid=stock-row]");
    expect(["name", "variant-label", "physical", "available", "in-transit", "level"].map((id) => card.get(`[data-testid=${id}]`).text())).toEqual(["Bidon", "Wariant domyślny", "10", "6", "0", "Dostępny"]);
    expect(card.find("[data-testid=receive-stock], button").exists()).toBe(true);
    vi.unstubAllGlobals();
  });

  it("shows a row per variant under the row of its product, with the label in the 'Wariant' column", async () => {
    serve({
      pages: {
        "": {
          items: [
            item("Kajak", {
              variants: [
                { variantId: "v-green", sku: "", label: "zielony", stock: stock({ physical: 0, reserved: 0, available: 0, level: "out_of_stock" }), matchesLevel: false, inTransit: 0, warehouse: null },
                { variantId: "v-orange", sku: "", label: "pomarańczowy", stock: null, matchesLevel: false, inTransit: 0, warehouse: null },
              ],
            }),
            item("Bidon"),
          ],
          next: null,
        },
      },
    });
    wrapper = await mountView();

    const rows = page().findAll("[data-testid=stock-row]");
    expect(rows).toHaveLength(3);
    expect(page().findAll("[data-testid=product-row] [data-testid=name]").map((cell) => cell.text())).toEqual(["Kajak", "Bidon"]);
    expect(page().get("[data-testid=product-row] th").attributes("scope")).toBe("rowgroup");
    expect(page().findAll("tbody tr").map((row) => row.attributes("data-testid"))).toEqual(["product-row", "stock-row", "stock-row", "product-row", "stock-row"]);
    expect(rows.every((row) => !row.find("[data-testid=name]").exists())).toBe(true);
    expect(rows.map((row) => row.get("[data-testid=variant-label]").text())).toEqual(["zielony", "pomarańczowy", "Wariant domyślny"]);
    expect(rows.map((row) => row.get("[data-testid=physical]").text())).toEqual(["0", "—", "10"]);
    expect(page().get("thead").text()).toContain("Wariant");
  });

  describe("„W drodze”, the SKU, the thumbnail and the warehouse scope", () => {
    const variant = (overrides: Partial<StockListItem["variants"][number]> = {}): StockListItem["variants"][number] => ({
      variantId: "v-1",
      sku: "BUT-42",
      label: "42",
      stock: stock({ physical: 10, reserved: 4, available: 6 }),
      matchesLevel: false,
      inTransit: 3,
      warehouse: null,
      ...overrides,
    });
    const headers = () => wrapper!.findAll("th").map((th) => th.text());

    it("shows the units in transit, the SKU of the variant and the thumbnail of the product over all warehouses", async () => {
      const image = { alt: "Buty", variants: { webp: [{ width: 96, url: "https://img.test/a-96.webp" }] } };
      serve({ pages: { "": { items: [{ productId: "p-1", name: "Buty", image, variants: [variant()] }], next: null } } });
      wrapper = await mountView();

      expect(headers()).toEqual(expect.arrayContaining(["Zarezerwowane", "Dostępne", "W drodze", "Poziom"]));
      expect(wrapper.get("[data-testid=in-transit]").text()).toBe("3");
      expect(wrapper.get("[data-testid=variant-sku]").text()).toBe("SKU: BUT-42");
      expect(wrapper.get("[data-testid=product-image]").attributes("src")).toBe("https://img.test/a-96.webp");
      expect(stockQueries()[0]).not.toHaveProperty("warehouseId");
    });

    it("scoped to a warehouse asks for it, shows its physical units and their level and hides the reserved and the available ones", async () => {
      serve({
        pages: { "": { items: [{ productId: "p-1", name: "Buty", image: null, variants: [variant({ inTransit: 2, warehouse: { physical: 4, level: "low_stock" } })] }], next: null } },
      });
      wrapper = await mountView(["support"], "/inventory?warehouse=0193a000-0000-7000-8000-000000000001");

      expect(stockQueries()[0]).toMatchObject({ warehouseId: "0193a000-0000-7000-8000-000000000001" });
      expect(headers()).not.toContain("Zarezerwowane");
      expect(headers()).not.toContain("Dostępne");
      expect(headers()).toContain("Stan fizyczny");
      expect(wrapper.get("[data-testid=physical]").text()).toBe("4");
      expect(wrapper.get("[data-testid=in-transit]").text()).toBe("2");
      expect(wrapper.get("[data-testid=level]").text()).toBe("Niski stan");
      expect(wrapper.get("[data-testid=level-hint]").text()).toBe("Filtr poziomu jest niedostępny po wybraniu magazynu.");
    });

    it("shows the loading state, not the rows of the old scope, until the answer for a newly chosen warehouse", async () => {
      serve({ pages: { "": { items: [item("Bidon", { stock: stock({ physical: 9 }) })], next: null } } });
      wrapper = await mountView(["admin"]);
      expect(wrapper.get("[data-testid=physical]").text()).toBe("9");

      let answer: (value: unknown) => void = () => undefined;
      mocks.get.mockImplementation(async (path: string) => (path === STOCK ? new Promise((resolve) => (answer = resolve)) : { data: { items: [WAREHOUSE] }, response: { status: 200 } }));
      await wrapper.router.push(`/inventory?warehouse=${WAREHOUSE.warehouseId}`);
      await settle();

      expect(wrapper.findAll("[data-testid=stock-row]")).toHaveLength(0);
      expect(wrapper.find("[data-testid=list-loading]").exists()).toBe(true);

      answer({ data: { items: [{ productId: "p-1", name: "Bidon", image: null, variants: [variant({ warehouse: { physical: 2, level: "low_stock" } })] }], next: null }, response: { status: 200 } });
      await settle();
      expect(wrapper.get("[data-testid=physical]").text()).toBe("2");
    });

    it("drops the warehouse when a level is in the address, the level being of all warehouses", async () => {
      serve({ pages: { "": { items: [item("Bidon")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?warehouse=0193a000-0000-7000-8000-000000000001&level=low_stock");

      expect(stockQueries()[0]).toEqual({ level: "low_stock", perPage: 10 });
    });

    it("takes no scope from a warehouse in the address that is not a UUID", async () => {
      serve({ pages: { "": { items: [item("Bidon")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?warehouse=abc");

      expect(stockQueries()[0]).toEqual({ perPage: 10 });
    });

    it("says the warehouses failed to load next to the filter and loads them again", async () => {
      serve({ pages: { "": { items: [item("Bidon")], next: null } }, warehouses: null });
      wrapper = await mountView();

      expect(page().get("[data-testid=warehouse-filter-error]").text()).toContain("Nie udało się pobrać magazynów");
      serve({ pages: { "": { items: [item("Bidon")], next: null } } });
      await page().get("[data-testid=warehouse-filter-retry]").trigger("click");
      await flushPromises();
      expect(page().find("[data-testid=warehouse-filter-error]").exists()).toBe(false);
    });
  });

  it("has no actions in the row of a product: the buttons are in the rows of the variants", async () => {
    serve({ pages: { "": { items: [item("Buty", { variants: [{ variantId: "v-40", sku: "", label: "40", stock: stock(), matchesLevel: false, inTransit: 0, warehouse: null }, { variantId: "v-41", sku: "", label: "41", stock: stock(), matchesLevel: false, inTransit: 0, warehouse: null }] })], next: null } } });
    wrapper = await mountView(["admin"]);

    expect(page().get("[data-testid=product-row]").findAll("button, a")).toHaveLength(0);
    expect(page().findAll("[data-testid=stock-row]").map((row) => row.findAll("button").length)).toEqual([4, 4]);
  });

  it("shows a dash in the numbers and no level label for a variant without a stock record", async () => {
    serve({ pages: { "": { items: [item("Nowy", { stock: null })], next: null } } });
    wrapper = await mountView();

    const row = page().get("[data-testid=stock-row]");
    expect(["physical", "reserved", "available", "level"].map((id) => row.get(`[data-testid=${id}]`).text())).toEqual(["—", "—", "—", "—"]);
    expect(row.get("[data-testid=level]").attributes("data-slot")).toBeUndefined();
    expect(row.get("[data-testid=line-reserved]").text()).toBe("Zarezerwowane: —");
  });

  it("gives Zarezerwowane as a line of the cell of the variant, for a narrow screen, with its label", async () => {
    serve({ pages: { "": { items: [item("Buty")], next: null } } });
    wrapper = await mountView();

    const row = page().get("[data-testid=stock-row]");
    expect(row.get("[data-testid=line-reserved]").text()).toBe("Zarezerwowane: 4");
    expect(row.get("[data-testid=line-reserved]").classes()).toContain("lg:hidden");
    const heads = page().findAll("thead th");
    expect(heads.map((head) => head.text())).toEqual(["Wariant", "Fizycznie", "Zarezerwowane", "Dostępne", "W drodze", "Poziom", "Akcje"]);
    expect(heads[2]!.classes()).toEqual(expect.arrayContaining(["hidden", "lg:table-cell"]));
  });

  it("shows the empty state of an empty list and the way to clear the filters of a filtered one", async () => {
    serve({ pages: { "": { items: [], next: null } } });
    wrapper = await mountView();

    expect(page().findAll("[data-testid=stock-row]")).toHaveLength(0);
    expect(page().get("[data-testid=empty]").text()).toContain("Nie ma jeszcze produktów z wariantami.");
    wrapper.unmount();

    wrapper = await mountView(["support"], "/inventory?q=nic");
    expect(page().get("[data-testid=empty]").text()).toContain("Brak wyników dla wybranych filtrów.");
    expect(page().find("[data-testid=empty-clear-filters]").exists()).toBe(true);
  });

  describe("„Pokazano produkty X–Y”", () => {
    const productsPage = (prefix: string, next: string | null): StockList => ({
      items: Array.from({ length: 10 }, (_, index) =>
        item(`${prefix}${index}`, { variants: [{ variantId: `${prefix}${index}-a`, sku: "", label: "a", stock: null, matchesLevel: false, inTransit: 0, warehouse: null }, { variantId: `${prefix}${index}-b`, sku: "", label: "b", stock: null, matchesLevel: false, inTransit: 0, warehouse: null }] }),
      ),
      next,
    });

    it("counts products, not variants: the second page of 10 products is 11–20", async () => {
      serve({ pages: { "": productsPage("A", "c1"), c1: productsPage("B", null) } });
      wrapper = await mountView();
      expect(page().get("[data-testid=range]").text()).toBe("Pokazano produkty 1–10");
      expect(page().findAll("[data-testid=stock-row]")).toHaveLength(20);

      await page().get("[data-testid=next-page]").trigger("click");
      await settle();

      expect(page().get("[data-testid=range]").text()).toBe("Pokazano produkty 11–20");
    });

    it("says „z N” with the number of products of the filters, not of their variants", async () => {
      serve({ pages: { "": { ...productsPage("A", "c1"), total: { value: 1234, capped: false } }, c1: productsPage("B", null) } });
      wrapper = await mountView();
      expect(page().get("[data-testid=range]").text()).toBe("Pokazano produkty 1–10 z 1\u00a0234");

      await page().get("[data-testid=next-page]").trigger("click");
      await settle();

      expect(page().get("[data-testid=range]").text()).toBe("Pokazano produkty 11–20 z 1\u00a0234");
    });
  });

  describe("the state of the list is in the address", () => {
    it("shows the search, the category, the page size and the results of an address", async () => {
      serve({ pages: { "": { items: [item("Bidon")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?q=bidon&category=c-run&perPage=25");

      expect(stockQueries()).toEqual([{ q: "bidon", category: "c-run", perPage: 25 }]);
      expect(page().get<HTMLInputElement>("[data-testid=search]").element.value).toBe("bidon");
      expect(page().get("[data-testid=per-page]").text()).toBe("Na stronie: 25");
      expect(wrapper.getComponent(CategoryCombobox).props("modelValue")).toBe("c-run");
      expect(page().findAll("[data-testid=stock-row]")).toHaveLength(1);
      expect(page().find("[data-testid=clear-filters]").exists()).toBe(true);
    });

    it("shows the category of the address and its results (/inventory?category=<id>)", async () => {
      serve({ pages: { "": { items: [item("Baton")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?category=c-food");

      expect(stockQueries()).toEqual([{ category: "c-food", perPage: 10 }]);
      expect(wrapper.getComponent(CategoryCombobox).props("modelValue")).toBe("c-food");
      expect(page().findAll("input").map((input) => (input.element as HTMLInputElement).value)).toContain("Jedzenie");
    });

    it("filters by the category chosen from the tree, writing it to the address without a new entry of the history", async () => {
      serve({ pages: { "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } } });
      wrapper = await mountView();
      await page().get("[data-testid=next-page]").trigger("click");
      await settle();
      const position = wrapper.router.options.history.state.position;

      const filter = wrapper.getComponent(CategoryCombobox);
      expect(filter.props("nodes")).toEqual([
        { key: "c-sport", label: "Sport", children: [{ key: "c-run", label: "Bieganie", children: [] }] },
        { key: "c-food", label: "Jedzenie", children: [] },
      ]);
      expect(filter.props("label")).toBe("Kategoria");
      filter.vm.$emit("update:modelValue", "c-run");
      await settle();

      expect(stockQueries().at(-1)).toEqual({ category: "c-run", perPage: 10 });
      expect(wrapper.router.currentRoute.value.query).toEqual({ category: "c-run" });
      expect(wrapper.router.options.history.state.position, "replace, not push").toBe(position);
      expect(page().get("[data-testid=previous-page]").attributes("disabled")).toBeDefined();

      filter.vm.$emit("update:modelValue", null);
      await settle();
      expect(stockQueries().at(-1)).toEqual({ perPage: 10 });
    });

    it("searches from two characters after a pause and hints for a shorter term", async () => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView();
      const search = page().get("[data-testid=search]");

      await search.setValue("b");
      await vi.advanceTimersByTimeAsync(1000);
      expect(stockQueries()).toHaveLength(1);
      expect(page().get("[data-testid=search-hint]").text()).toContain("2 znaki");

      await search.setValue("bidon");
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(stockQueries().at(-1)).toEqual({ q: "bidon", perPage: 10 });
      expect(page().get("[data-testid=search-hint]").text()).toBe("");
    });

    it("clears the search, the filters and the page size with „Wyczyść filtry” and puts the focus in the search field", async () => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?q=bidon&perPage=50");

      await page().get("[data-testid=clear-filters]").trigger("click");
      await settle();

      expect(wrapper.router.currentRoute.value.fullPath).toBe("/inventory");
      expect(stockQueries().at(-1)).toEqual({ perPage: 10 });
      expect(page().get<HTMLInputElement>("[data-testid=search]").element.value).toBe("");
      expect(document.activeElement).toBe(page().get("[data-testid=search]").element);
    });

    it("has a Select „Poziom” with a visible label, „Wszystkie”, „Bez stanu” and „Niski stan”", async () => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView();

      const trigger = page().get<HTMLButtonElement>("[data-testid=level-filter]");
      expect(trigger.element.labels?.[0]?.textContent?.trim()).toBe("Poziom");
      expect(trigger.text()).toBe("Poziom: Wszystkie");
      trigger.element.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, ctrlKey: false }));
      await settle();
      const options = [...document.body.querySelectorAll("[role=option]")].map((option) => option.textContent?.trim());
      expect(options).toEqual(["Wszystkie", "Bez stanu", "Niski stan"]);
    });

    it("clears and disables the search and the category when a level is chosen, says why, and asks for the level alone", async () => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?q=buty&category=c-run&sort=-name");
      expect(page().get<HTMLInputElement>("[data-testid=search]").element.value).toBe("buty");
      expect(page().get("[data-testid=level-hint]").text()).toBe("");

      wrapper.findAllComponents(Select)[1]!.vm.$emit("update:modelValue", "out_of_stock");
      await settle();

      expect(stockQueries().at(-1)).toEqual({ perPage: 10, level: "out_of_stock" });
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/inventory?level=out_of_stock");
      const search = page().get<HTMLInputElement>("[data-testid=search]");
      expect(search.element.value).toBe("");
      expect(search.element.disabled).toBe(true);
      const category = page().get<HTMLInputElement>("[data-testid=category-filter] input");
      expect(category.element.disabled).toBe(true);
      const description = "Filtr poziomu nie łączy się z wyszukiwaniem ani kategorią.";
      const hint = page().get("[data-testid=level-hint]");
      expect(hint.text()).toBe(description);
      expect(hint.attributes("role")).toBe("status");
      expect(page().get("[data-testid=search-hint]").text(), "the description is read once, from the one region").toBe("");
      expect(search.attributes("aria-describedby")?.split(" ")).toContain(hint.attributes("id"));
      expect(category.attributes("aria-describedby")?.split(" ")).toContain(hint.attributes("id"));
      expect(page().get("[data-testid=level-filter]").text()).toBe("Poziom: Bez stanu");
    });

    it("enables the search and the category again when the level is dropped", async () => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?level=low_stock");
      expect(page().get<HTMLInputElement>("[data-testid=search]").element.disabled).toBe(true);
      expect(page().get("[data-testid=level-filter]").text()).toBe("Poziom: Niski stan");

      wrapper.findAllComponents(Select)[1]!.vm.$emit("update:modelValue", "all");
      await settle();

      expect(stockQueries().at(-1)).toEqual({ perPage: 10 });
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/inventory");
      expect(page().get<HTMLInputElement>("[data-testid=search]").element.disabled).toBe(false);
      expect(page().get<HTMLInputElement>("[data-testid=category-filter] input").element.disabled).toBe(false);
      expect(page().get("[data-testid=level-hint]").text()).toBe("");
    });

    it("shows „Wyczyść filtry” for a level and clears it", async () => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?level=out_of_stock");

      await page().get("[data-testid=clear-filters]").trigger("click");
      await settle();

      expect(wrapper.router.currentRoute.value.fullPath).toBe("/inventory");
      expect(page().find("[data-testid=clear-filters]").exists()).toBe(false);
    });

    it("disables the orders of the sort while a level is on, with its reason, and shows the order of the level", async () => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView(["support"], "/inventory?level=low_stock");

      expect(page().get("[data-testid=sort]").text()).toBe("Sortuj: Wg produktu");
      expect(page().get("[data-testid=sort-hint]").text()).toBe("Filtr poziomu ma własną kolejność.");
    });

    it("marks the variants at the level of the filter", async () => {
      serve({
        pages: {
          "": {
            items: [
              item("Kajak", {
                variants: [
                  { variantId: "v-green", sku: "", label: "zielony", stock: stock({ physical: 2, reserved: 2, available: 0, level: "out_of_stock" }), matchesLevel: true, inTransit: 0, warehouse: null },
                  { variantId: "v-orange", sku: "", label: "pomarańczowy", stock: stock(), matchesLevel: false, inTransit: 0, warehouse: null },
                ],
              }),
            ],
            next: null,
          },
        },
      });
      wrapper = await mountView(["support"], "/inventory?level=out_of_stock");

      const rows = page().findAll("[data-testid=stock-row]");
      expect(rows.map((row) => row.get("[data-testid=level]").attributes("data-matches-level"))).toEqual(["true", "false"]);
      expect(rows[0]!.text()).toContain("pasuje do filtra");
      expect(rows[1]!.text()).not.toContain("pasuje do filtra");
    });

    it("has a Select „Sortuj” by the name or the last change, which sets the address and asks once from the first page", async () => {
      serve({ pages: { "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } } });
      wrapper = await mountView();
      const trigger = page().get<HTMLButtonElement>("[data-testid=sort]");
      expect(trigger.element.labels?.[0]?.textContent?.trim()).toBe("Sortuj");
      expect(trigger.text()).toBe("Sortuj: Nazwa A–Z");
      await page().get("[data-testid=next-page]").trigger("click");
      await settle();

      wrapper.findAllComponents(Select)[2]!.vm.$emit("update:modelValue", "-updatedAt");
      await settle();

      expect(stockQueries().at(-1)).toEqual({ perPage: 10, sort: "-updatedAt" });
      expect(stockQueries().filter((query) => query.sort === "-updatedAt")).toHaveLength(1);
      expect(page().get("[data-testid=page-number]").text()).toBe("Strona 1");
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/inventory?sort=-updatedAt");
      expect(page().get("[data-testid=sort]").text()).toBe("Sortuj: Ostatnio zmienione");
      expect(page().findAll("th[aria-sort]"), "the name is in the row of the group, not in a column").toHaveLength(0);
    });

  });

  describe("the actions of a row", () => {
    it("names the buttons with the product and the variant, and the default variant with the product only", async () => {
      serve({ pages: { "": { items: [item("Namiot", { variants: [{ variantId: "v-g", sku: "", label: "zielony", stock: stock(), matchesLevel: false, inTransit: 0, warehouse: null }] }), item("Bidon")], next: null } } });
      wrapper = await mountView(["warehouse"]);

      const names = (testid: string) => page().findAll(`[data-testid=${testid}]`).map((button) => button.attributes("aria-label"));
      expect(names("receive-stock")).toEqual(["Przyjęcie: Namiot / zielony", "Przyjęcie: Bidon"]);
      expect(names("correct-stock")).toEqual(["Korekta: Namiot / zielony", "Korekta: Bidon"]);
      expect(names("show-history")).toEqual(["Historia: Namiot / zielony", "Historia: Bidon"]);
    });

    it.each([["admin"], ["warehouse"]] as const)("offers Przyjęcie and Korekta to %s", async (role) => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView([role]);

      expect(page().find("[data-testid=receive-stock]").exists()).toBe(true);
      expect(page().find("[data-testid=correct-stock]").exists()).toBe(true);
      expect(page().find("[data-testid=show-history]").exists()).toBe(true);
    });

    it.each([[["support"]], [["marketing"]], [[]]] as string[][][])("offers only Historia to the roles %j", async (roles) => {
      serve({ pages: { "": { items: [item("A")], next: null } } });
      wrapper = await mountView(roles);

      expect(page().find("[data-testid=receive-stock]").exists()).toBe(false);
      expect(page().find("[data-testid=correct-stock]").exists()).toBe(false);
      expect(page().find("[data-testid=show-history]").exists()).toBe(true);
    });
  });

  describe("errors of the list", () => {
    it("still lists the stock when the category tree cannot be loaded, and says the filter is unavailable", async () => {
      serve({ pages: { "": { items: [item("A")], next: null } }, categories: "error" });
      wrapper = await mountView();

      expect(page().findAll("[data-testid=stock-row]")).toHaveLength(1);
      expect(page().get("[data-testid=categories-error]").text()).toContain("kategorii");
    });
  });
});

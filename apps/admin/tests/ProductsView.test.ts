import { flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import CategoryCombobox from "@/components/CategoryCombobox.vue";
import { DEGRADED_MESSAGE } from "@/components/list/DegradedNotice.vue";
import { Select } from "@/components/ui/select";
import { SEARCH_DEBOUNCE_MS } from "@/products/useProductList";
import { useAuthStore } from "@/stores/auth";
import ProductsView from "@/views/ProductsView.vue";
import type { WithOptionalTotal } from "./listPage";

type ProductList = WithOptionalTotal<components["schemas"]["ProductListResponse"]>;
type ProductListItem = components["schemas"]["ProductListItemResponse"];
type CategoryNode = components["schemas"]["CategoryNode"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const PRODUCTS = "/api/v1/admin/products";
const CATEGORIES = "/api/v1/admin/categories";

const tree: CategoryNode[] = [{ id: "c-sport", name: "Sport", slug: "sport", path: "sport", version: 1, productCount: null, children: [] }];

function item(name: string, overrides: Partial<ProductListItem> = {}): ProductListItem {
  return {
    id: `id-${name}`,
    publicId: 4711,
    name,
    slug: name.toLowerCase(),
    status: "published",
    code: "P-1",
    mainCategory: { id: "c-sport", name: "Sport" },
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

/** A full page of 25 products, so that „Pokazano X–Y” has a range to show. */
function fullPage(prefix: string, next: string | null): ProductList {
  return { items: Array.from({ length: 25 }, (_, index) => item(`${prefix}${index}`)), next };
}

const DASHBOARD = "/api/v1/admin/dashboard";
const count = (value: number) => ({ value, capped: false });
const dashboardData = {
  catalog: { productCount: { value: 191, estimated: true }, categoryCount: 36 },
  queues: { productsWithoutImages: count(7), outOfStockVariants: count(12), lowStockVariants: count(30) },
};

function serve(pages: Record<string, ProductList>, status?: number, categories: CategoryNode[] | number = tree, dashboard: unknown = dashboardData) {
  mocks.get.mockImplementation(async (path: string, options?: { params?: { query?: { after?: string } } }) => {
    if (path === DASHBOARD) {
      return dashboard === "fail" ? { data: undefined, response: { status: 500 } } : { data: dashboard, response: { status: 200 } };
    }
    if (path === CATEGORIES) {
      return typeof categories === "number" ? { data: undefined, response: { status: categories } } : { data: categories, response: { status: 200 } };
    }
    if (status) {
      return { data: undefined, response: { status } };
    }
    return { data: pages[options?.params?.query?.after ?? ""], response: { status: 200 } };
  });
}

function productQueries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.filter(([path]) => path === PRODUCTS).map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

async function settle() {
  await vi.advanceTimersByTimeAsync(0);
  await flushPromises();
}

async function mountView(roles: string[] = ["admin"], address = "/products") {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/products", name: "products", component: empty },
      { path: "/products/new", name: "product-new", component: empty },
      { path: "/products/:id", name: "product", component: empty },
      { path: "/products/:id/edit", name: "product-edit", component: empty },
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
    ],
  });
  await router.push(address);
  const wrapper = mount(ProductsView, { global: { plugins: [pinia, router] }, attachTo: document.body });
  await settle();
  return Object.assign(wrapper, { router });
}

type Mounted = Awaited<ReturnType<typeof mountView>>;

const IMAGE = {
  alt: "Buty",
  size: "thumbnail",
  aspectRatio: "1:1",
  variants: { webp: [{ width: 96, url: "https://img.test/buty-96.webp" }] },
};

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

describe("ProductsView", () => {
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
    it.each([["admin"], ["marketing"], ["support"], ["warehouse"]] as const)("starts for the %s an export with the search, the filters and the order of the list, without paging", async (role) => {
      serve({ "": { items: [item("Buty")], next: null } });
      wrapper = await mountView([role], "/products?q=buty&category=c-sport&status=draft&images=none&sort=-updatedAt&perPage=50");

      await wrapper.get("[data-export=products] [data-testid=csv-export]").trigger("click");
      await settle();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "products", filters: { q: "buty", category: "c-sport", status: "draft", images: "none", sort: "-updatedAt" } } });
      expect(wrapper.get("[data-export=products] [data-testid=csv-export-status]").text()).toContain("Eksport dodany do kolejki.");
    });

    it("starts „Eksportuj ceny” with the search, every filter and the order of the list, like the export of products", async () => {
      serve({ "": { items: [item("Buty")], next: null } });
      wrapper = await mountView(["marketing"], "/products?q=buty&category=c-sport&status=draft&images=none&sort=-updatedAt&perPage=50");

      const button = wrapper.get("[data-export=prices] [data-testid=csv-export]");
      expect(button.text()).toContain("Eksportuj ceny");
      await button.trigger("click");
      await settle();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "prices", filters: { q: "buty", category: "c-sport", status: "draft", images: "none", sort: "-updatedAt" } } });
    });

    it("hides „Eksportuj ceny” for a staff member without a role that may export prices", async () => {
      serve({ "": { items: [item("Buty")], next: null } });
      wrapper = await mountView([], "/products");

      expect(wrapper.find("[data-export=prices]").exists()).toBe(false);
    });
  });

  const statusSelect = () => wrapper!.findAllComponents(Select)[0]!;
  const availabilitySelect = () => wrapper!.findAllComponents(Select)[1]!;
  const imagesSelect = () => wrapper!.findAllComponents(Select)[2]!;
  const perPageSelect = () => wrapper!.findAllComponents(Select)[4]!;

  describe("a list read from the database", () => {
    it("says in a live region that the list comes from the database when the API says it degraded, and says nothing otherwise", async () => {
      serve({ "": { items: [item("Buty")], next: null } });
      wrapper = await mountView();
      expect(wrapper.get("[data-testid=degraded-notice]").text()).toBe("");
      wrapper.unmount();

      serve({ "": { items: [item("Buty")], next: null, degraded: true } });
      wrapper = await mountView();

      const notice = wrapper.get("[data-testid=degraded-notice]");
      expect(notice.text()).toBe(DEGRADED_MESSAGE);
      expect(notice.attributes("aria-live")).toBe("polite");
      expect(wrapper.findAll("[data-testid=product-row]")).toHaveLength(1);
    });
  });

  describe("the filter of the images", () => {
    const one = { "": { items: [item("Buty")], next: null } };

    it("has a Select „Zdjęcia” with a visible label, „Wszystkie” and „Bez zdjęć”", async () => {
      serve(one);
      wrapper = await mountView();

      const images = wrapper.get<HTMLButtonElement>("[data-testid=images-filter]");
      expect(images.element.labels?.[0]?.textContent?.trim()).toBe("Zdjęcia");
      expect(images.text()).toBe("Zdjęcia");
      images.element.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, ctrlKey: false }));
      await settle();
      const options = [...document.body.querySelectorAll("[role=option]")].map((option) => option.textContent?.trim());
      expect(options).toEqual(["Wszystkie", "Bez zdjęć"]);
    });

    it("asks for the products without images, writes it to the address and shows „Wyczyść filtry”", async () => {
      serve(one);
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=clear-filters]").exists()).toBe(false);

      imagesSelect().vm.$emit("update:modelValue", "none");
      await settle();

      expect(productQueries().at(-1)).toEqual({ images: "none" });
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/products?images=none");
      expect(wrapper.get("[data-testid=images-filter]").text()).toBe("Bez zdjęć");
      expect(wrapper.find("[data-testid=clear-filters]").exists()).toBe(true);

      imagesSelect().vm.$emit("update:modelValue", "all");
      await settle();
      expect(productQueries().at(-1)).toEqual({});
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/products");
    });

    it("opens the list already filtered by the address (the link of the dashboard)", async () => {
      serve(one);
      wrapper = await mountView(["admin"], "/products?images=none");

      expect(productQueries()).toEqual([{ images: "none" }]);
      expect(wrapper.get("[data-testid=images-filter]").text()).toBe("Bez zdjęć");
    });
  });

  describe("the sort", () => {
    const head = (title: string) => wrapper!.findAll("th").find((th) => th.text() === title)!;
    const one = { "": { items: [item("Buty")], next: null } };

    it("has the Select „Sortuj” in the row of the filters that sets the order, besides the sorting headers", async () => {
      serve(one);
      wrapper = await mountView();

      const sort = wrapper.get("[data-testid=sort]");
      expect(sort.text()).toBe("Sortuj");
      expect(sort.attributes("aria-label")).toBeUndefined();
      wrapper.findAllComponents(Select)[3]!.vm.$emit("update:modelValue", "-updatedAt");
      await settle();

      expect(productQueries().at(-1)).toEqual({ sort: "-updatedAt" });
      expect(wrapper.get("[data-testid=sort]").text()).toBe("Ostatnio zmienione");
      expect(wrapper.get("[data-testid=sort]").attributes("aria-label")).toBe("Sortuj: Ostatnio zmienione");
      expect(wrapper.find("[data-testid=sort-product]").exists()).toBe(true);
    });

    it("has the order in the filter panel of the grid", async () => {
      serve(one);
      wrapper = await mountView(["admin"], "/products?view=grid");
      await wrapper.get("[data-testid=open-filters]").trigger("click");
      await settle();

      wrapper.findAllComponents(Select).find((select) => select.props("modelValue") === "name")!.vm.$emit("update:modelValue", "price");
      await settle();

      expect(productQueries().at(-1)).toEqual({ sort: "price", imageSize: "listing" });
      expect(document.body.querySelector("[data-testid=panel-sort]")?.textContent).toContain("Cena rosnąco");
    });

    it("sets the sort in the address with one request from the first page, and marks the sorted column with aria-sort", async () => {
      serve({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } });
      wrapper = await mountView();
      expect(head("Produkt").attributes("aria-sort")).toBe("ascending");
      await wrapper.get("[data-testid=next-page]").trigger("click");
      await settle();

      await wrapper.get("[data-testid=sort-updated]").trigger("click");
      await settle();

      expect(productQueries().at(-1)).toEqual({ sort: "-updatedAt" });
      expect(productQueries().filter((query) => query.sort === "-updatedAt")).toHaveLength(1);
      expect(wrapper.get("[data-testid=page-number]").text()).toBe("Strona 1");
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/products?sort=-updatedAt");
      expect(head("Ostatnia zmiana").attributes("aria-sort")).toBe("descending");
      expect(head("Produkt").attributes("aria-sort")).toBeUndefined();

      await wrapper.get("[data-testid=sort-updated]").trigger("click");
      await settle();
      expect(head("Ostatnia zmiana").attributes("aria-sort")).toBe("ascending");

      // The name: the first press is A–Z, the next Z–A.
      await wrapper.get("[data-testid=sort-product]").trigger("click");
      await settle();
      expect(productQueries().at(-1)).toEqual({});
      await wrapper.get("[data-testid=sort-product]").trigger("click");
      await settle();
      expect(productQueries().at(-1)).toEqual({ sort: "-name" });
      expect(head("Produkt").attributes("aria-sort")).toBe("descending");
    });

    it("sorts by the price, lowest first and then highest first", async () => {
      serve(one);
      wrapper = await mountView();

      await wrapper.get("[data-testid=sort-price]").trigger("click");
      await settle();
      expect(productQueries().at(-1)).toEqual({ sort: "price" });
      expect(head("Cena").attributes("aria-sort")).toBe("ascending");
      await wrapper.get("[data-testid=sort-price]").trigger("click");
      await settle();
      expect(productQueries().at(-1)).toEqual({ sort: "-price" });
    });

    it("applies a sort that the address brings from outside with one request", async () => {
      serve(one);
      wrapper = await mountView();
      mocks.get.mockClear();

      await wrapper.router.push("/products?sort=updatedAt");
      await settle();

      expect(productQueries()).toEqual([{ sort: "updatedAt" }]);
      expect(head("Ostatnia zmiana").attributes("aria-sort")).toBe("ascending");
    });
  });

  describe("the rows", () => {
    it("shows a card per product with the name, the status, the availability, the price and the actions below 640 px, without the table", async () => {
      phoneScreen();
      serve({ "": { items: [item("Buty", { status: "published", purchasable: true, price: { from: 19900, to: 19900 } })], next: null } });
      wrapper = await mountView();

      expect(wrapper.find("table").exists()).toBe(false);
      const card = wrapper.get("li[data-testid=product-row]");
      expect(["product-link", "product-status", "product-availability"].map((id) => card.get(`[data-testid=${id}]`).text())).toEqual(["Buty", "Opublikowany", "Dostępny"]);
      expect(card.get("[data-testid=product-price]").text()).toMatch(/^199,00\szł$/);
      expect(card.findAll("a").map((link) => link.attributes("aria-label")).filter(Boolean)).toContain("Edytuj: Buty");
      vi.unstubAllGlobals();
    });

    it("shows a row per product with the thumbnail, the linked name, the brand, the code, the category, the availability, the price, the variants, the rating, the status and the dates", async () => {
      serve({
        "": {
          items: [
            item("Buty", {
              variantCount: 3,
              image: IMAGE,
              status: "published",
              brand: "Halny",
              purchasable: true,
              price: { from: 19900, to: 24900 },
              rating: { average: 4.7, count: 128 },
              publishedAt: "2026-10-20T09:00:00+00:00",
            }),
            item("Szkic", { status: "draft" }),
          ],
          next: null,
        },
      });
      wrapper = await mountView();

      const rows = wrapper.findAll("[data-testid=product-row]");
      expect(rows).toHaveLength(2);
      expect(rows[0]!.get("[data-testid=product-image]").attributes("src")).toBe("https://img.test/buty-96.webp");
      expect(rows[0]!.get("[data-testid=product-link]").text()).toBe("Buty");
      expect(rows[0]!.get("[data-testid=product-link]").attributes("href")).toBe("/products/id-Buty");
      expect(rows[0]!.get("[data-testid=product-brand]").text()).toBe("Halny");
      expect(rows[0]!.get("[data-testid=product-code]").text()).toBe("P-1");
      expect(rows[0]!.get("[data-testid=product-code]").attributes("title")).toBe("P-1");
      expect(wrapper.find("[data-testid=product-stats]").exists()).toBe(true);
      expect(rows[0]!.get("[data-testid=product-availability]").text()).toBe("Dostępny");
      expect(rows[0]!.get("[data-testid=product-price]").text()).toBe("199,00–249,00\u00a0zł");
      expect(rows[0]!.get("[data-testid=product-rating]").text()).toContain("(128)");
      expect(rows[0]!.text()).toContain("Ocena: 4,7 (128)");
      expect(rows[0]!.get("[data-testid=product-published]").text()).toContain("20.10.2026");
      expect(rows[0]!.get("[data-testid=product-category]").text()).toBe("Sport");
      expect(rows[0]!.get("[data-testid=variant-count]").text()).toBe("3");
      expect(rows[0]!.get("[data-testid=product-status]").text()).toBe("Opublikowany");
      expect(rows[0]!.get("[data-testid=product-updated]").text()).toBe("01.11.2026, 13:30:00");
      expect(rows[1]!.get("[data-testid=product-status]").text()).toBe("Szkic");
      // What the product does not have is a dash, never a zero.
      expect(rows[1]!.find("[data-testid=product-brand]").exists()).toBe(false);
      expect(rows[1]!.get("[data-testid=product-availability]").text()).toBe("Niedostępny");
      expect(rows[1]!.get("[data-testid=product-price]").text()).toBe("—");
      expect(rows[1]!.get("[data-testid=product-rating]").text()).toBe("—");
      expect(rows[1]!.get("[data-testid=product-published]").text()).toBe("—");
    });

    it("shows a placeholder of the same size for a product without a photo", async () => {
      serve({ "": { items: [item("Buty", { image: IMAGE }), item("Bidon")], next: null } });
      wrapper = await mountView();

      const rows = wrapper.findAll("[data-testid=product-row]");
      expect(rows[0]!.find("[data-testid=product-placeholder]").exists()).toBe(false);
      const placeholder = rows[1]!.get("[data-testid=product-placeholder]");
      expect(rows[1]!.find("[data-testid=product-image]").exists()).toBe(false);
      expect(placeholder.classes()).toContain("size-10.5");
      expect(rows[0]!.get("[data-testid=product-image]").classes()).toContain("size-10.5");
    });

    it("shows the date of the last change with the time, seconds included, under it", async () => {
      serve({ "": { items: [item("Buty")], next: null } });
      wrapper = await mountView();

      const spans = wrapper.get("[data-testid=product-updated]").findAll("span");
      expect(spans[0]!.text()).toBe("01.11.2026");
      expect(spans.at(-1)!.text()).toBe("13:30:00");
    });

    it("names the actions with the product, with a tooltip, and previews only a published product in the store", async () => {
      serve({ "": { items: [item("Buty", { slug: "buty-trailowe" }), item("Szkic", { status: "draft" })], next: null } });
      wrapper = await mountView();

      const rows = wrapper.findAll("[data-testid=product-row]");
      expect(rows[0]!.get("[data-testid=action-view]").attributes("aria-label")).toBe("Zobacz: Buty");
      expect(rows[0]!.get("[data-testid=action-view]").attributes("href")).toBe("/products/id-Buty");
      const edit = rows[0]!.get("[data-testid=action-edit]");
      expect(edit.attributes("aria-label")).toBe("Edytuj: Buty");
      expect(edit.attributes("href")).toBe("/products/id-Buty/edit");
      const preview = rows[0]!.get("[data-testid=action-preview]");
      expect(preview.attributes("href")).toBe("http://store.test/p4711-buty-trailowe");
      expect(preview.attributes("target")).toBe("_blank");
      expect(preview.attributes("rel")).toBe("noopener");
      expect(preview.attributes("aria-label")).toContain("Podgląd w sklepie: Buty");
      expect(rows[1]!.get("[data-testid=action-edit]").attributes("aria-label")).toBe("Edytuj: Szkic");
      expect(rows[1]!.find("[data-testid=action-preview]").exists()).toBe(false);
    });

    // The warehouse changes stocks: its action opens the form read-only for the card „Ceny i stany”.
    it.each([
      ["admin", "Edytuj: Buty"],
      ["marketing", "Edytuj: Buty"],
      ["support", null],
      ["warehouse", "Zmień stany: Buty"],
    ] as const)("%s has the edit action: %s, and every role keeps the linked name and the preview", async (role, edit) => {
      serve({ "": { items: [item("Buty", { slug: "buty-trailowe" })], next: null } });
      wrapper = await mountView([role]);

      const row = wrapper.get("[data-testid=product-row]");
      const action = row.find("[data-testid=action-edit]");
      expect(action.exists() ? action.attributes("aria-label") : null).toBe(edit);
      expect(row.find("[data-testid=action-view]").exists()).toBe(true);
      expect(row.get("[data-testid=product-link]").attributes("href")).toBe("/products/id-Buty");
      expect(row.get("[data-testid=action-preview]").attributes("href")).toBe("http://store.test/p4711-buty-trailowe");
    });

    it("keeps the category and the last change as lines of the main cell for the narrow screens", async () => {
      serve({ "": { items: [item("Buty")], next: null } });
      wrapper = await mountView();

      const main = wrapper.get("[data-testid=product-row]").findAll("td")[0]!;
      expect(main.get("[data-testid=line-category]").text()).toBe("Kategoria: Sport");
      expect(main.get("[data-testid=line-category]").classes()).toContain("xl:hidden");
      expect(main.get("[data-testid=line-updated]").text()).toBe("Ostatnia zmiana: 01.11.2026, 13:30:00");
      expect(main.get("[data-testid=line-updated]").classes()).toContain("2xl:hidden");
      expect(main.get("[data-testid=line-code]").text()).toBe("Kod: P-1");
      expect(main.get("[data-testid=line-code]").classes()).toContain("min-[900px]:hidden");
      const heads = wrapper.findAll("th");
      expect(heads.map((head) => head.text())).toEqual([
        "Produkt",
        "Kod",
        "Kategoria",
        "Dostępność",
        "Cena",
        "Warianty",
        "Ocena",
        "Status",
        "Opublikowano",
        "Ostatnia zmiana",
        "Akcje",
      ]);
      expect(heads[1]!.classes()).toContain("min-[900px]:table-cell");
      expect(heads[2]!.classes()).toContain("xl:table-cell");
      expect(heads[9]!.classes()).toContain("2xl:table-cell");
      expect(heads[10]!.classes()).toEqual(expect.arrayContaining(["sticky", "right-0"]));
    });

    it("scrolls in a region named by the list", async () => {
      serve({ "": { items: [item("Buty")], next: null } });
      wrapper = await mountView();

      const region = wrapper.get("[role=region]");
      expect(region.attributes("aria-label")).toBe("Lista produktów");
      expect(region.attributes("tabindex")).toBe("0");
    });
  });

  describe("the add button", () => {
    it.each([
      ["admin", true],
      ["marketing", true],
      ["support", false],
      ["warehouse", false],
    ] as const)("%s sees the add button: %s", async (role, visible) => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView([role]);

      const button = wrapper.find("[data-testid=add-product]");
      expect(button.exists()).toBe(visible);
      if (visible) {
        expect(button.text()).toContain("Dodaj produkt");
        expect(button.attributes("href")).toBe("/products/new");
      }
    });
  });

  describe("the toolbar", () => {
    it("filters by status, by category and by search, each from the first page", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView();

      statusSelect().vm.$emit("update:modelValue", "draft");
      await settle();
      expect(productQueries().at(-1)).toEqual({ status: "draft" });

      wrapper.getComponent(CategoryCombobox).vm.$emit("update:modelValue", "c-sport");
      await settle();
      expect(productQueries().at(-1)).toEqual({ category: "c-sport", status: "draft" });

      await wrapper.get("[data-testid=search]").setValue("buty");
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(productQueries().at(-1)).toEqual({ q: "buty", category: "c-sport", status: "draft" });

      statusSelect().vm.$emit("update:modelValue", "all");
      await settle();
      expect(productQueries().at(-1)).toEqual({ q: "buty", category: "c-sport" });
    });

    it("has a category field with a visible label, and an accessible status field with the three statuses", async () => {
      serve({ "": { items: [], next: null } });
      wrapper = await mountView();

      const category = wrapper.getComponent(CategoryCombobox);
      expect(category.props("label")).toBe("Kategoria");
      const status = wrapper.get<HTMLButtonElement>("[data-testid=status-filter]");
      expect(status.element.labels?.[0]?.textContent?.trim()).toBe("Status");
      expect(status.text()).toBe("Status");
      expect(status.attributes("aria-label")).toBeUndefined();

      status.element.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, ctrlKey: false }));
      await settle();
      const options = [...document.body.querySelectorAll("[role=option]")].map((option) => option.textContent?.trim());
      expect(options).toEqual(["Wszystkie", "Szkice", "Opublikowane"]);
    });

    it("hints that a search needs two characters, in a status region", async () => {
      serve({ "": { items: [], next: null } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=search]").setValue("a");

      const hint = wrapper.get("[data-testid=search-hint]");
      expect(hint.text()).toContain("2 znaki");
      expect(hint.attributes("role")).toBe("status");
    });

    it("tells that the filter of categories is not available when the tree did not load, and keeps the list", async () => {
      serve({ "": { items: [item("A")], next: null } }, undefined, 500);
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=categories-error]").text()).toContain("Filtr kategorii jest niedostępny");
      expect(wrapper.findAll("[data-testid=product-row]")).toHaveLength(1);
    });

    it("shows „Wyczyść filtry” only while a filter or a search is set", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=clear-filters]").exists()).toBe(false);

      statusSelect().vm.$emit("update:modelValue", "draft");
      await settle();
      expect(wrapper.find("[data-testid=clear-filters]").exists()).toBe(true);
    });

    it("clears the filters, the search and the page size with „Wyczyść filtry” and puts the focus in the search", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView(["admin"], "/products?q=buty&status=draft&perPage=10");
      expect(productQueries()).toEqual([{ q: "buty", status: "draft", perPage: 10 }]);

      await wrapper.get("[data-testid=clear-filters]").trigger("click");
      await settle();

      expect(wrapper.router.currentRoute.value.fullPath).toBe("/products");
      expect(productQueries().at(-1)).toEqual({});
      expect(wrapper.get<HTMLInputElement>("[data-testid=search]").element.value).toBe("");
      expect(document.activeElement).toBe(wrapper.get("[data-testid=search]").element);
    });
  });

  describe("the address", () => {
    it("shows the search, the filters and the page size of the address, with one request", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView(["admin"], "/products?q=buty&category=c-sport&status=published&perPage=10");

      expect(productQueries()).toEqual([{ q: "buty", category: "c-sport", status: "published", perPage: 10 }]);
      expect(wrapper.get<HTMLInputElement>("[data-testid=search]").element.value).toBe("buty");
      expect(statusSelect().text()).toBe("Opublikowane");
      expect(wrapper.get("[data-testid=status-filter]").attributes("aria-label")).toBe("Status: Opublikowane");
      expect(perPageSelect().text()).toBe("10");
      expect(wrapper.get<HTMLInputElement>("[role=combobox]").element.value).toBe("Sport");
    });

    it("writes a change of the filter to the address without a new history entry", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView();
      const push = vi.spyOn(wrapper.router, "push");
      const replace = vi.spyOn(wrapper.router, "replace");

      statusSelect().vm.$emit("update:modelValue", "draft");
      await settle();

      expect(replace).toHaveBeenCalledTimes(1);
      expect(push).not.toHaveBeenCalled();
      expect(wrapper.router.currentRoute.value.query).toEqual({ status: "draft" });
    });

    it("skips a category that does not exist", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView(["admin"], "/products?category=gone");

      expect(productQueries()).toEqual([{}]);
      expect(wrapper.router.currentRoute.value.query).toEqual({});
    });

    it("follows the search of the topbar while the list is open, from the first page, with one request", async () => {
      serve({ "": { items: [item("A")], next: "c1" }, c1: { items: [item("B")], next: null } });
      wrapper = await mountView();
      await wrapper.get("[data-testid=next-page]").trigger("click");
      await settle();
      mocks.get.mockClear();

      await wrapper.router.push({ path: "/products", query: { q: "buty" } });
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();

      expect(productQueries()).toEqual([{ q: "buty" }]);
      expect(wrapper.get<HTMLInputElement>("[data-testid=search]").element.value).toBe("buty");
      expect(wrapper.get("[data-testid=page-number]").text()).toBe("Strona 1");
    });

    it("keeps typing in the search field when the echo of its own write reaches the address late", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView();
      // A slow navigation: the echo of the write comes only after the staff member typed on.
      wrapper.router.beforeEach(() => new Promise<void>((resolve) => setTimeout(resolve, 50)));

      await wrapper.get("[data-testid=search]").setValue("buty");
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS);
      await wrapper.get("[data-testid=search]").setValue("buty trail");
      await vi.advanceTimersByTimeAsync(60);
      await settle();

      expect(wrapper.router.currentRoute.value.query).toEqual({ q: "buty" });
      expect(wrapper.get<HTMLInputElement>("[data-testid=search]").element.value).toBe("buty trail");

      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(productQueries().at(-1)).toEqual({ q: "buty trail" });
    });

    it("changes the page size from the first page", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView();

      perPageSelect().vm.$emit("update:modelValue", "10");
      await settle();

      expect(productQueries().at(-1)).toEqual({ perPage: 10 });
      expect(wrapper.router.currentRoute.value.query).toEqual({ perPage: "10" });
    });
  });

  describe("the footer", () => {
    it("says „z N” with the total of the first page on every page and „z ponad 10 000” when the count is capped", async () => {
      serve({ "": { ...fullPage("A", "c1"), total: { value: 1234, capped: false } }, c1: fullPage("B", null) });
      wrapper = await mountView();
      expect(wrapper.get("[data-testid=range]").text()).toBe("Pokazano 1–25 z 1\u00a0234");

      await wrapper.get("[data-testid=next-page]").trigger("click");
      await settle();
      expect(wrapper.get("[data-testid=range]").text()).toBe("Pokazano 26–50 z 1\u00a0234");
      wrapper.unmount();

      serve({ "": { ...fullPage("A", null), total: { value: 10_000, capped: true } } });
      wrapper = await mountView();
      expect(wrapper.get("[data-testid=range]").text()).toBe("Pokazano 1–25 z ponad 10\u00a0000");
    });


    it("pages with the cursor stack and numbers the rows: „Pokazano 26–50” on the second page of 25", async () => {
      serve({ "": fullPage("A", "c1"), c1: fullPage("B", null) });
      wrapper = await mountView();
      expect(wrapper.get("[role=status][data-testid=range]").text()).toBe("Pokazano 1–25");

      await wrapper.get("[data-testid=next-page]").trigger("click");
      await settle();
      expect(wrapper.get("[data-testid=product-link]").text()).toBe("B0");
      expect(wrapper.get("[data-testid=page-number]").text()).toBe("Strona 2");
      expect(wrapper.get("[data-testid=range]").text()).toBe("Pokazano 26–50");

      await wrapper.get("[data-testid=previous-page]").trigger("click");
      await settle();
      expect(wrapper.get("[data-testid=product-link]").text()).toBe("A0");
      expect(productQueries()).toEqual([{}, { after: "c1" }, {}]);
    });

    it("keeps the focus on „Następna strona” after the move, and moves it to „Poprzednia strona” on the last page", async () => {
      serve({ "": fullPage("A", "c1"), c1: fullPage("B", "c2"), c2: fullPage("C", null) });
      wrapper = await mountView();
      const next = wrapper.get<HTMLButtonElement>("[data-testid=next-page]");
      next.element.focus();

      await next.trigger("click");
      await settle();
      expect(document.activeElement).toBe(next.element);

      await next.trigger("click");
      await settle();
      expect(next.element.disabled).toBe(true);
      expect(document.activeElement).toBe(wrapper.get("[data-testid=previous-page]").element);
    });

    it("has no pager for a list without rows", async () => {
      serve({ "": { items: [], next: null } });
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=next-page]").exists()).toBe(false);
    });
  });

  describe("the empty states", () => {
    it.each([
      ["admin", true],
      ["marketing", true],
      ["support", false],
    ] as const)("says there are no products yet, with the add button for %s: %s", async (role, visible) => {
      serve({ "": { items: [], next: null } });
      wrapper = await mountView([role]);

      expect(wrapper.get("[data-testid=empty]").text()).toContain("Nie ma jeszcze produktów.");
      expect(wrapper.get("[data-testid=empty]").find("[data-testid=empty-add-product]").exists()).toBe(visible);
    });

    it("gives the actions of the empty state their own test ids, so that no id is on the page twice", async () => {
      serve({ "": { items: [], next: null } });
      wrapper = await mountView();
      expect(wrapper.findAll("[data-testid=add-product]")).toHaveLength(1);
      expect(wrapper.findAll("[data-testid=empty-add-product]")).toHaveLength(1);
      wrapper.unmount();

      wrapper = await mountView(["admin"], "/products?status=draft");
      expect(wrapper.findAll("[data-testid=clear-filters]")).toHaveLength(1);
      expect(wrapper.findAll("[data-testid=empty-clear-filters]")).toHaveLength(1);
    });

    it("says there are no results for the filters, with „Wyczyść filtry”", async () => {
      serve({ "": { items: [], next: null } });
      wrapper = await mountView(["admin"], "/products?status=draft");

      const empty = wrapper.get("[data-testid=empty]");
      expect(empty.text()).toContain("Brak wyników dla wybranych filtrów.");
      expect(empty.text()).not.toContain("Nie ma jeszcze produktów.");
      expect(empty.find("[data-testid=empty-add-product]").exists()).toBe(false);

      await empty.get("[data-testid=empty-clear-filters]").trigger("click");
      await settle();
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/products");
      expect(document.activeElement).not.toBe(document.body);
    });
  });

  describe("an empty page after the first", () => {
    it("keeps the pager and says the page is empty, not that there are no products, so that the staff member can go back", async () => {
      serve({ "": fullPage("A", "c1"), c1: { items: [], next: null } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=next-page]").trigger("click");
      await settle();

      expect(wrapper.get("[data-testid=empty]").text()).toBe("Na tej stronie nie ma już wyników.");
      expect(wrapper.find("[data-testid=empty-add-product]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=empty-clear-filters]").exists()).toBe(false);
      expect(wrapper.get("[data-testid=page-number]").text()).toBe("Strona 2");
      expect(wrapper.get<HTMLButtonElement>("[data-testid=next-page]").element.disabled).toBe(true);

      await wrapper.get("[data-testid=previous-page]").trigger("click");
      await settle();
      expect(wrapper.findAll("[data-testid=product-row]")).toHaveLength(25);
      expect(wrapper.get("[data-testid=page-number]").text()).toBe("Strona 1");
    });
  });

  describe("the errors", () => {
    it("shows only the alert, without rows and pager, when the list fails, and a retry brings the rows (#251 F10)", async () => {
      serve({}, 500);
      wrapper = await mountView();

      const alert = wrapper.get("[data-testid=list-error]");
      expect(alert.attributes("role")).toBe("alert");
      expect(alert.text()).toContain("HTTP 500");
      expect(wrapper.find("table").exists()).toBe(false);
      expect(wrapper.find("[data-testid=next-page]").exists()).toBe(false);

      serve({ "": { items: [item("A")], next: null } });
      await wrapper.get("[data-testid=retry]").trigger("click");
      await settle();
      expect(wrapper.find("[data-testid=list-error]").exists()).toBe(false);
      expect(wrapper.get("[data-testid=product-link]").text()).toBe("A");
    });

    it("hides the rows of the old query when a change of the filter fails (#251 F10)", async () => {
      serve({ "": { items: [item("A")], next: "c1" } });
      wrapper = await mountView();
      expect(wrapper.findAll("[data-testid=product-row]")).toHaveLength(1);

      serve({}, 500);
      statusSelect().vm.$emit("update:modelValue", "draft");
      await settle();

      expect(wrapper.find("[data-testid=list-error]").exists()).toBe(true);
      expect(wrapper.find("[data-testid=product-row]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=next-page]").exists()).toBe(false);
    });

    it("drops the alert and shows the skeleton when the filter changes again after a failure", async () => {
      serve({ "": { items: [item("A")], next: null } });
      wrapper = await mountView();
      serve({}, 500);
      statusSelect().vm.$emit("update:modelValue", "draft");
      await settle();
      expect(wrapper.find("[data-testid=list-error]").exists()).toBe(true);

      mocks.get.mockImplementation(() => new Promise(() => {}));
      statusSelect().vm.$emit("update:modelValue", "published");
      await settle();

      expect(wrapper.find("[data-testid=list-error]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=list-loading]").exists()).toBe(true);
    });

    it("does not show the range of the old page next to the first page while a new filter loads", async () => {
      serve({ "": fullPage("A", "c1"), c1: fullPage("B", null) });
      wrapper = await mountView();
      await wrapper.get("[data-testid=next-page]").trigger("click");
      await settle();
      expect(wrapper.get("[data-testid=range]").text()).toBe("Pokazano 26–50");

      mocks.get.mockImplementation(() => new Promise(() => {}));
      statusSelect().vm.$emit("update:modelValue", "draft");
      await settle();

      expect(wrapper.get("[data-testid=page-number]").text()).toBe("Strona 1");
      expect(wrapper.get("[data-testid=range]").text()).toBe("");
    });

    it("keeps the page that is shown when a neighbouring page fails", async () => {
      serve({ "": { items: [item("A")], next: "c1" } });
      wrapper = await mountView();

      serve({}, 500);
      await wrapper.get("[data-testid=next-page]").trigger("click");
      await settle();

      expect(wrapper.get("[data-testid=list-error]").text()).toContain("HTTP 500");
      expect(wrapper.get("[data-testid=product-link]").text()).toBe("A");
      expect(wrapper.get("[data-testid=page-number]").text()).toBe("Strona 1");
    });

    it("moves the focus to the message when the retry ends in a 403, never to the body (#337)", async () => {
      serve({}, 500);
      wrapper = await mountView();
      const retry = wrapper.get<HTMLButtonElement>("[data-testid=retry]");
      retry.element.focus();

      serve({}, 403);
      await retry.trigger("click");
      await settle();

      expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
      const alert = wrapper.get("[data-testid=list-error]");
      expect(alert.text()).toContain("Nie masz dostępu do produktów.");
      expect(document.activeElement).toBe(alert.element);
    });
  });

  it("shows the skeleton, not an empty card, while the list waits for the category tree of the address", async () => {
    mocks.get.mockImplementation(() => new Promise(() => {}));
    wrapper = await mountView(["admin"], "/products?category=c-sport");

    expect(productQueries()).toEqual([]);
    expect(wrapper.find("[data-testid=list-loading]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=empty]").exists()).toBe(false);
  });

  it("clears the category of the list when the selected one is chosen again", async () => {
    serve({ "": { items: [item("A")], next: null } });
    wrapper = await mountView(["admin"], "/products?category=c-sport");
    expect(productQueries()).toEqual([{ category: "c-sport" }]);

    const field = document.body.querySelector<HTMLInputElement>("[role=combobox]")!;
    field.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    await settle();
    const option = [...document.body.querySelectorAll<HTMLElement>("[role=option]")].find((candidate) => candidate.getAttribute("aria-label") === "Sport")!;
    option.click();
    await settle();

    expect(wrapper.router.currentRoute.value.query).toEqual({});
    expect(productQueries().at(-1)).toEqual({});
  });

  it("shows a skeleton of rows while the first page loads", async () => {
    mocks.get.mockImplementation((path: string) => (path === CATEGORIES ? Promise.resolve({ data: tree, response: { status: 200 } }) : new Promise(() => {})));
    wrapper = await mountView();

    expect(wrapper.find("[data-testid=list-loading]").exists()).toBe(true);
    expect(wrapper.find("table").exists()).toBe(false);
  });
  describe("the cards over the list", () => {
    const one = { "": { items: [item("Buty")], next: null } };

    it("shows the cards the role gets and skips the others, asking for the dashboard once", async () => {
      serve(one, undefined, tree, { ...dashboardData, queues: { ...dashboardData.queues, productsWithoutImages: null } });
      wrapper = await mountView(["marketing"]);

      const cards = wrapper.findAll("[data-testid=stat-card]");
      expect(cards.map((card) => card.get("h2").text())).toEqual(["Produkty", "Warianty bez stanu"]);
      expect(cards[0]!.get("[data-testid=stat-value]").text()).toContain("191");
      expect(cards[0]!.get("[data-testid=stat-value]").attributes("title")).toBe("Szacunek ze statystyk bazy");
      expect(cards[0]!.get("[data-testid=stat-caption]").text()).toBe("szacunek");
      expect(cards[0]!.get("[data-testid=stat-categories]").text()).toContain("36");
      expect(cards[1]!.get("[data-testid=stat-low-stock]").text()).toContain("30");

      await wrapper.get("[data-testid=search]").setValue("buty");
      await vi.advanceTimersByTimeAsync(SEARCH_DEBOUNCE_MS + 100);
      await settle();
      expect(mocks.get.mock.calls.filter(([path]) => path === DASHBOARD)).toHaveLength(1);
    });

    it("says so when the numbers fail, without holding the table, and tries again on request", async () => {
      serve(one, undefined, tree, "fail");
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=stats-error]").text()).toContain("Nie udało się pobrać statystyk katalogu");
      expect(wrapper.findAll("[data-testid=product-row]")).toHaveLength(1);

      serve(one);
      await wrapper.get("[data-testid=stats-retry]").trigger("click");
      await settle();
      expect(wrapper.findAll("[data-testid=stat-card]")).toHaveLength(3);
    });
  });

  describe("the grid", () => {
    const one = { "": { items: [item("Buty", { price: { from: 19900, to: 19900 }, rating: { average: 4.5, count: 3 } })], next: null } };

    it("switches to the grid with ?view=grid, asks for the listing images and back", async () => {
      serve(one);
      wrapper = await mountView();
      expect(wrapper.get("[data-testid=view-list]").attributes("aria-pressed")).toBe("true");

      await wrapper.get("[data-testid=view-grid]").trigger("click");
      await settle();

      expect(wrapper.router.currentRoute.value.fullPath).toBe("/products?view=grid");
      expect(productQueries().at(-1)).toEqual({ imageSize: "listing" });
      expect(wrapper.get("[data-testid=view-grid]").attributes("aria-pressed")).toBe("true");
      const tile = wrapper.get("[data-testid=product-tile]");
      expect(tile.get("[data-testid=tile-price]").text()).toBe("199,00\u00a0zł");
      expect(tile.get("[data-testid=tile-rating]").text()).toContain("(3)");
      expect(tile.get("[data-testid=tile-edit]").attributes("href")).toBe("/products/id-Buty/edit");
      expect(wrapper.get("[data-testid=product-count]").text()).toBe("Produkty");
      expect(wrapper.find("[data-testid=product-stats]").exists()).toBe(false);

      await wrapper.get("[data-testid=view-list]").trigger("click");
      await settle();
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/products");
      expect(wrapper.find("[data-testid=product-tile]").exists()).toBe(false);
    });

    it("opens in the grid from the address, without the edit button for a role that cannot change products", async () => {
      serve(one);
      wrapper = await mountView(["support"], "/products?view=grid");

      expect(wrapper.find("[data-testid=product-tile]").exists()).toBe(true);
      expect(wrapper.find("[data-testid=tile-edit]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=add-product]").exists()).toBe(false);
    });
  });

  describe("the filters of the search index", () => {
    const one = { "": { items: [item("Buty")], next: null } };

    it("asks for the availability and both exports take it", async () => {
      serve(one);
      wrapper = await mountView();
      expect(wrapper.get("[data-export=products] [data-testid=csv-export]").attributes("aria-disabled")).toBeUndefined();

      availabilitySelect().vm.$emit("update:modelValue", "available");
      await settle();

      expect(productQueries().at(-1)).toEqual({ availability: "available" });
      expect(wrapper.get("[data-export=products] [data-testid=csv-export]").attributes("aria-disabled")).toBeUndefined();
      await wrapper.get("[data-export=products] [data-testid=csv-export]").trigger("click");
      await settle();
      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "products", filters: { availability: "available" } } });
      await wrapper.get("[data-export=prices] [data-testid=csv-export]").trigger("click");
      await settle();
      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "prices", filters: { availability: "available" } } });
    });

    it("shows the 503 of a new filter with „Spróbuj ponownie” and „Wyczyść filtry”, and clearing loads the list again", async () => {
      serve(one, 503, tree);
      wrapper = await mountView(["admin"], "/products?availability=available&priceMax=5000&brand=Halny");

      const alert = wrapper.get("[data-testid=list-error]");
      expect(alert.text()).toContain("Filtry dostępności, ceny i marki");
      expect(alert.find("[data-testid=retry]").exists()).toBe(true);

      serve(one);
      await alert.get("[data-testid=error-clear-filters]").trigger("click");
      await settle();

      expect(wrapper.router.currentRoute.value.fullPath).toBe("/products");
      expect(productQueries().at(-1)).toEqual({});
      expect(wrapper.find("[data-testid=list-error]").exists()).toBe(false);
      expect(wrapper.findAll("[data-testid=product-row]")).toHaveLength(1);
    });

    it("offers no „Wyczyść filtry” in the error of an ordinary 503", async () => {
      serve(one, 503, tree);
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=list-error]").text()).toContain("przeciążona");
      expect(wrapper.find("[data-testid=error-clear-filters]").exists()).toBe(false);
    });
  });
});

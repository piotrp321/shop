import { flushPromises, mount } from "@vue/test-utils";
import { staffCan, staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { ownWrites } from "@/products/ownWrites";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import ProductDetailView from "@/views/ProductDetailView.vue";

type Product = components["schemas"]["ProductEditViewResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const view = (url: string) => ({ alt: "", size: "product", aspectRatio: "1:1", variants: { webp: [{ width: 400, url }] } });

function product(overrides: Partial<Product> = {}): Product {
  return {
    id: "p-1",
    code: "BUTY-1",
    version: 3,
    status: "draft",
    firstPublishedAt: null,
    name: "Buty biegowe",
    publicId: 123456,
    slug: "buty-biegowe",
    shortDescription: "Lekkie buty.",
    brand: "Hallen",
    description: "Pierwszy akapit.\n\nDrugi akapit.",
    parameters: [{ name: "Waga", value: "300 g" }],
    mainCategoryId: "c-1",
    additionalCategoryIds: [],
    taxClass: "standard",
    images: [{ key: "k", alt: "Buty z boku", preview: view("https://img.test/s.webp"), large: view("https://img.test/l.webp") }],
    variantAxes: ["Rozmiar"],
    variants: [
      { variantId: "v-1", values: ["42"], sku: "BUTY-42", ean: "" },
      { variantId: "v-2", values: ["43"], sku: "BUTY-43", ean: "5901234123457" },
    ],
    updatedAt: "2026-11-01T12:30:00+00:00",
    rating: { average: 4.7, count: 128 },
    price: { from: 12300, to: 15900 },
    purchasable: true,
    ...overrides,
  };
}

const price = (gross: number) => ({ gross, net: gross, vat: 0, vatRate: 0, currency: "PLN", version: 1, updatedAt: "2026-11-01T12:00:00+00:00", vatRateOutdated: false });
const stock = (available: number) => ({ physical: available, reserved: 0, available, level: "in_stock" as const, version: 1, updatedAt: "2026-11-01T12:00:00+00:00" });

let shown: Product | number = product();

function serve() {
  mocks.get.mockImplementation(async (path: string) => {
    if (path === "/api/v1/admin/categories") {
      return { data: [{ id: "c-1", name: "Obuwie", children: [] }], response: { status: 200 } };
    }
    if (path === "/api/v1/admin/prices") {
      return {
        data: { items: [{ productId: "p-1", name: "Buty biegowe", taxClass: "standard", applicableVatRate: 2300, variants: [{ variantId: "v-1", label: "42", price: price(12300) }, { variantId: "v-2", label: "43", price: price(15900) }] }], next: null },
        response: { status: 200 },
      };
    }
    if (path === "/api/v1/admin/stock") {
      return {
        data: { items: [{ productId: "p-1", name: "Buty biegowe", variants: [{ variantId: "v-1", sku: "", label: "42", stock: stock(4), matchesLevel: false }, { variantId: "v-2", sku: "", label: "43", stock: stock(6), matchesLevel: false }] }], next: null },
        response: { status: 200 },
      };
    }
    return typeof shown === "number" ? { data: undefined, response: { status: shown } } : { data: shown, response: { status: 200 } };
  });
}

async function mountView(roles: string[] | StaffMe = ["admin"]) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = Array.isArray(roles) ? staffWith(roles) : roles;
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/products", name: "products", component: empty },
      { path: "/products/:id", name: "product", component: ProductDetailView },
      { path: "/products/:id/edit", name: "product-edit", component: empty },
      { path: "/reviews", name: "reviews", component: empty },
    ],
  });
  await router.push("/products/p-1");
  const wrapper = mount(ProductDetailView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("ProductDetailView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    shown = product();
    mocks.get.mockReset();
    mocks.post.mockReset();
    ownWrites.clear();
    serve();
    vi.spyOn(toast, "success").mockImplementation(() => 1);
    vi.stubGlobal("matchMedia", (query: string) => ({ matches: query === "(min-width: 640px)", media: query, addEventListener: () => {}, removeEventListener: () => {}, addListener: () => {}, removeListener: () => {} }));
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it("shows the facts, the price range and availability of the API, the parameters and the variants of the product", async () => {
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Buty biegowe");
    expect(wrapper.get("[data-testid=fact-code]").text()).toContain("BUTY-1");
    expect(wrapper.get("[data-testid=fact-category]").text()).toContain("Obuwie");
    expect(wrapper.get("[data-testid=fact-brand]").text()).toContain("Hallen");
    expect(wrapper.get("[data-testid=fact-variants]").text()).toContain("2");
    expect(wrapper.get("[data-testid=price]").text().replace(/\s/g, " ")).toMatch(/123,00–159,00 zł/);
    expect(wrapper.get("[data-testid=availability]").text()).toBe("Dostępny");
    expect(wrapper.get("[data-testid=parameters]").text()).toContain("Waga: 300 g");
    expect(wrapper.findAll("[data-testid=variant-row]")).toHaveLength(2);
    expect(wrapper.get("[data-testid=gallery-main]").attributes("src")).toBe("https://img.test/l.webp");
  });

  it("shows a staff member who changes only prices the prices of the variants and the way to change them, without the stocks", async () => {
    wrapper = await mountView(staffCan("catalog.products.view", "pricing.prices.view", "pricing.prices.change"));

    const asked = mocks.get.mock.calls.map(([path]) => path);
    expect(asked).toContain("/api/v1/admin/prices");
    expect(asked).not.toContain("/api/v1/admin/stock");
    const headers = wrapper.findAll("th").map((header) => header.text());
    expect(headers).toContain("Cena");
    expect(headers).not.toContain("Dostępne");
    expect(wrapper.get("[data-testid=edit]").text()).toBe("Zmień ceny");
  });

  it("shows a staff member who sees only the stocks the availability of the variants, no price column and no way into the form", async () => {
    wrapper = await mountView(staffCan("catalog.products.view", "inventory.stock.view"));

    const asked = mocks.get.mock.calls.map(([path]) => path);
    expect(asked).not.toContain("/api/v1/admin/prices");
    const headers = wrapper.findAll("th").map((header) => header.text());
    expect(headers).not.toContain("Cena");
    expect(headers).toContain("Dostępne");
    expect(wrapper.find("[data-testid=edit]").exists()).toBe(false);
  });

  it("shows a product without a buyable variant as unavailable and without a price, as the list does", async () => {
    shown = product({ price: null, purchasable: false });
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=availability]").text()).toBe("Niedostępny");
    expect(wrapper.get("[data-testid=price]").text()).toBe("Bez ceny");
  });

  it("links the opinions of the product to the reviews filtered by it", async () => {
    wrapper = await mountView();

    const link = wrapper.get("[data-testid=reviews-link]");
    expect(link.text()).toBe("(128 opinii)");
    expect(link.attributes("href")).toBe("/reviews?product=p-1&status=approved");
  });

  it("shows the rating and the count without a link to the staff who do not moderate reviews", async () => {
    wrapper = await mountView(["warehouse"]);

    expect(wrapper.find("[data-testid=reviews-link]").exists()).toBe(false);
    expect(wrapper.get("[data-testid=reviews-count]").text()).toBe("(128 opinii)");
  });

  it("shows the loading and the error with a retry of the prices and stock of the variants in their table", async () => {
    let fail = true;
    const served = mocks.get.getMockImplementation()!;
    mocks.get.mockImplementation(async (path: string, init: unknown) => (fail && path === "/api/v1/admin/prices" ? { data: undefined, error: undefined, response: { status: 500 } } : served(path, init)));
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=list-error]").text()).toContain("500");
    expect(wrapper.find("[data-testid=price]").text().replace(/\s/g, " ")).toMatch(/123,00–159,00 zł/);
    fail = false;
    await wrapper.get("[data-testid=retry]").trigger("click");
    await flushPromises();

    expect(wrapper.find("[data-testid=list-error]").exists()).toBe(false);
    expect(wrapper.findAll("[data-testid=variant-row]")).toHaveLength(2);
  });

  it("offers „Edytuj” and „Opublikuj” for a draft of the staff who manage products, and no store preview", async () => {
    wrapper = await mountView(["marketing"]);

    expect(wrapper.get("[data-testid=edit]").attributes("href")).toBe("/products/p-1/edit");
    expect(wrapper.find("[data-testid=publish]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=unpublish]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=store-preview]").exists()).toBe(false);
  });

  it("offers „Wycofaj z publikacji” and the store preview for a published product", async () => {
    shown = product({ status: "published", firstPublishedAt: "2026-11-01T12:30:00+00:00" });
    wrapper = await mountView();

    expect(wrapper.find("[data-testid=publish]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=unpublish]").exists()).toBe(true);
    expect(wrapper.get("[data-testid=store-preview]").attributes("href")).toBe("http://store.test/p123456-buty-biegowe");
  });

  // The warehouse changes stocks: it opens the form read-only for its card „Ceny i stany”, under another name.
  it.each([
    ["support", null],
    ["warehouse", "Zmień stany"],
  ] as const)("shows no action that changes the product to %s", async (role, edit) => {
    wrapper = await mountView([role]);

    expect(wrapper.find("[data-testid=edit]").exists() ? wrapper.get("[data-testid=edit]").text() : null).toBe(edit);
    expect(wrapper.find("[data-testid=publish]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=unpublish]").exists()).toBe(false);
  });

  it("publishes with the version it saw, records the write and shows the product as published", async () => {
    mocks.post.mockResolvedValue({ data: product({ status: "published", version: 4 }), response: { status: 200 } });
    wrapper = await mountView();

    await wrapper.get("[data-testid=publish]").trigger("click");
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/products/{id}/publish", { params: { path: { id: "p-1" } }, body: { version: 3 } });
    expect(ownWrites.list.value.map(({ id, version }) => ({ id, version }))).toEqual([{ id: "p-1", version: 4 }]);
    expect(wrapper.find("[data-testid=publish]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=unpublish]").exists()).toBe(true);
  });

  it("withdraws only after the confirmation", async () => {
    shown = product({ status: "published" });
    mocks.post.mockResolvedValue({ data: product({ status: "draft", version: 4 }), response: { status: 200 } });
    wrapper = await mountView();

    await wrapper.get("[data-testid=unpublish]").trigger("click");
    await flushPromises();
    expect(mocks.post).not.toHaveBeenCalled();

    const confirm = [...document.body.querySelectorAll("button")].find((button) => button.textContent?.trim() === "Wycofaj z publikacji" && button.closest("[role=alertdialog]"));
    confirm!.click();
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/products/{id}/unpublish", { params: { path: { id: "p-1" } }, body: { version: 3 } });
    expect(wrapper.find("[data-testid=publish]").exists()).toBe(true);
  });

  it("reads the product again after a 409 and says why the action did not happen", async () => {
    mocks.post.mockResolvedValue({ data: undefined, error: { type: "about:blank" }, response: { status: 409 } });
    wrapper = await mountView();
    const reads = () => mocks.get.mock.calls.filter(([path]) => path === "/api/v1/admin/products/{id}").length;
    expect(reads()).toBe(1);

    await wrapper.get("[data-testid=publish]").trigger("click");
    await flushPromises();

    expect(reads()).toBe(2);
    expect(wrapper.get("[data-testid=action-error]").text()).toContain("zmienił się");
  });

  it("says the result is unknown after a 5xx or a network error and reads the product again", async () => {
    mocks.post.mockResolvedValueOnce({ data: undefined, error: undefined, response: { status: 502 } }).mockRejectedValueOnce(new TypeError("Failed to fetch"));
    wrapper = await mountView();
    const reads = () => mocks.get.mock.calls.filter(([path]) => path === "/api/v1/admin/products/{id}").length;

    for (const expected of [2, 3]) {
      await wrapper.get("[data-testid=publish]").trigger("click");
      await flushPromises();
      expect(reads()).toBe(expected);
      expect(wrapper.get("[data-testid=action-error]").text()).toBe("Nie wiemy, czy zapis się powiódł.");
    }
  });

  it("does not show the answer of an action on another product the staff member went to meanwhile", async () => {
    let answer: (value: unknown) => void = () => {};
    mocks.post.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    wrapper = await mountView();
    await wrapper.get("[data-testid=publish]").trigger("click");

    shown = product({ id: "p-2", name: "Kurtka" });
    await wrapper.router.push("/products/p-2");
    await flushPromises();
    answer({ data: product({ status: "published", version: 4 }), response: { status: 200 } });
    await flushPromises();

    expect(wrapper.get("h1").text()).toBe("Kurtka");
    expect(ownWrites.list.value.map(({ id }) => id)).toEqual(["p-1"]);
  });

  it("says that a product that does not exist does not exist, and shows an error with a retry for another failure", async () => {
    shown = 404;
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=not-found]").text()).toContain("Ten produkt nie istnieje.");
    wrapper.unmount();

    shown = 500;
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=load-error]").text()).toContain("HTTP 500");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(true);
  });
});

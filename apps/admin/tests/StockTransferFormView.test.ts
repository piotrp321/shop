import { flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import { useAuthStore } from "@/stores/auth";
import StockTransferFormView from "@/views/StockTransferFormView.vue";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const WAREHOUSES = [
  { warehouseId: "w-main", code: "MAIN", name: "Magazyn główny", active: true },
  { warehouseId: "w-krk", code: "KRK", name: "Kraków", active: true },
];
const STOCK = {
  items: [
    {
      productId: "p1",
      name: "Kubek",
      variants: [
        { variantId: "v1", sku: "KUB-CZ", label: "Czerwony", stock: null, matchesLevel: false, inTransit: 0, warehouse: null },
        { variantId: "v2", sku: "", label: "Niebieski", stock: null, matchesLevel: false, inTransit: 0, warehouse: null },
      ],
    },
  ],
  next: null,
  total: null,
  degraded: false,
};

function serve() {
  mocks.get.mockImplementation(async (path: string, options?: { params?: { path?: { variantId?: string } } }) => {
    switch (path) {
      case "/api/v1/admin/warehouses":
        return { data: { items: WAREHOUSES }, response: { status: 200 } };
      case "/api/v1/admin/stock":
        return { data: STOCK, response: { status: 200 } };
      case "/api/v1/admin/variants/{variantId}/stock/warehouses":
        return {
          data: { items: options?.params?.path?.variantId === "v1" ? [{ warehouseId: "w-main", code: "MAIN", name: "Magazyn główny", physical: 12 }] : [] },
          response: { status: 200 },
        };
      default:
        throw new Error(`unexpected ${path}`);
    }
  });
}

async function mountView() {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(["warehouse"]);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/stock-transfers", name: "stock-transfers", component: empty },
      { path: "/stock-transfers/new", name: "stock-transfer-new", component: StockTransferFormView },
      { path: "/stock-transfers/:id", name: "stock-transfer", component: empty },
    ],
  });
  await router.push("/stock-transfers/new");
  const wrapper = mount(StockTransferFormView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

/** Opens the list of the combobox labelled `label` and clicks the option of the warehouse code. */
async function choose(label: string, code: string) {
  const input = [...document.body.querySelectorAll<HTMLInputElement>("input[role=combobox]")].find(
    (candidate) => document.querySelector(`label[for="${candidate.id}"]`)?.textContent?.includes(label),
  )!;
  input.dispatchEvent(new MouseEvent("click", { bubbles: true }));
  await flushPromises();
  const option = [...document.body.querySelectorAll<HTMLElement>("[role=option]")].find((candidate) => candidate.textContent?.includes(code));
  option!.click();
  await flushPromises();
}

describe("StockTransferFormView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    mocks.get.mockReset();
    mocks.post.mockReset();
    serve();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  async function fill() {
    await choose("Magazyn źródłowy", "MAIN");
    await choose("Magazyn docelowy", "KRK");
    await wrapper!.get("[data-testid=open-picker]").trigger("click");
    await wrapper!.get("[data-testid=picker-search]").setValue("kub");
    await vi.advanceTimersByTimeAsync(400);
    await flushPromises();
    const buttons = wrapper!.findAll("[data-testid=add-variant]");
    await buttons[0]!.trigger("click");
    await buttons[1]!.trigger("click");
    await flushPromises();
    const quantities = wrapper!.findAll("[data-testid=line-quantity]");
    await quantities[0]!.setValue("5");
    await quantities[1]!.setValue("2");
    await wrapper!.get("[data-testid=note-input]").setValue("Na weekend");
  }

  it("searches the variants by name or SKU and shows the SKU and the units each line has in the source", async () => {
    wrapper = await mountView();
    await fill();

    expect(wrapper.findAll("[data-testid=picker-sku]").map((cell) => cell.text())).toEqual(["KUB-CZ", "—"]);
    expect(wrapper.findAll("[data-testid=line-sku]").map((cell) => cell.text())).toEqual(["SKU: KUB-CZ", "SKU: —"]);

    const stockCall = mocks.get.mock.calls.filter(([path]) => path === "/api/v1/admin/stock").at(-1);
    expect((stockCall![1] as { params: { query: Record<string, unknown> } }).params.query).toMatchObject({ q: "kub" });
    expect(wrapper.findAll("[data-testid=line-source-stock]").map((cell) => cell.text())).toEqual(["12 szt.", "0 szt."]);
  });

  it("creates the transfer with one Idempotency-Key for every save of the form, then opens it", async () => {
    mocks.post
      .mockResolvedValueOnce({ data: undefined, error: { violations: [] }, response: { status: 503 } })
      .mockResolvedValueOnce({ data: { transferId: "t9", number: "MM-000009" }, response: { status: 201 } });
    wrapper = await mountView();
    await fill();

    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();
    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledTimes(2);
    const [path, first] = mocks.post.mock.calls[0]! as [string, { body: unknown; params: { header: Record<string, string> } }];
    const second = mocks.post.mock.calls[1]![1] as { params: { header: Record<string, string> } };
    expect(path).toBe("/api/v1/admin/stock-transfers");
    expect(first.body).toEqual({
      sourceWarehouseId: "w-main",
      destinationWarehouseId: "w-krk",
      note: "Na weekend",
      lines: [
        { variantId: "v1", quantity: 5 },
        { variantId: "v2", quantity: 2 },
      ],
    });
    expect(first.params.header["Idempotency-Key"]).toMatch(/^[0-9a-f-]{36}$/);
    expect(second.params.header["Idempotency-Key"]).toBe(first.params.header["Idempotency-Key"]);
    expect(successToast).toHaveBeenCalledWith("Utworzono przesunięcie MM-000009.");
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/stock-transfers/t9");
  });

  it("puts each violation of the API at its field and at its line", async () => {
    mocks.post.mockResolvedValue({
      data: undefined,
      error: {
        violations: [
          { propertyPath: "destinationWarehouseId", title: "Magazyn docelowy musi być inny niż źródłowy." },
          { propertyPath: "lines[1].quantity", title: "Ilość musi być od 1 do 1 000 000." },
        ],
      },
      response: { status: 422 },
    });
    wrapper = await mountView();
    await fill();

    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=destination-error]").text()).toContain("Magazyn docelowy musi być inny niż źródłowy.");
    const rows = wrapper.findAll("[data-testid=line-row]");
    expect(rows[0]!.find("[data-testid=line-quantity-error]").exists()).toBe(false);
    expect(rows[1]!.get("[data-testid=line-quantity-error]").text()).toContain("Ilość musi być od 1 do 1 000 000.");
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/stock-transfers/new");
  });
});

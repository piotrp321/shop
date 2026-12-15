import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { useAuthStore } from "@/stores/auth";
import InventoryView from "@/views/InventoryView.vue";
import type { WithOptionalTotal } from "./listPage";

// The warehouses in the stock windows (docs/features/warehouses/spec.md, P2, P3).

type StockList = WithOptionalTotal<components["schemas"]["StockListResponse"]>;
type ListedStock = components["schemas"]["ListedStockResponse"];
type Warehouse = components["schemas"]["WarehouseResponse"];
type VariantWarehouseStock = components["schemas"]["VariantWarehouseStockResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const STOCK = "/api/v1/admin/stock";
const RECEIPTS = "/api/v1/admin/variants/{variantId}/stock/receipts";
const CORRECTIONS = "/api/v1/admin/variants/{variantId}/stock/corrections";
const WAREHOUSES = "/api/v1/admin/warehouses";
const VARIANT_WAREHOUSES = "/api/v1/admin/variants/{variantId}/stock/warehouses";

const MAIN: Warehouse = { warehouseId: "w-main", code: "GLOWNY", name: "Magazyn główny", priority: 1, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version: 1 };
const POZNAN: Warehouse = { warehouseId: "w-poz", code: "POZNAN", name: "Magazyn Poznań", priority: 2, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version: 1 };
const GDANSK: Warehouse = { warehouseId: "w-gda", code: "GDANSK", name: "Magazyn Gdańsk", priority: 3, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version: 1 };

function stock(overrides: Partial<ListedStock> = {}): ListedStock {
  return { physical: 10, reserved: 4, available: 6, level: "in_stock", version: 3, updatedAt: "2026-11-02T12:30:00+00:00", ...overrides };
}

type Answer = { data?: unknown; error?: unknown; response: { status: number } };
const ok = (data: unknown): Answer => ({ data, response: { status: 200 } });
const failed = (status: number): Answer => ({ data: undefined, error: { status }, response: { status } });

interface Served {
  list?: () => StockList;
  warehouses?: () => Answer;
  /** The units of the variant per warehouse: the variant holds 10 in all, 7 in GLOWNY and 3 in POZNAN (none in GDANSK). */
  variantStock?: () => Answer;
}

const SPLIT: VariantWarehouseStock[] = [
  { warehouseId: MAIN.warehouseId, code: MAIN.code, name: MAIN.name, physical: 7 },
  { warehouseId: POZNAN.warehouseId, code: POZNAN.code, name: POZNAN.name, physical: 3 },
];

function serve({ list, warehouses, variantStock }: Served = {}) {
  mocks.get.mockImplementation(async (path: string) => {
    switch (path) {
      case STOCK:
        return ok(list?.() ?? { items: [{ productId: "p-A", name: "Namiot", image: null, variants: [{ variantId: "var-A", sku: "", label: "", stock: stock(), matchesLevel: false, inTransit: 0, warehouse: null }] }], next: null });
      case WAREHOUSES:
        return warehouses?.() ?? ok({ items: [MAIN, POZNAN, GDANSK] });
      case VARIANT_WAREHOUSES:
        return variantStock?.() ?? ok({ items: SPLIT });
      default:
        return ok([]);
    }
  });
}

function stateAnswer(status: number) {
  mocks.post.mockResolvedValue({
    data: { variantId: "var-A", physical: 12, reserved: 4, available: 8, level: "in_stock", version: 4, updatedAt: "2026-11-02T13:00:00+00:00", warehouse: null },
    response: { status },
  });
}

async function settle() {
  await vi.advanceTimersByTimeAsync(0);
  await flushPromises();
}

const page = () => new DOMWrapper(document.body);
const byTestid = (id: string) => page().get(`[data-testid=${id}]`);
const exists = (id: string) => page().find(`[data-testid=${id}]`).exists();

async function mountView(roles: string[] = ["warehouse"]) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/inventory", name: "inventory", component: empty },
      { path: "/", name: "dashboard", component: empty },
    ],
  });
  await router.push("/inventory");
  const wrapper = mount(InventoryView, { global: { plugins: [pinia, router] }, attachTo: document.body });
  await settle();
  return wrapper;
}

async function open(button: "receive-stock" | "correct-stock" | "show-warehouses") {
  await page().get("[data-testid=stock-row]").get(`[data-testid=${button}]`).trigger("click");
  await settle();
}

/** Opens the list of the combobox and clicks the option of the warehouse. */
async function choose(fieldId: string, warehouse: Warehouse) {
  const input = document.getElementById(fieldId) as HTMLInputElement;
  input.dispatchEvent(new MouseEvent("click", { bubbles: true }));
  await settle();
  const option = [...document.body.querySelectorAll<HTMLElement>("[role=option]")].find((candidate) => candidate.textContent?.includes(warehouse.code));
  option!.click();
  await settle();
}

const fieldValue = (fieldId: string) => (document.getElementById(fieldId) as HTMLInputElement).value;

describe("the warehouse of a receipt and a correction", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    mocks.get.mockReset();
    mocks.post.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    vi.useRealTimers();
  });

  it("is a required combobox „Magazyn” of the receipt, read when the window opens and offered by code and name", async () => {
    serve();
    wrapper = await mountView();
    // The filter „Magazyn” of the list reads them once on mounting; the window reads them again when it opens.
    expect(mocks.get.mock.calls.filter(([path]) => path === WAREHOUSES)).toHaveLength(1);

    await open("receive-stock");

    expect(mocks.get.mock.calls.filter(([path]) => path === WAREHOUSES)).toHaveLength(2);
    const input = page().get("#receive-warehouse");
    expect(input.attributes("role")).toBe("combobox");
    expect(input.attributes("aria-required")).toBe("true");
    expect(page().get("label[for=receive-warehouse]").text()).toBe("Magazyn");
    expect(fieldValue("receive-warehouse")).toBe("");
    input.element.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    await settle();
    expect([...document.body.querySelectorAll("[role=option]")].map((option) => option.textContent?.trim())).toEqual([
      "GLOWNY — Magazyn główny",
      "POZNAN — Magazyn Poznań",
      "GDANSK — Magazyn Gdańsk",
    ]);
  });

  it("does not send a receipt without a warehouse, says so at the field and puts the focus in it", async () => {
    serve();
    wrapper = await mountView();

    await open("receive-stock");
    await page().get("#receive-quantity").setValue("5");
    await byTestid("receive-submit").trigger("click");
    await settle();

    expect(mocks.post).not.toHaveBeenCalled();
    expect(byTestid("receive-warehouse-error").text()).toBe("Wybierz magazyn.");
    expect(page().get("#receive-warehouse").attributes("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(page().get("#receive-warehouse").element);
  });

  it("receives into the chosen warehouse and names its code in the toast", async () => {
    serve();
    wrapper = await mountView();
    stateAnswer(201);

    await open("receive-stock");
    await choose("receive-warehouse", POZNAN);
    expect(fieldValue("receive-warehouse")).toBe("POZNAN — Magazyn Poznań");
    await page().get("#receive-quantity").setValue("5");
    await byTestid("receive-submit").trigger("click");
    await settle();

    expect(mocks.post).toHaveBeenCalledWith(RECEIPTS, expect.objectContaining({ body: { warehouseId: "w-poz", quantity: 5, note: null } }));
    expect(successToast).toHaveBeenCalledWith("Przyjęto 5 szt. do magazynu POZNAN: Namiot");
  });

  it("chooses the only warehouse at once", async () => {
    serve({ warehouses: () => ok({ items: [MAIN] }) });
    wrapper = await mountView();

    await open("receive-stock");
    expect(fieldValue("receive-warehouse")).toBe("GLOWNY — Magazyn główny");
    await byTestid("receive-cancel").trigger("click");
    await settle();

    await open("correct-stock");
    expect(fieldValue("correct-warehouse")).toBe("GLOWNY — Magazyn główny");
    expect(byTestid("correct-warehouse-stock").text()).toBe("Stan w magazynie GLOWNY: 7 szt.");
  });

  it("shows the 422 of the warehouse at the field", async () => {
    serve();
    wrapper = await mountView();
    mocks.post.mockResolvedValue({ data: undefined, error: { status: 422, violations: [{ propertyPath: "warehouseId", title: "Magazyn nie istnieje." }] }, response: { status: 422 } });

    await open("receive-stock");
    await choose("receive-warehouse", POZNAN);
    await page().get("#receive-quantity").setValue("5");
    await byTestid("receive-submit").trigger("click");
    await settle();

    expect(byTestid("receive-warehouse-error").text()).toBe("Magazyn nie istnieje.");
    expect(document.activeElement).toBe(page().get("#receive-warehouse").element);
  });

  it("says while the warehouses load and keeps the field off", async () => {
    let respond!: (answer: Answer) => void;
    mocks.get.mockImplementation(async (path: string) =>
      path === WAREHOUSES
        ? new Promise((done) => (respond = done))
        : ok({ items: [{ productId: "p-A", name: "Namiot", image: null, variants: [{ variantId: "var-A", sku: "", label: "", stock: stock(), matchesLevel: false, inTransit: 0, warehouse: null }] }], next: null }),
    );
    wrapper = await mountView();

    await open("receive-stock");
    expect(byTestid("receive-warehouse-loading").text()).toBe("Wczytywanie magazynów…");
    expect(page().get("#receive-warehouse").attributes("disabled")).toBeDefined();

    respond(ok({ items: [MAIN, POZNAN] }));
    await settle();
    expect(exists("receive-warehouse-loading")).toBe(false);
    expect(page().get("#receive-warehouse").attributes("disabled")).toBeUndefined();
  });

  it("shows a failed list of warehouses with „Spróbuj ponownie”, which reads it again", async () => {
    let answer: Answer = failed(500);
    serve({ warehouses: () => answer });
    wrapper = await mountView();

    await open("receive-stock");
    expect(byTestid("receive-warehouse-load-error").text()).toContain("Nie udało się pobrać magazynów (HTTP 500).");

    answer = ok({ items: [MAIN] });
    await byTestid("receive-warehouse-retry").trigger("click");
    await settle();

    expect(exists("receive-warehouse-load-error")).toBe(false);
    expect(fieldValue("receive-warehouse")).toBe("GLOWNY — Magazyn główny");
    expect(document.activeElement).toBe(page().get("#receive-warehouse").element);
  });

  it("says that there is no warehouse yet", async () => {
    serve({ warehouses: () => ok({ items: [] }) });
    wrapper = await mountView();

    await open("correct-stock");

    expect(byTestid("correct-warehouse-empty").text()).toContain("Nie ma żadnego magazynu");
  });

  describe("a correction (B1: it is a count of one warehouse, not of the variant)", () => {
    it("shows the units of the chosen warehouse, not the total of the variant, and sends the count of that warehouse", async () => {
      serve();
      wrapper = await mountView();
      stateAnswer(200);

      await open("correct-stock");
      expect(mocks.get).toHaveBeenCalledWith(VARIANT_WAREHOUSES, { params: { path: { variantId: "var-A" } } });
      expect(exists("correct-warehouse-stock")).toBe(false);

      await choose("correct-warehouse", POZNAN);
      expect(byTestid("correct-warehouse-stock").text()).toBe("Stan w magazynie POZNAN: 3 szt.");
      expect(byTestid("correct-dialog").text()).toContain("Razem we wszystkich magazynach: fizyczny 10, zarezerwowany 4.");

      await choose("correct-warehouse", GDANSK);
      // A warehouse without a row of the variant holds none of it.
      expect(byTestid("correct-warehouse-stock").text()).toBe("Stan w magazynie GDANSK: 0 szt.");

      await choose("correct-warehouse", POZNAN);
      await page().get("#correct-physical").setValue("2");
      await byTestid("correct-submit").trigger("click");
      await settle();

      expect(mocks.post).toHaveBeenCalledWith(CORRECTIONS, {
        params: { path: { variantId: "var-A" } },
        body: { warehouseId: "w-poz", physical: 2, reason: "inventory_count", note: null, version: 3 },
      });
      expect(successToast).toHaveBeenCalledWith("Stan skorygowany w magazynie POZNAN: Namiot");
    });

    it("does not send a correction without a warehouse", async () => {
      serve();
      wrapper = await mountView();

      await open("correct-stock");
      await page().get("#correct-physical").setValue("2");
      await byTestid("correct-submit").trigger("click");
      await settle();

      expect(mocks.post).not.toHaveBeenCalled();
      expect(byTestid("correct-warehouse-error").text()).toBe("Wybierz magazyn.");
      expect(document.activeElement).toBe(page().get("#correct-warehouse").element);
    });

    it("says while the units of the warehouses load, and shows their failure with „Spróbuj ponownie”", async () => {
      let answer: Answer = failed(500);
      serve({ variantStock: () => answer });
      wrapper = await mountView();

      await open("correct-stock");
      await choose("correct-warehouse", MAIN);
      expect(byTestid("correct-warehouse-stock-error").text()).toContain("Nie udało się pobrać stanów magazynów (HTTP 500).");

      answer = ok({ items: SPLIT });
      await byTestid("correct-warehouse-stock-retry").trigger("click");
      await settle();

      expect(byTestid("correct-warehouse-stock").text()).toBe("Stan w magazynie GLOWNY: 7 szt.");
      expect(document.activeElement).toBe(page().get("#correct-physical").element);
    });

    it("reads the units of the warehouses again after a conflict", async () => {
      let items = SPLIT;
      let version = 3;
      serve({
        list: () => ({ items: [{ productId: "p-A", name: "Namiot", image: null, variants: [{ variantId: "var-A", sku: "", label: "", stock: stock({ version }), matchesLevel: false, inTransit: 0, warehouse: null }] }], next: null }),
        variantStock: () => ok({ items }),
      });
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { type: "about:blank", status: 409 }, response: { status: 409 } });

      await open("correct-stock");
      await choose("correct-warehouse", POZNAN);
      await page().get("#correct-physical").setValue("2");
      items = [SPLIT[0]!, { ...SPLIT[1]!, physical: 5 }];
      version = 4;
      await byTestid("correct-submit").trigger("click");
      await settle();

      expect(exists("correct-conflict")).toBe(true);
      expect(byTestid("correct-warehouse-stock").text()).toBe("Stan w magazynie POZNAN: 5 szt.");
    });
  });
});

describe("the window „Magazyny” of a variant", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    mocks.get.mockReset();
    mocks.post.mockReset();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.useRealTimers();
  });

  it("is an action of every row, also for a role that may not change the stock", async () => {
    serve();
    wrapper = await mountView(["support"]);

    expect(page().get("[data-testid=show-warehouses]").attributes("aria-label")).toBe("Magazyny: Namiot");
  });

  it("shows the units in each warehouse by the order of the API and gives the focus back to the action", async () => {
    serve();
    wrapper = await mountView(["support"]);

    await open("show-warehouses");

    expect(mocks.get).toHaveBeenCalledWith(VARIANT_WAREHOUSES, { params: { path: { variantId: "var-A" } } });
    const dialog = byTestid("warehouses-dialog");
    expect(page().get("[role=dialog] [data-slot=dialog-title]").text()).toBe("Magazyny");
    expect(dialog.text()).toContain("Namiot");
    expect(dialog.findAll("[data-testid=warehouse-stock-code]").map((cell) => cell.text())).toEqual(["GLOWNY", "POZNAN"]);
    expect(dialog.findAll("[data-testid=warehouse-stock-name]").map((cell) => cell.text())).toEqual(["Magazyn główny", "Magazyn Poznań"]);
    expect(dialog.findAll("[data-testid=warehouse-stock-physical]").map((cell) => cell.text())).toEqual(["7", "3"]);

    await byTestid("close-warehouses").trigger("click");
    await settle();
    expect(exists("warehouses-dialog")).toBe(false);
    expect(document.activeElement).toBe(page().get("[data-testid=show-warehouses]").element);
  });

  it("says that a variant without stock has no units in any warehouse", async () => {
    serve({ variantStock: () => ok({ items: [] }) });
    wrapper = await mountView(["support"]);

    await open("show-warehouses");

    expect(byTestid("warehouses-empty").text()).toBe("Wariant nie ma sztuk w żadnym magazynie.");
  });

  it("shows a failure with „Spróbuj ponownie”, which reads it again", async () => {
    let answer: Answer = failed(404);
    serve({ variantStock: () => answer });
    wrapper = await mountView(["support"]);

    await open("show-warehouses");
    expect(byTestid("warehouses-error").text()).toContain("Ten wariant już nie istnieje.");

    answer = ok({ items: SPLIT });
    await byTestid("warehouses-error").get("[data-testid=retry]").trigger("click");
    await settle();

    expect(page().findAll("[data-testid=warehouse-stock-row]")).toHaveLength(2);
  });
});

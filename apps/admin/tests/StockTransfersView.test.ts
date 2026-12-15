import { flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { Select } from "@/components/ui/select";
import { useAuthStore } from "@/stores/auth";
import StockTransfersView from "@/views/StockTransfersView.vue";

type Summary = components["schemas"]["StockTransferSummaryResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

const LIST = "/api/v1/admin/stock-transfers";
const WAREHOUSES = [
  { warehouseId: "w-main", code: "MAIN", name: "Magazyn główny" },
  { warehouseId: "w-krk", code: "KRK", name: "Kraków" },
];

function summary(overrides: Partial<Summary> = {}): Summary {
  return {
    transferId: "t1",
    number: "MM-000001",
    status: "created",
    source: WAREHOUSES[0]!,
    destination: WAREHOUSES[1]!,
    lineCount: 2,
    totalQuantity: 15,
    created: { at: "2026-12-10T23:30:00+00:00", actorName: "Anna Nowak" },
    ...overrides,
  };
}

function serve(items: Summary[], status = 200) {
  mocks.get.mockImplementation(async (path: string) => {
    if (path === LIST) {
      return status === 200 ? { data: { items, next: null }, response: { status } } : { data: undefined, response: { status } };
    }
    return { data: { items: WAREHOUSES.map((w) => ({ ...w, active: true })) }, response: { status: 200 } };
  });
}

function listQueries(): Record<string, unknown>[] {
  return mocks.get.mock.calls
    .filter(([path]) => path === LIST)
    .map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

async function mountView(roles: string[] = ["admin"], path = "/stock-transfers") {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/stock-transfers", name: "stock-transfers", component: empty },
      { path: "/stock-transfers/new", name: "stock-transfer-new", component: empty },
      { path: "/stock-transfers/:id", name: "stock-transfer", component: empty },
    ],
  });
  await router.push(path);
  const wrapper = mount(StockTransfersView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("StockTransfersView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  it("shows a row per transfer with its number, route, size, status and Polish creation time", async () => {
    serve([summary(), summary({ transferId: "t2", number: "MM-000002", status: "in_transit", lineCount: 1, totalQuantity: 3 })]);
    wrapper = await mountView();

    const rows = wrapper.findAll("[data-testid=stock-transfer-row]");
    expect(rows).toHaveLength(2);
    const first = rows[0]!;
    expect(first.get("[data-testid=transfer-link]").text()).toBe("MM-000001");
    expect(first.get("[data-testid=transfer-link]").attributes("href")).toBe("/stock-transfers/t1");
    expect(first.get("[data-testid=transfer-route]").text()).toContain("MAIN → KRK");
    expect([first.get("[data-testid=transfer-lines]").text(), first.get("[data-testid=transfer-units]").text()]).toEqual(["2", "15"]);
    expect(first.get("[data-testid=transfer-status]").text()).toBe("Utworzone");
    // 23:30 UTC on 10 December is 00:30 on 11 December in Warsaw.
    expect(first.get("[data-testid=transfer-created]").text()).toContain("11.12.2026");
    expect(rows[1]!.get("[data-testid=transfer-status]").text()).toBe("W drodze");
  });

  it("sends the status and the warehouse of the filters and keeps them in the address", async () => {
    serve([summary()]);
    wrapper = await mountView();

    wrapper.findAllComponents(Select)[0]!.vm.$emit("update:modelValue", "in_transit");
    await flushPromises();
    wrapper.findAllComponents(Select)[1]!.vm.$emit("update:modelValue", "w-krk");
    await flushPromises();

    expect(listQueries().at(-1)).toMatchObject({ status: "in_transit", warehouseId: "w-krk" });
    expect(wrapper.router.currentRoute.value.query).toMatchObject({ status: "in_transit", warehouseId: "w-krk" });
  });

  it("reads the filters from the address", async () => {
    serve([]);
    wrapper = await mountView(["admin"], "/stock-transfers?status=received&warehouseId=w-main");

    expect(listQueries()[0]).toMatchObject({ status: "received", warehouseId: "w-main" });
  });

  it("says that there are no transfers yet", async () => {
    serve([]);
    wrapper = await mountView();

    expect(wrapper.text()).toContain("Nie ma jeszcze przesunięć międzymagazynowych.");
  });

  it("says when the list cannot be read", async () => {
    serve([], 500);
    wrapper = await mountView();

    expect(wrapper.find("[data-testid=stock-transfer-row]").exists()).toBe(false);
    expect(wrapper.text()).toMatch(/Nie udało się/);
  });

  it("offers a new transfer to admin and warehouse, never to marketing", async () => {
    serve([summary()]);
    wrapper = await mountView(["warehouse"]);
    expect(wrapper.find("[data-testid=add-stock-transfer]").exists()).toBe(true);
    wrapper.unmount();

    wrapper = await mountView(["marketing"]);
    expect(wrapper.find("[data-testid=add-stock-transfer]").exists()).toBe(false);
    expect(wrapper.findAll("[data-testid=stock-transfer-row]")).toHaveLength(1);
  });
});

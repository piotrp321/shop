import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import StockTransferDetailView from "@/views/StockTransferDetailView.vue";

type Transfer = components["schemas"]["StockTransferResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const CHANGE = "/api/v1/admin/stock-transfers/{id}/status-changes";

function transfer(overrides: Partial<Transfer> = {}): Transfer {
  return {
    transferId: "t1",
    number: "MM-000001",
    status: "created",
    source: { warehouseId: "w-main", code: "MAIN", name: "Magazyn główny" },
    destination: { warehouseId: "w-krk", code: "KRK", name: "Kraków" },
    lineCount: 2,
    totalQuantity: 7,
    note: "Na weekend",
    version: 3,
    created: { at: "2026-12-10T09:00:00+00:00", actorName: "Anna Nowak" },
    dispatched: null,
    received: null,
    cancelled: null,
    lines: [
      { variantId: "v1", productId: "p1", sku: "KUB-RED", productName: "Kubek", variantLabel: "Czerwony", quantity: 5 },
      { variantId: "v2", productId: "p1", sku: "KUB-BLU", productName: "Kubek", variantLabel: "Niebieski", quantity: 2 },
    ],
    ...overrides,
  };
}

function serve(shown: Transfer) {
  mocks.get.mockImplementation(async () => ({ data: structuredClone(shown), response: { status: 200 } }));
}

async function mountView(roles: StaffMe["roles"] = ["warehouse"]) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = { id: "u1", username: "anna", roles };
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/stock-transfers", name: "stock-transfers", component: empty },
      { path: "/stock-transfers/:id", name: "stock-transfer", component: empty },
    ],
  });
  await router.push("/stock-transfers/t1");
  const wrapper = mount(StockTransferDetailView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return wrapper;
}

const dialog = () => document.body.querySelector<HTMLElement>("[role=alertdialog]");
const dialogButton = (label: string) =>
  [...document.body.querySelectorAll<HTMLButtonElement>("[role=alertdialog] button")].find((button) => button.textContent?.trim() === label)!;

describe("StockTransferDetailView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
  });

  it("shows the number, the status, the route, the lines and who created it", async () => {
    serve(transfer());
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Przesunięcie MM-000001");
    expect(wrapper.get("[data-testid=transfer-status]").text()).toBe("Utworzone");
    expect(wrapper.get("[data-testid=transfer-source]").text()).toContain("MAIN");
    expect(wrapper.get("[data-testid=transfer-destination]").text()).toContain("KRK");
    expect(wrapper.findAll("[data-testid=line-sku]").map((cell) => cell.text())).toEqual(["KUB-RED", "KUB-BLU"]);
    expect(wrapper.findAll("[data-testid=step-label]").map((cell) => cell.text())).toEqual(["Utworzone"]);
    expect(wrapper.get("[data-testid=step-actor]").text()).toBe("Anna Nowak");
  });

  it("offers the transitions of the status: dispatch and cancel when created, receive and cancel in transit, none after", async () => {
    serve(transfer());
    wrapper = await mountView();
    expect(wrapper.findAll("[data-testid^=transition-]").map((button) => button.attributes("data-testid"))).toEqual(["transition-dispatch", "transition-cancel"]);
    wrapper.unmount();

    serve(transfer({ status: "in_transit" }));
    wrapper = await mountView();
    expect(wrapper.findAll("[data-testid^=transition-]").map((button) => button.attributes("data-testid"))).toEqual(["transition-receive", "transition-cancel"]);
    wrapper.unmount();

    serve(transfer({ status: "received" }));
    wrapper = await mountView();
    expect(wrapper.find("[data-testid^=transition-]").exists()).toBe(false);
  });

  it("dispatches with the shown version after the confirmation and shows the answer", async () => {
    serve(transfer());
    const dispatched = transfer({ status: "in_transit", version: 4, dispatched: { at: "2026-12-10T10:00:00+00:00", actorName: "Anna Nowak" } });
    mocks.post.mockResolvedValue({ data: dispatched, response: { status: 200 } });
    wrapper = await mountView();

    await wrapper.get("[data-testid=transition-dispatch]").trigger("click");
    await flushPromises();
    dialogButton("Wydaj").click();
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith(CHANGE, expect.objectContaining({ params: { path: { id: "t1" } }, body: { transition: "dispatch", version: 3 } }));
    expect(wrapper.get("[data-testid=transfer-status]").text()).toBe("W drodze");
    expect(wrapper.findAll("[data-testid=step-label]").map((cell) => cell.text())).toEqual(["Utworzone", "Wydane"]);
    expect(successToast).toHaveBeenCalledWith("Wydano przesunięcie MM-000001.");
    expect(dialog()).toBeNull();
  });

  it("lists the shortages of a refused dispatch in the dialog and changes nothing", async () => {
    serve(transfer());
    mocks.post.mockResolvedValue({
      data: undefined,
      error: {
        type: "tag:piotrp321.github.io,2026:shop/problems/transfer-shortage",
        detail: "W magazynie źródłowym brakuje towaru.",
        shortages: [{ variantId: "v1", sku: "KUB-RED", requested: 5, available: 3 }],
      },
      response: { status: 409 },
    });
    wrapper = await mountView();

    await wrapper.get("[data-testid=transition-dispatch]").trigger("click");
    await flushPromises();
    dialogButton("Wydaj").click();
    await flushPromises();

    expect(dialog()).not.toBeNull();
    expect(dialog()!.textContent).toContain("W magazynie źródłowym brakuje towaru.");
    const shortages = [...dialog()!.querySelectorAll("[data-testid=shortage]")].map((item) => item.textContent?.replace(/\s+/g, " ").trim());
    expect(shortages).toEqual(["KUB-RED: potrzeba 5 szt., dostępne 3 szt."]);
    expect(wrapper.get("[data-testid=transfer-status]").text()).toBe("Utworzone");
    expect(successToast).not.toHaveBeenCalled();
  });

  it("reads the transfer again after a 409 of a stale version", async () => {
    serve(transfer({ status: "in_transit" }));
    mocks.post.mockResolvedValue({ data: undefined, error: { detail: "Przesunięcie zmieniło się w międzyczasie." }, response: { status: 409 } });
    wrapper = await mountView();
    serve(transfer({ status: "cancelled", version: 5, cancelled: { at: "2026-12-10T11:00:00+00:00", actorName: "Jan Kowalski" } }));

    await wrapper.get("[data-testid=transition-receive]").trigger("click");
    await flushPromises();
    dialogButton("Przyjmij").click();
    await flushPromises();

    expect(dialog()!.textContent).toContain("Przesunięcie zmieniło się w międzyczasie.");
    expect(wrapper.get("[data-testid=transfer-status]").text()).toBe("Anulowane");
  });

  it("gives marketing the transfer without any transition", async () => {
    serve(transfer());
    wrapper = await mountView(["marketing"]);

    expect(wrapper.get("h1").text()).toBe("Przesunięcie MM-000001");
    expect(wrapper.find("[data-testid^=transition-]").exists()).toBe(false);
  });
});

import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { Select } from "@/components/ui/select";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import ReturnRequestsView from "@/views/ReturnRequestsView.vue";
import type { WithOptionalTotal } from "./listPage";

type RequestList = WithOptionalTotal<components["schemas"]["BackofficeReturnRequestList"]>;
type RequestListItem = components["schemas"]["BackofficeReturnRequestListItem"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const LIST = "/api/v1/admin/return-requests";

function item(number: string, overrides: Partial<RequestListItem> = {}): RequestListItem {
  return {
    id: `id-${number.replace("/", "-")}`,
    number,
    orderId: "o-1",
    orderNumber: "R-100001",
    kind: "withdrawal",
    reason: null,
    pieces: 3,
    submittedAt: "2026-11-12T10:00:00+00:00",
    status: "submitted",
    ...overrides,
  };
}

function serve(answer: RequestList | number) {
  mocks.get.mockImplementation(async () => (typeof answer === "number" ? { data: undefined, response: { status: answer } } : { data: answer, response: { status: 200 } }));
}

function queries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

async function mountView(path = "/return-requests", roles: StaffMe["roles"] = ["admin"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/return-requests", name: "return-requests", component: ReturnRequestsView },
      { path: "/return-requests/:requestId", name: "return-request", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = { id: "u1", username: "anna", roles };
  const wrapper = mount(ReturnRequestsView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("ReturnRequestsView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    // The table (a screen from 640 px), not the cards of a phone.
    vi.stubGlobal("matchMedia", (query: string) => ({
      matches: query === "(min-width: 640px)",
      media: query,
      addEventListener: () => {},
      removeEventListener: () => {},
      addListener: () => {},
      removeListener: () => {},
    }));
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
  });

  const selects = () => wrapper!.findAllComponents(Select);

  it("opens on the queue: asks the API for the requests that wait and shows the filter „Status: Zgłoszone”", async () => {
    serve({ items: [item("R-100001/1")], nextCursor: null });
    wrapper = await mountView();

    expect(mocks.get.mock.calls[0]![0]).toBe(LIST);
    expect(queries()).toEqual([{ status: "submitted" }]);
    expect(wrapper.get("h1").text()).toBe("Zgłoszenia");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Zamówienia.*Zgłoszenia$/);
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Status: Zgłoszone");
    expect(wrapper.get("[data-testid=kind-filter]").text()).toBe("Rodzaj: Wszystkie");
  });

  it("shows the number as a link to the card, the order as a link to the order, the kind, the reason, the pieces, the date and the status", async () => {
    serve({
      items: [item("R-100001/1"), item("R-100002/1", { id: "q-2", orderId: "o-2", orderNumber: "R-100002", kind: "complaint", reason: "defective", pieces: 1, status: "accepted" })],
      nextCursor: null,
    });
    wrapper = await mountView();

    const rows = wrapper.findAll("[data-testid=return-request-row]");
    expect(rows).toHaveLength(2);
    expect(rows[0]!.get("[data-testid=request-link]").text()).toBe("R-100001/1");
    expect(rows[0]!.get("[data-testid=request-link]").attributes("href")).toBe("/return-requests/id-R-100001-1");
    expect(rows[0]!.get("[data-testid=request-order-link]").text()).toBe("R-100001");
    expect(rows[0]!.get("[data-testid=request-order-link]").attributes("href")).toBe("/orders/o-1");
    expect(rows[0]!.get("[data-testid=request-kind]").text()).toBe("Zwrot");
    expect(rows[0]!.get("[data-testid=request-reason]").text()).toBe("—");
    expect(rows[0]!.get("[data-testid=request-pieces]").text()).toBe("3");
    expect(rows[0]!.get("[data-testid=request-submitted-at]").text()).toBe("12.11.2026, 11:00:00");
    expect(rows[0]!.get("[data-testid=request-status]").text()).toBe("Zgłoszone");
    expect(rows[1]!.get("[data-testid=request-link]").attributes("href")).toBe("/return-requests/q-2");
    expect(rows[1]!.get("[data-testid=request-kind]").text()).toBe("Reklamacja");
    expect(rows[1]!.get("[data-testid=request-reason]").text()).toBe("Produkt wadliwy");
    expect(rows[1]!.get("[data-testid=request-status]").text()).toBe("Przyjęte");
  });

  it("takes the filters from the address, with „Wszystkie” leaving the status out of the question", async () => {
    serve({ items: [item("R-100001/1", { kind: "complaint" })], nextCursor: null });
    wrapper = await mountView("/return-requests?status=all&kind=complaint&perPage=10");

    expect(queries()).toEqual([{ kind: "complaint", perPage: 10 }]);
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Status: Wszystkie");
    expect(wrapper.get("[data-testid=kind-filter]").text()).toBe("Rodzaj: Reklamacja");
    expect(wrapper.get("[data-testid=per-page]").text()).toBe("Na stronie: 10");
  });

  it("puts a chosen filter in the address and asks again, and „Wyczyść filtry” goes back to the queue", async () => {
    serve({ items: [item("R-100001/1")], nextCursor: null });
    wrapper = await mountView();
    mocks.get.mockClear();

    selects()[0]!.vm.$emit("update:modelValue", "rejected");
    await flushPromises();
    expect(wrapper.router.currentRoute.value.query).toEqual({ status: "rejected" });
    expect(queries()).toEqual([{ status: "rejected" }]);

    selects()[1]!.vm.$emit("update:modelValue", "withdrawal");
    await flushPromises();
    expect(wrapper.router.currentRoute.value.query).toEqual({ status: "rejected", kind: "withdrawal" });
    expect(queries()[1]).toEqual({ status: "rejected", kind: "withdrawal" });

    await wrapper.get("[data-testid=clear-filters]").trigger("click");
    await flushPromises();
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/return-requests");
    expect(queries()[2]).toEqual({ status: "submitted" });
  });

  it("says nothing waits for a decision on the queue, and that there are no results for another filter, with a way to clear it", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=empty]").text()).toBe("Nie ma zgłoszeń czekających na decyzję.");
    wrapper.unmount();

    wrapper = await mountView("/return-requests?status=rejected&kind=complaint");
    expect(wrapper.get("[data-testid=empty]").text()).toContain("Brak wyników dla wybranych filtrów.");
    expect(wrapper.find("[data-testid=empty-clear-filters]").exists()).toBe(true);
  });

  it("shows the error with a retry that loads the list, and tells a role without access that it has none, without a retry", async () => {
    serve(500);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=return-requests-error]").text()).toContain("Nie udało się pobrać zgłoszeń (HTTP 500).");

    serve({ items: [item("R-100001/1")], nextCursor: null });
    await wrapper.get("[data-testid=retry]").trigger("click");
    await flushPromises();
    expect(wrapper.findAll("[data-testid=return-request-row]")).toHaveLength(1);
    wrapper.unmount();

    serve(403);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=return-requests-error]").text()).toBe("Nie masz dostępu do zgłoszeń.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
  });

  describe("„Eksportuj CSV”", () => {
    it.each([["admin"], ["support"]] as const)("starts for the %s an export with the status and the kind of the list, without the paging", async (role) => {
      serve({ items: [item("R-100001/1")], nextCursor: null });
      mocks.post.mockResolvedValue({ data: { id: "e1", type: "return_requests", status: "pending" }, response: { status: 202 } });
      wrapper = await mountView("/return-requests?status=rejected&kind=complaint&perPage=50", [role]);

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "return_requests", filters: { status: "rejected", kind: "complaint" } } });
    });

    it("leaves out the filters set to „Wszystkie”", async () => {
      serve({ items: [item("R-100001/1")], nextCursor: null });
      mocks.post.mockResolvedValue({ data: { id: "e1", type: "return_requests", status: "pending" }, response: { status: 202 } });
      wrapper = await mountView("/return-requests?status=all");

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "return_requests", filters: {} } });
    });

    it.each([["warehouse"], ["marketing"]] as const)("is not offered to the %s", async (role) => {
      serve({ items: [item("R-100001/1")], nextCursor: null });
      wrapper = await mountView("/return-requests", [role]);

      expect(wrapper.find("[data-testid=csv-export]").exists()).toBe(false);
    });
  });
});

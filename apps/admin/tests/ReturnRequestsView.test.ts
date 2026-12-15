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
    decidedAt: null,
    customer: { name: "Anna Kowalska", email: "anna@example.com" },
    firstLine: { variantId: "v-1", productName: "Buty szosowe", image: null },
    lines: 1,
    refundAmount: null,
    currency: "PLN",
    answerDueOn: null,
    answerOverdue: false,
    ...overrides,
  };
}

const QUEUES = "/api/v1/admin/orders/queues";
const count = (value: number) => ({ value, capped: false });
const QUEUE_COUNTS = { paidToShip: count(1), awaitingPayment: count(2), pendingRefunds: count(3), overdueRefunds: count(4), returnRequests: count(5), overdueComplaints: count(6) };

/** Serves the list (an answer, or a status) and the counts of the queues over it. */
function serve(answer: RequestList | number) {
  mocks.get.mockImplementation(async (path: string) => {
    if (path === QUEUES) {
      return { data: QUEUE_COUNTS, response: { status: 200 } };
    }
    return typeof answer === "number" ? { data: undefined, response: { status: answer } } : { data: answer, response: { status: 200 } };
  });
}

/** The queries of the list, in order (the counts of the queues are asked once, apart). */
function queries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.filter(([path]) => path === LIST).map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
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
      { path: "/customers/:customerId", name: "customer", component: empty },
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

    expect(queries()).toEqual([{ status: "submitted" }]);
    expect(wrapper.get("h1").text()).toBe("Zgłoszenia");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Zamówienia.*Zgłoszenia$/);
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Status: Zgłoszone");
    expect(wrapper.get("[data-testid=kind-filter]").text()).toBe("Rodzaj: Wszystkie");
  });

  it("shows over the list the queues of the requests, the refunds of money and the complaints past their term, each a link to its list", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView();

    const tiles = wrapper.findAll("[data-testid=stat-card]");
    expect(tiles.map((tile) => tile.text())).toEqual(["5Zgłoszenia do decyzji", "6Reklamacje po terminie", "3Zwroty pieniędzy"]);
    expect(wrapper.get("[data-testid=queue-return-requests]").attributes("href")).toBe("/return-requests");
    expect(wrapper.get("[data-testid=queue-overdue-complaints]").attributes("href")).toBe("/return-requests?kind=complaint");
    expect(wrapper.get("[data-testid=queue-refunds]").attributes("href")).toBe("/orders?refund=pending");
  });

  it("searches on Enter for the number typed, and keeps it in the address and in the export", async () => {
    serve({ items: [item("R-100001/1")], nextCursor: null });
    mocks.post.mockResolvedValue({ data: { id: "e1", type: "return_requests", status: "pending" }, response: { status: 202 } });
    wrapper = await mountView();

    const field = wrapper.get("[data-testid=search]");
    await field.setValue("  R-100001/1 ");
    await field.trigger("keydown", { key: "Enter" });
    await flushPromises();

    expect(wrapper.router.currentRoute.value.query).toEqual({ q: "R-100001/1" });
    expect(queries().at(-1)).toEqual({ q: "R-100001/1", status: "submitted" });
    await wrapper.get("[data-testid=csv-export]").trigger("click");
    await flushPromises();
    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "return_requests", filters: { q: "R-100001/1", status: "submitted" } } });
  });

  it("says why the API refused a search, from the violation it gave", async () => {
    mocks.get.mockImplementation(async (path: string) =>
      path === QUEUES
        ? { data: QUEUE_COUNTS, response: { status: 200 } }
        : { data: undefined, error: { violations: [{ propertyPath: "q", title: "Wpisz numer zamówienia (R-100001) albo zgłoszenia (R-100001/1)." }] }, response: { status: 400 } },
    );
    wrapper = await mountView("/return-requests?q=abc");

    expect(wrapper.get("[data-testid=return-requests-error]").text()).toContain("Wpisz numer zamówienia (R-100001) albo zgłoszenia (R-100001/1).");
  });

  it("shows the product, the customer and the amount refunded, the term of a complaint marked when it has passed, and the day of a decision", async () => {
    serve({
      items: [
        item("R-100001/1", { kind: "complaint", reason: "defective", lines: 3, answerDueOn: "2026-11-27", answerOverdue: true }),
        item("R-100002/1", { id: "q-2", status: "accepted", decidedAt: "2026-11-14T09:00:00+00:00", refundAmount: 44497 }),
        item("R-100003/1", { id: "q-3", kind: "complaint", answerDueOn: "2026-12-20" }),
      ],
      nextCursor: null,
    });
    wrapper = await mountView();

    const rows = wrapper.findAll("[data-testid=return-request-row]");
    expect(rows[0]!.get("[data-testid=request-product]").text()).toBe("Buty szosowe");
    expect(rows[0]!.get("[data-testid=request-more-lines]").text()).toContain("+2");
    expect(rows[0]!.find("[data-testid=request-image-placeholder]").exists()).toBe(true);
    expect(rows[0]!.get("[data-testid=request-customer]").text()).toBe("Anna Kowalska");
    expect(rows[0]!.get("[data-testid=request-email]").text()).toBe("anna@example.com");
    expect(rows[0]!.get("[data-testid=request-amount]").text()).toBe("—");
    expect(rows[0]!.get("[data-testid=request-answer-due]").text()).toBe("do 27.11.2026");
    expect(rows[0]!.get("[data-testid=request-answer-overdue]").text()).toBe("Po terminie");
    expect(rows[1]!.get("[data-testid=request-amount]").text()).toBe("444,97 zł");
    expect(rows[1]!.find("[data-testid=request-answer-due]").exists()).toBe(false);
    expect(rows[1]!.get("[data-testid=request-decided-at]").text()).toBe("14.11.202610:00");
    expect(rows[2]!.get("[data-testid=request-answer-due]").text()).toBe("do 20.12.2026");
    expect(rows[2]!.find("[data-testid=request-answer-overdue]").exists()).toBe(false);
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
    expect(rows[0]!.find("[data-testid=request-reason]").exists()).toBe(false);
    expect(rows[0]!.get("[data-testid=request-pieces]").text()).toBe("3 szt.");
    expect(rows[0]!.get("[data-testid=request-submitted-at]").text()).toBe("12.11.202611:00");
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

  it("asks for the requests of the customer of the address, drops a customer id the API would refuse and has no marker without one", async () => {
    serve({ items: [item("R-100001/1")], nextCursor: null });
    wrapper = await mountView("/return-requests?status=all&customerId=customer-1");
    expect(queries()).toEqual([{ customerId: "customer-1" }]);
    wrapper.unmount();

    mocks.get.mockClear();
    wrapper = await mountView("/return-requests?status=all&customerId=%00abc");
    expect(queries()).toEqual([{}]);
    expect(wrapper.find("[data-testid=customer-marker]").exists()).toBe(false);
  });

  it("shows the marker „Zgłoszenia klienta” with the link to the card, and „Pokaż zgłoszenia wszystkich klientów” drops the customer only", async () => {
    serve({ items: [item("R-100001/1")], nextCursor: null });
    wrapper = await mountView("/return-requests?status=all&kind=complaint&customerId=customer-1");

    expect(wrapper.get("[data-testid=customer-marker]").text()).toContain("Zgłoszenia klienta");
    expect(wrapper.get("[data-testid=customer-marker-link]").attributes("href")).toBe("/customers/customer-1");
    expect(wrapper.get("[data-testid=customer-marker-clear]").text()).toBe("Pokaż zgłoszenia wszystkich klientów");

    await wrapper.get("[data-testid=customer-marker-clear]").trigger("click");
    await flushPromises();

    expect(wrapper.find("[data-testid=customer-marker]").exists()).toBe(false);
    expect(queries().at(-1)).toEqual({ kind: "complaint" });
    expect(wrapper.router.currentRoute.value.query).toEqual({ status: "all", kind: "complaint" });
    expect(document.activeElement).toBe(wrapper.get("[data-testid=search]").element);
  });

  it("counts the customer as a filter: „Wyczyść filtry” shows and clears it with the marker", async () => {
    serve({ items: [item("R-100001/1")], nextCursor: null });
    wrapper = await mountView("/return-requests?customerId=customer-1");
    expect(queries()).toEqual([{ status: "submitted", customerId: "customer-1" }]);

    await wrapper.get("[data-testid=clear-filters]").trigger("click");
    await flushPromises();

    expect(wrapper.router.currentRoute.value.fullPath).toBe("/return-requests");
    expect(wrapper.find("[data-testid=customer-marker]").exists()).toBe(false);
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

    it("has the customer of the list among the filters", async () => {
      serve({ items: [item("R-100001/1")], nextCursor: null });
      mocks.post.mockResolvedValue({ data: { id: "e1", type: "return_requests", status: "pending" }, response: { status: 202 } });
      wrapper = await mountView("/return-requests?status=all&customerId=customer-1");

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "return_requests", filters: { customerId: "customer-1" } } });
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

import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import PaymentRefundsView from "@/views/PaymentRefundsView.vue";

type Item = components["schemas"]["PaymentRefundListItem"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const LIST = "/api/v1/admin/payment-refunds";
const COMPLETION = "/api/v1/admin/payment-refunds/{paymentId}/completion";

function item(paymentId: string, overrides: Partial<Item> = {}): Item {
  return {
    paymentId,
    orderId: `order-of-${paymentId}`,
    orderNumber: "R-100001",
    provider: "demo-transfer",
    amount: 12_345,
    currency: "PLN",
    executedAt: "2026-11-05T12:10:00+00:00",
    refund: { reason: "order_cancelled", requiredAt: "2026-11-05T12:40:00+00:00", completion: null },
    customer: { name: "Anna Kowalska", email: "anna@example.com" },
    ...overrides,
  };
}

type Pages = Record<string, { items: Item[]; next?: string | null } | number>;

/** The answers of the list per state („pending” or „completed”) and cursor. */
function serve(pages: Pages) {
  mocks.get.mockImplementation(async (_path: string, options: { params: { query: { state?: string; after?: string } } }) => {
    const query = options.params.query;
    const page = pages[`${query.state ?? "pending"}${query.after ? `:${query.after}` : ""}`];
    if (page === undefined || typeof page === "number") {
      return { data: undefined, error: {}, response: { status: page ?? 500 } };
    }
    return { data: { items: page.items, nextCursor: page.next ?? null, total: { value: page.items.length, capped: false } }, response: { status: 200 } };
  });
}

const queries = () => mocks.get.mock.calls.map((call) => (call[1] as { params: { query: unknown } }).params.query);
const page = () => new DOMWrapper(document.body);

async function mountView(path = "/payment-refunds", roles: StaffMe["roles"] = ["support"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/payment-refunds", name: "payment-refunds", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = { id: "u1", username: "anna", roles };
  const wrapper = mount(PaymentRefundsView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("PaymentRefundsView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  const dialog = (id: string) => page().get(`[data-testid=completion-dialog] [data-testid=${id}]`);
  const flat = (value: string) => value.replace(/\s+/g, " ").trim();

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.post.mockResolvedValue({ data: { id: "e-1", status: "pending" }, response: { status: 202 } });
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
  });

  async function openCompletion(row = 0) {
    await wrapper!.findAll("[data-testid=complete-payment-refund]")[row]!.trigger("click");
    await flushPromises();
  }

  it("has the H1 „Wpłaty do zwrotu”, the crumbs „Pulpit › Zamówienia › Wpłaty do zwrotu” and reads the refunds to do without parameters", async () => {
    serve({ pending: { items: [item("p-1")] } });
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Wpłaty do zwrotu");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Zamówienia.*Wpłaty do zwrotu$/);
    expect(mocks.get).toHaveBeenCalledWith(LIST, expect.anything());
    expect(queries()).toEqual([{}]);
    expect(wrapper.get("[data-testid=state-filter]").text()).toBe("Stan: Do wykonania");
  });

  it("shows the order with its link, the provider, the amount, the reason and since when, as the API sent them", async () => {
    serve({
      pending: {
        items: [
          item("p-1"),
          item("p-2", { orderNumber: null, provider: "demo-card", amount: 500, refund: { reason: "duplicate", requiredAt: "2026-11-06T08:00:00+00:00", completion: null } }),
        ],
      },
    });
    wrapper = await mountView();

    const [first, second] = wrapper.findAll("[data-testid=payment-refund-row]");
    const link = first!.get("[data-testid=refund-order-link]");
    expect(link.text()).toBe("R-100001");
    expect(link.attributes("href")).toBe("/orders/order-of-p-1");
    expect(first!.get("[data-testid=refund-provider]").text()).toBe("Szybki przelew (demo)");
    expect(flat(first!.get("[data-testid=refund-amount]").text())).toBe("123,45 zł");
    expect(first!.get("[data-testid=refund-reason]").text()).toBe("Zapłacono po anulowaniu");
    expect(first!.get("[data-testid=refund-required-at]").text()).toMatch(/^05\.11\.2026.*13:40:00$/);
    // An order the API could not number is still a link to its card, by its id.
    expect(second!.get("[data-testid=refund-order-link]").text()).toBe("Nieznany numer");
    expect(second!.get("[data-testid=refund-order-link]").attributes("href")).toBe("/orders/order-of-p-2");
    expect(second!.get("[data-testid=refund-provider]").text()).toBe("Karta płatnicza (demo)");
    expect(second!.get("[data-testid=refund-reason]").text()).toBe("Podwójna płatność");
    expect(wrapper.findAll("[data-testid=complete-payment-refund]").map((button) => button.attributes("aria-label"))).toEqual([
      "Oznacz jako wykonany: zwrot za R-100001",
      "Oznacz jako wykonany: zwrot za nieznane zamówienie",
    ]);
  });

  it("shows the refunds done with who did them, when and the note, without the action, from the address", async () => {
    serve({ completed: { items: [item("p-1", { refund: { reason: "paid_after_deadline", requiredAt: "2026-11-05T12:40:00+00:00", completion: { completedAt: "2026-11-06T09:00:00+00:00", staffUsername: "ola", note: "Przelew zwrotny" } } })] } });
    wrapper = await mountView("/payment-refunds?state=completed");

    expect(queries()).toEqual([{ state: "completed" }]);
    expect(wrapper.get("[data-testid=state-filter]").text()).toBe("Stan: Wykonane");
    const row = wrapper.get("[data-testid=payment-refund-row]");
    expect(flat(row.get("[data-testid=refund-completed]").text())).toMatch(/^Wykonał ola, 06\.11\.2026.*10:00:00$/);
    expect(row.get("[data-testid=refund-completion-note]").text()).toBe("Przelew zwrotny");
    expect(row.find("[data-testid=complete-payment-refund]").exists()).toBe(false);
  });

  it("switches to the refunds done and back with the Select „Stan”, from the first page", async () => {
    serve({ pending: { items: [item("p-1")] }, completed: { items: [] } });
    wrapper = await mountView();

    wrapper.getComponent({ name: "Select" }).vm.$emit("update:modelValue", "completed");
    await flushPromises();

    expect(queries().at(-1)).toEqual({ state: "completed" });
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/payment-refunds?state=completed");
    expect(wrapper.get("[data-testid=empty]").text()).toBe("Nie ma jeszcze wykonanych zwrotów płatności.");
    expect(wrapper.find("[data-testid=empty-clear-filters]").exists()).toBe(false);
  });

  it("says that there is no refund to do when the list is empty", async () => {
    serve({ pending: { items: [] } });
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=empty]").text()).toBe("Nie ma zwrotów płatności do wykonania.");
  });

  it("shows the error of the list with a retry, and the refusal of a role without the retry", async () => {
    serve({ pending: 500 });
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=payment-refunds-error]").text()).toContain("Nie udało się pobrać zwrotów płatności (HTTP 500).");

    wrapper.unmount();
    serve({ pending: 403 });
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=payment-refunds-error]").text()).toContain("Nie masz dostępu do zwrotów płatności.");
  });

  describe("„Oznacz jako wykonany”", () => {
    it("opens a window on the note, sends the note and loads the list again: the row leaves it, a toast says so", async () => {
      serve({ pending: { items: [item("p-1")] } });
      wrapper = await mountView();
      await openCompletion();

      expect(page().get("[data-testid=completion-dialog] h2").text()).toBe("Oznaczyć zwrot płatności za R-100001 jako wykonany?");
      expect(document.activeElement).toBe(dialog("completion-note").element);
      serve({ pending: { items: [] } });
      mocks.post.mockResolvedValue({ data: { paymentId: "p-1", completedAt: "2026-11-06T09:00:00+00:00", staffUsername: "anna", note: "Przelew" }, response: { status: 200 } });
      await dialog("completion-note").setValue("Przelew");
      await dialog("completion-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(COMPLETION, { params: { path: { paymentId: "p-1" } }, body: { note: "Przelew" } });
      expect(successToast).toHaveBeenCalledWith("Zwrot płatności oznaczony jako wykonany.");
      expect(page().find("[data-testid=completion-dialog]").exists()).toBe(false);
      expect(wrapper.findAll("[data-testid=payment-refund-row]")).toHaveLength(0);
      expect(queries()).toEqual([{}, {}]);
      // The button is gone with its row: the focus goes to the heading, never to the body.
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("sends no note as null", async () => {
      serve({ pending: { items: [item("p-1")] } });
      wrapper = await mountView();
      await openCompletion();
      mocks.post.mockResolvedValue({ data: { paymentId: "p-1", completedAt: "2026-11-06T09:00:00+00:00", staffUsername: "anna", note: null }, response: { status: 200 } });

      await dialog("completion-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(COMPLETION, { params: { path: { paymentId: "p-1" } }, body: { note: null } });
    });

    it("keeps the window and the note while the API answers: the note takes no typing and a second click sends nothing", async () => {
      serve({ pending: { items: [item("p-1")] } });
      wrapper = await mountView();
      await openCompletion();
      let answer: (value: unknown) => void = () => undefined;
      mocks.post.mockReturnValue(new Promise((resolve) => (answer = resolve)));

      await dialog("completion-submit").trigger("click");
      await dialog("completion-submit").trigger("click");

      expect(mocks.post).toHaveBeenCalledTimes(1);
      expect(dialog("completion-note").attributes("readonly")).toBeDefined();
      expect(dialog("completion-submit").attributes("aria-disabled")).toBe("true");
      answer({ data: { paymentId: "p-1", completedAt: "2026-11-06T09:00:00+00:00", staffUsername: "anna", note: null }, response: { status: 200 } });
      await flushPromises();
    });

    it("shows a refusal of the note at the field and keeps the window open with the note", async () => {
      serve({ pending: { items: [item("p-1")] } });
      wrapper = await mountView();
      await openCompletion();
      mocks.post.mockResolvedValue({ data: undefined, error: { violations: [{ propertyPath: "note", title: "Notatka zawiera niedozwolone znaki." }] }, response: { status: 422 } });

      await dialog("completion-note").setValue("zła");
      await dialog("completion-submit").trigger("click");
      await flushPromises();

      expect(dialog("completion-note-error").text()).toBe("Notatka zawiera niedozwolone znaki.");
      expect(dialog("completion-note").attributes("aria-invalid")).toBe("true");
      expect((dialog("completion-note").element as HTMLInputElement).value).toBe("zła");
      expect(document.activeElement).toBe(dialog("completion-note").element);
    });

    it.each([
      [409, "Tego zwrotu nie trzeba już wykonywać – lista została odświeżona."],
      [404, "Nie znaleźliśmy tej płatności – lista została odświeżona."],
    ])("after a %i closes the window, loads the list again and says why, with the focus on the message", async (status, message) => {
      serve({ pending: { items: [item("p-1")] } });
      wrapper = await mountView();
      await openCompletion();
      serve({ pending: { items: [] } });
      mocks.post.mockResolvedValue({ data: undefined, error: { detail: "Ta płatność nie ma zwrotu do wykonania." }, response: { status } });

      await dialog("completion-submit").trigger("click");
      await flushPromises();

      expect(page().find("[data-testid=completion-dialog]").exists()).toBe(false);
      expect(queries()).toHaveLength(2);
      const conflict = wrapper.get("[data-testid=payment-refunds-conflict]");
      expect(conflict.text()).toBe(message);
      expect(document.activeElement).toBe(conflict.element);
      expect(successToast).not.toHaveBeenCalled();
    });

    it("shows another failure in the window and keeps it open", async () => {
      serve({ pending: { items: [item("p-1")] } });
      wrapper = await mountView();
      await openCompletion();
      mocks.post.mockResolvedValue({ data: undefined, error: {}, response: { status: 503 } });

      await dialog("completion-submit").trigger("click");
      await flushPromises();

      const alert = dialog("completion-error");
      expect(alert.text()).toBe("Nie udało się oznaczyć zwrotu jako wykonanego (HTTP 503).");
      expect(document.activeElement).toBe(alert.element);
    });

    it("„Wróć” closes the window without a request and gives the focus back to the button", async () => {
      serve({ pending: { items: [item("p-1")] } });
      wrapper = await mountView();
      await openCompletion();

      await dialog("completion-cancel").trigger("click");
      await flushPromises();

      expect(mocks.post).not.toHaveBeenCalled();
      expect(page().find("[data-testid=completion-dialog]").exists()).toBe(false);
      expect(document.activeElement).toBe(wrapper.get("[data-testid=complete-payment-refund]").element);
    });
  });

  describe("„Eksportuj CSV”", () => {
    it.each([["admin"], ["support"]] as const)("starts for the %s an export with the state of the list, without the paging", async (role) => {
      serve({ "completed": { items: [item("p1")] } });
      wrapper = await mountView("/payment-refunds?state=completed&perPage=50", [role]);

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "payment_refunds", filters: { state: "completed" } } });
      expect(wrapper.get("[data-testid=csv-export-status]").text()).toContain("Eksport dodany do kolejki.");
    });
  });
});

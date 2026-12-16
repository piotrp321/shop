import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { useAuthStore } from "@/stores/auth";
import { ACCEPT_UNKNOWN_MESSAGE, CONFLICT_MESSAGE, REJECT_UNKNOWN_MESSAGE } from "@/return-requests/useReturnRequestDetail";
import ReturnRequestDetailView from "@/views/ReturnRequestDetailView.vue";

type ReturnRequest = components["schemas"]["BackofficeReturnRequest"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const DETAIL = "/api/v1/admin/return-requests/{requestId}";
const ACCEPTANCE = "/api/v1/admin/return-requests/{requestId}/acceptance";
const REJECTION = "/api/v1/admin/return-requests/{requestId}/rejection";
const RETURN_QUOTE = "/api/v1/admin/orders/{orderId}/return-quote";
const PATH = { params: { path: { requestId: "q-1" } } };

/** A request that waits: 2 of 3 pairs requested (1 came back before) and a bottle, the refund of both quoted by the API. */
function card(overrides: Partial<ReturnRequest> = {}): ReturnRequest {
  return {
    id: "q-1",
    number: "R-100001/1",
    sequence: 1,
    version: 4,
    orderId: "o-1",
    orderNumber: "R-100001",
    orderStatus: "delivered",
    kind: "withdrawal",
    reason: null,
    description: null,
    lines: [
      { variantId: "v-1", productName: "Buty szosowe Tarvik Asfalt 200", variantLabel: "czarne, 42", orderedQuantity: 3, returnedQuantity: 1, requestedQuantity: 2 },
      { variantId: "v-2", productName: "Bidon", variantLabel: "", orderedQuantity: 1, returnedQuantity: 0, requestedQuantity: 1 },
    ],
    status: "submitted",
    submittedAt: "2026-11-12T10:00:00+00:00",
    decidedAt: null,
    decidedBy: null,
    rejectionReason: null,
    returnId: null,
    quoteAmount: 44497,
    currency: "PLN",
    canDecide: true,
    answerDueOn: null,
    answerOverdue: false,
    ...overrides,
  };
}

const accepted = (overrides: Partial<ReturnRequest> = {}) =>
  card({ status: "accepted", version: 5, canDecide: false, quoteAmount: null, decidedAt: "2026-11-13T09:00:00+00:00", decidedBy: { staffId: "u1", username: "anna" }, returnId: "r-1", ...overrides });
const rejected = (overrides: Partial<ReturnRequest> = {}) =>
  card({ status: "rejected", version: 5, canDecide: false, quoteAmount: null, decidedAt: "2026-11-13T09:00:00+00:00", decidedBy: { staffId: "u1", username: "anna" }, rejectionReason: "Termin minął.", ...overrides });

const ORDER = "/api/v1/admin/orders/{orderId}";
const ORDER_INVOICES = "/api/v1/admin/orders/{orderId}/invoices";
type Order = components["schemas"]["BackofficeOrder"];
type OrderInvoice = components["schemas"]["BackofficeInvoiceDocument"];

/**
 * Serves the card (a request, or a status) to every read of it; the order of the request and its documents are
 * `order` and `invoices` (by default a 404 and none, which leave out what they would add).
 */
function serve(data: ReturnRequest | number, order: Order | number = 404, invoices: OrderInvoice[] = []) {
  mocks.get.mockImplementation(async (path: string) => {
    if (path === ORDER) {
      return typeof order === "number" ? { data: undefined, response: { status: order } } : { data: order, response: { status: 200 } };
    }
    if (path === ORDER_INVOICES) {
      return { data: { items: invoices }, response: { status: 200 } };
    }
    return typeof data === "number" ? { data: undefined, response: { status: data } } : { data, response: { status: 200 } };
  });
}

const cardReads = () => mocks.get.mock.calls.filter(([path]) => path === DETAIL).length;

/** The windows are teleported to <body>, so a query through the whole document finds them. */
const page = () => new DOMWrapper(document.body);

async function mountView(requestId = "q-1", roles: string[] | null = null) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/return-requests", name: "return-requests", component: empty },
      { path: "/return-requests/:requestId", name: "return-request", component: ReturnRequestDetailView },
      { path: "/customers/:customerId", name: "customer", component: empty },
      { path: "/invoices/:invoiceId", name: "invoice", component: empty },
    ],
  });
  await router.push(`/return-requests/${requestId}`);
  const pinia = createPinia();
  setActivePinia(pinia);
  if (roles !== null) {
    useAuthStore().staff = staffWith(roles);
  }
  const wrapper = mount(ReturnRequestDetailView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("ReturnRequestDetailView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  const text = (id: string) => wrapper!.get(`[data-testid=${id}]`).text().replace(/\s+/g, " ");
  const dialog = (id: string) => page().get(`[data-testid=accept-dialog] [data-testid=${id}], [data-testid=reject-dialog] [data-testid=${id}]`);
  const dialogOpen = () => page().find("[data-testid=accept-dialog], [data-testid=reject-dialog]").exists();
  const quantities = () => page().findAll("[data-testid=accept-dialog] [data-testid=accept-quantity]");
  const settle = async (ms = 0) => {
    await flushPromises();
    await new Promise((done) => setTimeout(done, ms));
    await flushPromises();
  };
  const heading = (name: string) => [...document.querySelectorAll("h2")].find((element) => element.textContent?.trim() === name);

  async function open(testid: "accept-request" | "reject-request") {
    const opener = wrapper!.get(`[data-testid=${testid}]`);
    (opener.element as HTMLElement).focus();
    await opener.trigger("click");
    await settle();
  }

  async function submit() {
    await dialog("decision-submit").trigger("click");
    await settle(10);
  }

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

  describe("the request", () => {
    it("loads the request of the address and shows its number, status, kind, reason, description and date, with the crumbs of the list", async () => {
      serve(card({ kind: "complaint", reason: "defective", description: "Podeszwa pękła po tygodniu.\nZdjęcia w mailu." }));
      wrapper = await mountView();

      expect(mocks.get).toHaveBeenCalledWith(DETAIL, PATH);
      expect(wrapper.get("h1").text()).toBe("Zgłoszenie R-100001/1");
      const crumbs = wrapper.get("nav[aria-label=Okruszki]");
      expect(crumbs.text()).toMatch(/^Pulpit.*Zamówienia.*Zgłoszenia.*R-100001\/1$/);
      expect(crumbs.get("a[href='/return-requests']").text()).toBe("Zgłoszenia");
      expect(wrapper.get("[data-testid=request-status]").text()).toBe("Zgłoszone");
      expect(text("request-kind")).toBe("Reklamacja");
      expect(text("request-reason")).toBe("Produkt wadliwy");
      expect(wrapper.get("[data-testid=request-description]").element.textContent).toContain("Podeszwa pękła po tygodniu.\nZdjęcia w mailu.");
      expect(text("request-submitted-at")).toBe("12.11.2026, 11:00:00");
    });

    it("shows a dash for the reason and the description the customer did not give", async () => {
      serve(card());
      wrapper = await mountView();

      expect(text("request-reason")).toBe("—");
      expect(text("request-description")).toBe("—");
    });

    it("shows the lines with the pieces ordered, returned so far and requested, the quote of the requested pieces and the link to the order", async () => {
      serve(card());
      wrapper = await mountView();

      const rows = wrapper.findAll("[data-testid=request-line]");
      expect(rows.map((row) => row.findAll("td").map((cell) => cell.text().replace(/\s+/g, " ")))).toEqual([
        ["Buty szosowe Tarvik Asfalt 200 (czarne, 42)", "3", "1", "2"],
        ["Bidon", "1", "0", "1"],
      ]);
      expect(text("request-quote")).toBe("Kwota zwrotu zgłoszonych sztuk: 444,97 zł");
      expect(wrapper.get("[data-testid=request-order-link]").text()).toBe("R-100001");
      expect(wrapper.get("[data-testid=request-order-link]").attributes("href")).toBe("/orders/o-1");
      expect(text("request-order-status")).toBe("Dostarczone");
    });

    it("has no quote when the pieces no longer fit the order", async () => {
      serve(card({ quoteAmount: null }));
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=request-quote]").exists()).toBe(false);
    });

    it("has „Przyjmij” and „Odrzuć” only when the API lets the staff member decide", async () => {
      serve(card());
      wrapper = await mountView();
      expect(text("accept-request")).toBe("Przyjmij");
      expect(text("reject-request")).toBe("Odrzuć");
      expect(wrapper.find("[data-testid=request-decision]").exists()).toBe(false);
      wrapper.unmount();

      serve(card({ canDecide: false }));
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=accept-request]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=reject-request]").exists()).toBe(false);
      expect(text("request-decision")).toContain("O zgłoszeniu decydują administrator i obsługa klienta.");
    });

    it("shows who decided and when instead of the buttons for an accepted request, and the reason for a rejected one", async () => {
      serve(accepted());
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=accept-request]").exists()).toBe(false);
      expect(text("request-decided")).toMatch(/^13\.11\.2026, 10:00:00, anna$/);
      expect(wrapper.find("[data-testid=request-rejection-reason]").exists()).toBe(false);
      expect(wrapper.get("[data-testid=request-status]").text()).toBe("Przyjęte");
      wrapper.unmount();

      serve(rejected());
      wrapper = await mountView();
      expect(text("request-rejection-reason")).toBe("Termin minął.");
      expect(wrapper.get("[data-testid=request-status]").text()).toBe("Odrzucone");
    });

    it("says the request was not found, with a link to the list, and shows another read error with a retry", async () => {
      serve(404);
      wrapper = await mountView("nie-ma");
      expect(wrapper.get("h1").text()).toBe("Nie znaleziono zgłoszenia");
      expect(text("not-found")).toContain("Nie znaleźliśmy zgłoszenia.");
      expect(wrapper.get("[data-testid=to-list]").attributes("href")).toBe("/return-requests");
      wrapper.unmount();

      serve(500);
      wrapper = await mountView();
      expect(text("request-error")).toContain("Nie udało się pobrać zgłoszenia (HTTP 500).");
      serve(card());
      await wrapper.get("[data-testid=retry]").trigger("click");
      await settle();
      expect(wrapper.find("[data-testid=request-error]").exists()).toBe(false);
      expect(wrapper.get("h1").text()).toBe("Zgłoszenie R-100001/1");
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("tells a role without access that it has none, without a retry", async () => {
      serve(403);
      wrapper = await mountView();

      expect(text("request-error")).toBe("Nie masz dostępu do zgłoszeń.");
      expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
    });
  });

  describe("what the order adds", () => {
    const returned: Order["returns"][number] = {
      returnId: "r-1",
      sequence: 2,
      registeredAt: "2026-11-13T09:00:00+00:00",
      staffId: "u1",
      staffUsername: "anna",
      note: "Paczka dotarła",
      lines: [{ variantId: "v-1", quantity: 2, restockedQuantity: 2 }],
      refund: { amount: 39998, currency: "PLN", dueAt: "2026-11-27T09:00:00+00:00", overdue: false, completedAt: "2026-11-15T08:00:00+00:00", completedByStaffId: "u2", completedByUsername: "bartek", note: "Przelew wysłany" },
      restock: { restockedAt: "2026-11-14T10:00:00+00:00", staffId: "u3", staffUsername: "marek", note: null },
      requestId: "q-1",
    };
    const orderOfRequest = (overrides: Partial<Order> = {}) =>
      ({
        orderId: "o-1",
        customerId: "c-1",
        number: "R-100001",
        status: "delivered",
        version: 7,
        email: "anna.nowak@example.com",
        fullName: "Anna Nowak",
        phone: "+48600100200",
        lines: [{ productId: "p-1", sku: "TAR-200-42", image: null, variantId: "v-1", productName: "Buty szosowe Tarvik Asfalt 200", variantLabel: "czarne, 42", quantity: 3 }],
        deliveredAt: "2026-11-10T12:00:00+00:00",
        returns: [returned],
        ...overrides,
      }) as Order;
    const correctionOf = (sequence: number | null): OrderInvoice => ({
      invoiceId: `kor-${sequence}`,
      kind: "correction",
      correctionKind: "return",
      number: `KOR/${sequence}/11/2026`,
      issuedAt: "2026-11-13T09:00:05+00:00",
      totalGross: -39998,
      currency: "PLN",
      ksefStatus: "accepted",
      correctedInvoiceId: "fv-1",
      returnSequence: sequence,
    });

    it("shows the customer of the order with a link to their card, the SKU of the lines and the delivery", async () => {
      serve(card(), orderOfRequest());
      wrapper = await mountView("q-1", ["admin"]);

      expect(wrapper.get("[data-testid=request-customer-link]").text()).toBe("Anna Nowak");
      expect(wrapper.get("[data-testid=request-customer-link]").attributes("href")).toBe("/customers/c-1");
      expect(text("request-customer-email")).toBe("anna.nowak@example.com");
      expect(text("request-delivered-at")).toBe("10.11.2026, 13:00:00");
      expect(text("request-line-sku")).toBe("SKU: TAR-200-42");
    });

    it("shows the return of an accepted request: its amount, the refund made, the restock and its correction, and the whole history in time", async () => {
      serve(accepted(), orderOfRequest(), [correctionOf(1), correctionOf(2)]);
      wrapper = await mountView("q-1", ["admin"]);

      expect(text("return-sequence")).toBe("2 z 13.11.2026, 10:00:00");
      expect(text("return-amount")).toBe("399,98 zł");
      expect(text("return-refund")).toContain("Zwrócone");
      expect(text("return-restock")).toBe("Przyjęty na stan");
      expect(wrapper.get("[data-testid=return-correction]").text()).toBe("KOR/2/11/2026");
      expect(wrapper.get("[data-testid=return-correction]").attributes("href")).toBe("/invoices/kor-2");
      const history = wrapper.findAll("[data-testid=request-history] > li");
      expect(history.map((entry) => entry.attributes("data-testid"))).toEqual(["history-submitted", "history-decided", "history-corrected", "history-restocked", "history-refunded"]);
      expect(wrapper.get("[data-testid=history-decided]").text()).toContain("Przyjęte, zarejestrowano zwrot 2");
      expect(wrapper.get("[data-testid=history-decided]").text()).toContain("Paczka dotarła");
      expect(wrapper.get("[data-testid=history-refunded]").text()).toContain("bartek");
    });

    it("says a refund to do with its term, and leaves out the correction for a role without the invoices", async () => {
      serve(accepted(), orderOfRequest({ returns: [{ ...returned, refund: { ...returned.refund, completedAt: null, completedByStaffId: null, completedByUsername: null, note: null, overdue: true }, restock: null }] }), [correctionOf(2)]);
      wrapper = await mountView("q-1", ["warehouse"]);

      expect(text("return-refund")).toBe("Po terminiedo 27.11.2026, 10:00:00");
      expect(text("return-restock")).toBe("Czeka na przyjęcie");
      expect(wrapper.find("[data-testid=return-correction]").exists()).toBe(false);
      expect(mocks.get.mock.calls.some(([path]) => path === ORDER_INVOICES)).toBe(false);
      expect(wrapper.findAll("[data-testid=request-history] > li").map((entry) => entry.attributes("data-testid"))).toEqual(["history-submitted", "history-decided"]);
    });

    it("shows the term of the answer to a waiting complaint, marked when it has passed", async () => {
      serve(card({ kind: "complaint", reason: "defective", answerDueOn: "2026-11-26", answerOverdue: true }));
      wrapper = await mountView();

      expect(text("request-answer-due")).toBe("Termin odpowiedzi: 26.11.2026 Po terminie");
    });

    it("says in the customer and the return that the order cannot be read", async () => {
      serve(accepted(), 500);
      wrapper = await mountView();

      expect(text("request-customer-state")).toBe("Nie udało się wczytać danych klienta z zamówienia.");
      expect(wrapper.find("[data-testid=request-customer-email]").exists()).toBe(false);
      expect(text("request-return")).toContain("Nie udało się wczytać zwrotu z zamówienia.");
    });

    it("says that the documents cannot be read in the place of the correction", async () => {
      serve(accepted(), orderOfRequest());
      const served = mocks.get.getMockImplementation()!;
      mocks.get.mockImplementation(async (path: string, options?: unknown) => (path === ORDER_INVOICES ? { data: undefined, response: { status: 500 } } : served(path, options)));
      wrapper = await mountView("q-1", ["admin"]);

      expect(text("return-correction-error")).toBe("Nie udało się wczytać dokumentów zamówienia.");
      expect(wrapper.find("[data-testid=return-correction]").exists()).toBe(false);
    });

    it("never shows the customer of the previous request while the order of the next one is on its way", async () => {
      const next = card({ id: "q-2", number: "R-100002/1", orderId: "o-2", orderNumber: "R-100002" });
      mocks.get.mockImplementation(async (path: string, options?: { params: { path: Record<string, string> } }) => {
        const keys = options?.params.path ?? {};
        if (path === ORDER) {
          return keys.orderId === "o-1" ? { data: orderOfRequest(), response: { status: 200 } } : new Promise(() => {});
        }
        if (path === ORDER_INVOICES) {
          return { data: { items: [] }, response: { status: 200 } };
        }
        return { data: keys.requestId === "q-2" ? next : card(), response: { status: 200 } };
      });
      wrapper = await mountView("q-1", ["admin"]);
      expect(text("request-customer-email")).toBe("anna.nowak@example.com");

      await wrapper.router.push("/return-requests/q-2");
      await flushPromises();

      expect(text("request-customer-state")).toBe("Wczytywanie danych klienta…");
      expect(wrapper.text()).not.toContain("anna.nowak@example.com");
      expect(wrapper.find("[data-testid=request-line-sku]").exists()).toBe(false);
    });
  });

  describe("the acceptance", () => {
    it("opens on the pieces requested, with the quote of the API, and the focus on the first field", async () => {
      serve(card());
      wrapper = await mountView();

      await open("accept-request");

      expect(page().get("[role=dialog] h2").text()).toBe("Przyjąć zgłoszenie R-100001/1?");
      expect(quantities().map((field) => (field.element as HTMLInputElement).value)).toEqual(["2", "1"]);
      expect(page().findAll("[data-testid=accept-dialog] label").map((label) => label.text()).slice(0, 2)).toEqual(["Buty szosowe Tarvik Asfalt 200 (czarne, 42)", "Bidon"]);
      expect(dialog("accept-quote").text().replace(/\s+/g, " ")).toBe("Kwota zwrotu: 444,97 zł");
      expect(document.activeElement).toBe(quantities()[0]!.element);
      expect(mocks.post).not.toHaveBeenCalled();
    });

    it("asks the API for the refund of the pieces typed once the staff member stops typing, and leaves out the lines with none", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockImplementation(async () => ({ data: { amount: 19999, currency: "PLN" }, response: { status: 200 } }));
      await open("accept-request");

      await quantities()[0]!.setValue("1");
      await quantities()[1]!.setValue("0");
      expect(dialog("accept-quote").text()).toBe("Liczymy kwotę zwrotu…");
      await settle(350);

      expect(mocks.post).toHaveBeenCalledTimes(1);
      expect(mocks.post).toHaveBeenCalledWith(RETURN_QUOTE, { params: { path: { orderId: "o-1" } }, body: { lines: [{ variantId: "v-1", quantity: 1 }] } });
      expect(dialog("accept-quote").text().replace(/\s+/g, " ")).toBe("Kwota zwrotu: 199,99 zł");
    });

    it("sends the version of the card, the note and the pieces edited, and adopts the card the API answers with, with a toast", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: accepted(), response: { status: 200 } });
      await open("accept-request");

      await quantities()[0]!.setValue("1");
      await dialog("decision-text").setValue("Zwrot za jedną parę");
      await submit();

      expect(mocks.post).toHaveBeenCalledWith(ACCEPTANCE, {
        ...PATH,
        body: { version: 4, note: "Zwrot za jedną parę", lines: [{ variantId: "v-1", quantity: 1 }, { variantId: "v-2", quantity: 1 }] },
      });
      expect(successToast).toHaveBeenCalledWith("Zgłoszenie przyjęte. Zwrot jest w zamówieniu.");
      expect(dialogOpen()).toBe(false);
      // The card is the one of the answer: no read follows the decision.
      expect(cardReads()).toBe(1);
      expect(wrapper.get("[data-testid=request-status]").text()).toBe("Przyjęte");
      expect(wrapper.find("[data-testid=accept-request]").exists()).toBe(false);
      expect(text("request-decided")).toMatch(/anna$/);
      // The buttons are gone with the decision: the focus goes to the heading „Decyzja”.
      expect(document.activeElement).toBe(heading("Decyzja"));
    });

    it("refuses a blank note without a request, with the error at the note and the focus on it", async () => {
      serve(card());
      wrapper = await mountView();
      await open("accept-request");

      await dialog("decision-text").setValue("   ");
      await submit();

      expect(mocks.post).not.toHaveBeenCalled();
      expect(dialog("decision-text-error").text()).toBe("Podaj notatkę zwrotu.");
      expect(document.activeElement).toBe(dialog("decision-text").element);
      expect(dialogOpen()).toBe(true);
    });

    it("returns the focus to the button that opened the window when it is still there", async () => {
      serve(card());
      wrapper = await mountView();
      // A card that may be decided again (another version): the button stays.
      mocks.post.mockResolvedValue({ data: card({ version: 5 }), response: { status: 200 } });
      await open("accept-request");
      await dialog("decision-text").setValue("Przyjęte");

      await submit();

      expect(dialogOpen()).toBe(false);
      expect(document.activeElement).toBe(wrapper.get("[data-testid=accept-request]").element);
    });

    it("refuses pieces that are not whole numbers at the field, without a request", async () => {
      serve(card());
      wrapper = await mountView();
      await open("accept-request");
      await dialog("decision-text").setValue("Przyjęte");
      mocks.post.mockClear();

      await quantities()[1]!.setValue("1.5");
      await submit();

      expect(mocks.post.mock.calls.filter(([path]) => path === ACCEPTANCE)).toHaveLength(0);
      expect(quantities()[1]!.attributes("aria-invalid")).toBe("true");
      expect(page().get("#accept-quantity-1-error").text()).toBe("Podaj liczbę sztuk od 0.");
      expect(document.activeElement).toBe(quantities()[1]!.element);
    });

    it("puts the violations of the API at the field of the line and at the note, with the focus on the first, and leaves the window open", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({
        data: undefined,
        error: {
          violations: [
            { propertyPath: "lines[0].quantity", title: "Nie możesz przyjąć więcej sztuk, niż zgłoszono." },
            { propertyPath: "note", title: "Notatka może mieć najwyżej 500 znaków." },
          ],
        },
        response: { status: 422 },
      });
      await open("accept-request");
      await dialog("decision-text").setValue("Przyjęte");

      await submit();

      expect(page().get("#accept-quantity-0-error").text()).toBe("Nie możesz przyjąć więcej sztuk, niż zgłoszono.");
      expect(quantities()[0]!.attributes("aria-invalid")).toBe("true");
      expect(dialog("decision-text-error").text()).toBe("Notatka może mieć najwyżej 500 znaków.");
      expect(page().find("[data-testid=decision-error]").exists()).toBe(false);
      expect(document.activeElement).toBe(quantities()[0]!.element);
      expect(dialogOpen()).toBe(true);
    });

    it("says a 422 about no field in the window, and the 403 of a role that may not decide", async () => {
      serve(card());
      wrapper = await mountView();
      await open("accept-request");
      await dialog("decision-text").setValue("Przyjęte");

      mocks.post.mockResolvedValueOnce({ data: undefined, error: { violations: [{ propertyPath: "lines", title: "Przyjmij co najmniej jedną sztukę." }] }, response: { status: 422 } });
      await submit();
      expect(dialog("decision-error").text()).toBe("Przyjmij co najmniej jedną sztukę.");
      expect(document.activeElement).toBe(dialog("decision-error").element);

      mocks.post.mockResolvedValueOnce({ data: undefined, response: { status: 403 } });
      await submit();
      expect(dialog("decision-error").text()).toBe("Nie masz uprawnień do decyzji o zgłoszeniu.");
    });

    it("says the result is not known after a request that did not reach the API, and after a 5xx, and keeps the window and the card", async () => {
      serve(card());
      wrapper = await mountView();
      await open("accept-request");
      await dialog("decision-text").setValue("Przyjęte");

      mocks.post.mockRejectedValueOnce(new TypeError("Failed to fetch"));
      await submit();
      expect(dialog("decision-error").text()).toBe(ACCEPT_UNKNOWN_MESSAGE);

      mocks.post.mockResolvedValueOnce({ data: undefined, error: { status: 500 }, response: { status: 500 } });
      await submit();
      expect(dialog("decision-error").text()).toBe(ACCEPT_UNKNOWN_MESSAGE);
      expect(dialogOpen()).toBe(true);
      expect(successToast).not.toHaveBeenCalled();
      // Nothing is sent again by the panel and nothing is read: the staff member checks the card themselves.
      expect(mocks.post.mock.calls.filter(([path]) => path === ACCEPTANCE)).toHaveLength(2);
      expect(cardReads()).toBe(1);
      expect(wrapper.get("[data-testid=request-status]").text()).toBe("Zgłoszone");
    });

    it("closes the window on a 409, says why on the page, reads the card again and puts the focus on the message", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { type: "tag:piotrp321.github.io,2026:shop/problems/return-request-decided", status: 409, detail: "Zgłoszenie rozpatrzył już inny pracownik." }, response: { status: 409 } });
      await open("accept-request");
      await dialog("decision-text").setValue("Przyjęte");
      serve(rejected());

      await submit();

      expect(dialogOpen()).toBe(false);
      expect(text("request-conflict")).toBe("Zgłoszenie rozpatrzył już inny pracownik.");
      expect(cardReads()).toBe(2);
      expect(wrapper.get("[data-testid=request-status]").text()).toBe("Odrzucone");
      expect(wrapper.find("[data-testid=accept-request]").exists()).toBe(false);
      expect(document.activeElement).toBe(wrapper.get("[data-testid=request-conflict]").element);
    });

    it("says the card changed in the words of the panel when the 409 has no text", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { status: 409 }, response: { status: 409 } });
      await open("accept-request");
      await dialog("decision-text").setValue("Przyjęte");

      await submit();

      expect(text("request-conflict")).toBe(CONFLICT_MESSAGE);
    });

    it("takes no typing and no second decision while the first is on the way", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockReturnValue(new Promise(() => {}));
      await open("accept-request");
      await dialog("decision-text").setValue("Przyjęte");

      await dialog("decision-submit").trigger("click");
      await dialog("decision-submit").trigger("click");
      await settle();

      expect(quantities().map((field) => field.attributes("readonly"))).toEqual(["", ""]);
      expect(dialog("decision-submit").attributes("aria-disabled")).toBe("true");
      expect(mocks.post.mock.calls.filter(([path]) => path === ACCEPTANCE)).toHaveLength(1);
    });
  });

  describe("the rejection", () => {
    it("opens on the field of the reason, which is required, with the focus there and nothing sent for a blank one", async () => {
      serve(card());
      wrapper = await mountView();

      await open("reject-request");

      expect(page().get("[role=dialog] h2").text()).toBe("Odrzucić zgłoszenie R-100001/1?");
      expect(page().find("[data-testid=reject-dialog] [data-testid=accept-quantity]").exists()).toBe(false);
      expect(document.activeElement).toBe(dialog("decision-text").element);

      await dialog("decision-text").setValue("   ");
      await submit();

      expect(mocks.post).not.toHaveBeenCalled();
      expect(dialog("decision-text-error").text()).toBe("Podaj powód odrzucenia. Klient dostanie go e-mailem.");
      expect(dialog("decision-text").attributes("aria-invalid")).toBe("true");
      expect(document.activeElement).toBe(dialog("decision-text").element);
    });

    it("sends the version of the card and the reason, and adopts the card the API answers with, with a toast", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: rejected(), response: { status: 200 } });
      await open("reject-request");

      await dialog("decision-text").setValue("Termin minął.");
      await submit();

      expect(mocks.post).toHaveBeenCalledWith(REJECTION, { ...PATH, body: { version: 4, reason: "Termin minął." } });
      expect(successToast).toHaveBeenCalledWith("Zgłoszenie odrzucone. Klient dostanie e-mail z powodem.");
      expect(dialogOpen()).toBe(false);
      expect(text("request-rejection-reason")).toBe("Termin minął.");
      expect(wrapper.get("[data-testid=request-status]").text()).toBe("Odrzucone");
      expect(document.activeElement).toBe(heading("Decyzja"));
    });

    it("puts a 422 about the reason at its field, with the focus there", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { violations: [{ propertyPath: "reason", title: "Powód może mieć najwyżej 500 znaków." }] }, response: { status: 422 } });
      await open("reject-request");

      await dialog("decision-text").setValue("Za późno");
      await submit();

      expect(dialog("decision-text-error").text()).toBe("Powód może mieć najwyżej 500 znaków.");
      expect(page().find("[data-testid=decision-error]").exists()).toBe(false);
      expect(document.activeElement).toBe(dialog("decision-text").element);
    });

    it("says the result is not known after a 5xx, in the words of the rejection", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { status: 502 }, response: { status: 502 } });
      await open("reject-request");

      await dialog("decision-text").setValue("Za późno");
      await submit();

      expect(dialog("decision-error").text()).toBe(REJECT_UNKNOWN_MESSAGE);
      expect(dialogOpen()).toBe(true);
    });

    it("reads the card again after a 409 and shows the conflict on the page", async () => {
      serve(card());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { status: 409, detail: "Zgłoszenie zmieniło się w międzyczasie." }, response: { status: 409 } });
      await open("reject-request");
      serve(card({ version: 5 }));

      await dialog("decision-text").setValue("Za późno");
      await submit();

      expect(text("request-conflict")).toBe("Zgłoszenie zmieniło się w międzyczasie.");
      expect(cardReads()).toBe(2);
      expect(document.activeElement).toBe(wrapper.get("[data-testid=request-conflict]").element);
    });
  });
});

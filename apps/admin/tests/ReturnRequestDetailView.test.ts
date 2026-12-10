import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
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
    ...overrides,
  };
}

const accepted = (overrides: Partial<ReturnRequest> = {}) =>
  card({ status: "accepted", version: 5, canDecide: false, quoteAmount: null, decidedAt: "2026-11-13T09:00:00+00:00", decidedBy: { staffId: "u1", username: "anna" }, returnId: "r-1", ...overrides });
const rejected = (overrides: Partial<ReturnRequest> = {}) =>
  card({ status: "rejected", version: 5, canDecide: false, quoteAmount: null, decidedAt: "2026-11-13T09:00:00+00:00", decidedBy: { staffId: "u1", username: "anna" }, rejectionReason: "Termin minął.", ...overrides });

function serve(data: ReturnRequest | number) {
  mocks.get.mockImplementation(async () => (typeof data === "number" ? { data: undefined, response: { status: data } } : { data, response: { status: 200 } }));
}

/** The windows are teleported to <body>, so a query through the whole document finds them. */
const page = () => new DOMWrapper(document.body);

async function mountView(requestId = "q-1") {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/return-requests", name: "return-requests", component: empty },
      { path: "/return-requests/:requestId", name: "return-request", component: ReturnRequestDetailView },
    ],
  });
  await router.push(`/return-requests/${requestId}`);
  const pinia = createPinia();
  setActivePinia(pinia);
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
      expect(mocks.get).toHaveBeenCalledTimes(1);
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
      expect(mocks.get).toHaveBeenCalledTimes(1);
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
      expect(mocks.get).toHaveBeenCalledTimes(2);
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
      expect(mocks.get).toHaveBeenCalledTimes(2);
      expect(document.activeElement).toBe(wrapper.get("[data-testid=request-conflict]").element);
    });
  });
});

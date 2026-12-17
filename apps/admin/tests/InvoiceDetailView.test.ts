import { flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { useAuthStore } from "@/stores/auth";
import InvoiceDetailView from "@/views/InvoiceDetailView.vue";

type Invoice = components["schemas"]["BackofficeInvoice"];
type Answer = { data?: unknown; error?: unknown; response: { status: number } };

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), saveFile: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));
vi.mock("@/csv/csvExport", () => ({ saveFile: mocks.saveFile }));

const CARD = "/api/v1/admin/invoices/{invoiceId}";

function card(overrides: Partial<Invoice> = {}): Invoice {
  return {
    invoiceId: "i1",
    kind: "invoice",
    correctionKind: null,
    number: "FV/1/12/2026",
    version: 3,
    orderId: "o1",
    orderNumber: "R-100001",
    customerId: "customer-1",
    issuedAt: "2026-12-02T10:15:00+00:00",
    saleDate: "2026-12-02",
    paidAt: "2026-12-02T10:10:00+00:00",
    seller: { name: "Sklep Sp. z o.o.", nip: "1234563218", street: "Prosta 1", postalCode: "00-001", city: "Warszawa", country: "PL" },
    buyer: { type: "company", name: "Nowak Sp. z o.o.", nip: "5260250274", street: "Długa 1", postalCode: "00-950", city: "Warszawa", country: "PL" },
    currentBuyer: { type: "company", name: "Nowak Sp. z o.o.", nip: "5260250274", street: "Długa 1", postalCode: "00-950", city: "Warszawa", country: "PL" },
    buyerEmail: "anna.nowak@example.com",
    personalDataRemoved: false,
    lines: [{ name: "Kubek", quantity: 2, unitGross: 12300, rateBp: 2300, discount: 0, gross: 24600 }],
    rates: [{ rateBp: 2300, gross: 24600, net: 20000, vat: 4600 }],
    totalGross: 24600,
    totalNet: 20000,
    totalVat: 4600,
    currency: "PLN",
    corrected: null,
    correctionReason: null,
    ksef: { status: "accepted", reference: "REF-1", number: "5260250274-20261202-ABC", acceptedAt: "2026-12-02T10:20:00+00:00", error: null },
    // The API lists every document of the order, the shown one included.
    related: [
      { invoiceId: "i1", kind: "invoice", correctionKind: null, number: "FV/1/12/2026", issuedAt: "2026-12-02T10:15:00+00:00", totalGross: 24600, currency: "PLN", ksefStatus: "accepted", correctedInvoiceId: null, returnSequence: null },
    ],
    actions: { downloadUpo: true, retryKsef: false, resendEmail: true, correctBuyer: true },
    ...overrides,
  };
}

/** Serves the card (an invoice, or a status) to every read of it, and `files` to the reads of the files. */
function serve(shown: Invoice | number = card(), files: Record<string, Answer> = {}) {
  mocks.get.mockImplementation(async (path: string) => {
    if (path !== CARD) {
      return files[path] ?? { data: new Blob(["%PDF"]), response: { status: 200 } };
    }
    return typeof shown === "number" ? { data: undefined, response: { status: shown } } : { data: structuredClone(shown), response: { status: 200 } };
  });
}

function screen() {
  vi.stubGlobal("matchMedia", (query: string) => ({
    matches: true,
    media: query,
    addEventListener: () => undefined,
    removeEventListener: () => undefined,
    addListener: () => undefined,
    removeListener: () => undefined,
  }));
}

async function mountView(roles: string[] = ["admin"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/customers/:customerId", name: "customer", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/invoices", name: "invoices", component: empty },
      { path: "/invoices/:invoiceId", name: "invoice", component: InvoiceDetailView },
    ],
  });
  await router.push("/invoices/i1");
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const wrapper = mount(InvoiceDetailView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

/** A request that waits for the test to answer it. */
function pending() {
  let resolve: (answer: Answer) => void = () => undefined;
  const promise = new Promise<Answer>((done) => {
    resolve = done;
  });
  return { promise, resolve };
}

describe("InvoiceDetailView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;
  let errorToast: MockInstance<typeof toast.error>;

  const text = (id: string) => wrapper!.get(`[data-testid=${id}]`).text().replace(/\s+/g, " ");
  const lines = (id: string) => wrapper!.findAll(`[data-testid=${id}] > span`).map((line) => line.text());
  const inBody = (selector: string) => document.body.querySelector<HTMLElement>(selector);
  const bodyButton = (label: string) => [...document.body.querySelectorAll<HTMLButtonElement>("[role=alertdialog] button")].find((button) => button.textContent?.trim() === label);
  const cardReads = () => mocks.get.mock.calls.filter(([path]) => path === CARD).length;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.saveFile.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
    errorToast = vi.spyOn(toast, "error").mockImplementation(() => 1);
    screen();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  describe("the copy of the document", () => {
    it("has the kind and the number as the H1, the state in KSeF by it and the crumbs „Pulpit › Zamówienia › Faktury › number”", async () => {
      serve();
      wrapper = await mountView();

      expect(wrapper.get("h1").text()).toBe("Faktura VAT FV/1/12/2026");
      expect(text("ksef-status")).toBe("KSeF: Przyjęty");
      expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Zamówienia.*Faktury.*FV\/1\/12\/2026$/);
    });

    it("shows the parties, the lines, the rates, the totals, the order and the state in KSeF with its number", async () => {
      serve();
      wrapper = await mountView();

      expect(lines("seller")).toEqual(["Sklep Sp. z o.o.", "NIP 1234563218", "Prosta 1", "00-001 Warszawa"]);
      expect(lines("buyer")).toEqual(["Nowak Sp. z o.o.", "NIP 5260250274", "Długa 1", "00-950 Warszawa", "anna.nowak@example.com"]);
      expect(text("line-name")).toBe("Kubek");
      expect(text("line-gross")).toBe("246,00 zł");
      expect(text("rates")).toContain("23%");
      expect(text("rates")).toContain("200,00 zł");
      expect(text("total-gross")).toBe("246,00 zł");
      expect(text("sale-date")).toBe("2.12.2026");
      expect(wrapper.get("[data-testid=order-link]").attributes("href")).toBe("/orders/o1");
      expect(text("ksef-number")).toBe("5260250274-20261202-ABC");
      expect(wrapper.find("[data-testid=ksef-error]").exists()).toBe(false);
      expect(text("related-empty")).toBe("Zamówienie nie ma innych dokumentów.");
    });

    it("shows a correction with the corrected document, its reason, the error of KSeF and the related documents leading to their cards", async () => {
      serve(
        card({
          kind: "correction",
          correctionKind: "zero",
          number: "KOR/1/12/2026",
          corrected: { invoiceId: "i0", number: "FV/1/12/2026" },
          correctionReason: "Zmiana nabywcy",
          ksef: { status: "rejected", reference: "REF-2", number: null, acceptedAt: null, error: { code: 450, description: "Błędny NIP" } },
          related: [
            { invoiceId: "i1", kind: "correction", correctionKind: "zero", number: "KOR/1/12/2026", issuedAt: "2026-12-02T10:15:00+00:00", totalGross: -24600, currency: "PLN", ksefStatus: "rejected", correctedInvoiceId: "i0", returnSequence: null },
            { invoiceId: "i0", kind: "invoice", correctionKind: null, number: "FV/1/12/2026", issuedAt: "2026-12-01T10:00:00+00:00", totalGross: 24600, currency: "PLN", ksefStatus: "accepted", correctedInvoiceId: null, returnSequence: null },
          ],
        }),
      );
      wrapper = await mountView();

      expect(wrapper.get("h1").text()).toBe("Korekta do zera KOR/1/12/2026");
      expect(text("ksef-status")).toBe("KSeF: Odrzucony");
      expect(wrapper.get("[data-testid=corrected-link]").attributes("href")).toBe("/invoices/i0");
      expect(text("correction-reason")).toBe("Zmiana nabywcy");
      expect(text("ksef-error")).toBe("Błąd 450: Błędny NIP");
      expect(wrapper.findAll("[data-testid=related-document]")).toHaveLength(1);
      const related = wrapper.get("[data-testid=related-document]");
      expect(related.get("a").attributes("href")).toBe("/invoices/i0");
      expect(related.text()).toContain("Faktura VAT");
    });

    it("says „Dane usunięte” for a buyer whose data the retention removed", async () => {
      serve(card({ buyer: { type: "removed", name: "", nip: null, street: "", postalCode: "", city: "", country: "PL" }, buyerEmail: null, personalDataRemoved: true }));
      wrapper = await mountView();

      expect(text("buyer")).toBe("Dane usunięte");
    });

    it("says that the document does not exist with a link back to the list", async () => {
      serve(404);
      wrapper = await mountView();

      expect(wrapper.get("h1").text()).toBe("Nie znaleziono dokumentu");
      expect(text("not-found")).toContain("Nie znaleźliśmy dokumentu.");
      expect(wrapper.get("[data-testid=to-list]").attributes("href")).toBe("/invoices");
    });

    it("shows the error with a retry that loads the card and focuses the H1, and a 403 without one", async () => {
      serve(500);
      wrapper = await mountView();
      expect(text("invoice-error")).toContain("Nie udało się pobrać dokumentu (HTTP 500).");

      serve();
      await wrapper.get("[data-testid=retry]").trigger("click");
      await flushPromises();
      expect(wrapper.get("h1").text()).toBe("Faktura VAT FV/1/12/2026");
      expect(document.activeElement).toBe(wrapper.get("h1").element);
      wrapper.unmount();

      serve(403);
      wrapper = await mountView();
      expect(text("invoice-error")).toContain("Nie masz dostępu do faktur.");
      expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
    });
  });

  describe("the files", () => {
    it("offers PDF and XML always and the UPO and the actions only when the API allows them", async () => {
      serve(card({ ksef: { status: "pending", reference: "REF-1", number: null, acceptedAt: null, error: null }, actions: { downloadUpo: false, retryKsef: false, resendEmail: false, correctBuyer: false } }));
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=download-pdf]").exists()).toBe(true);
      expect(wrapper.find("[data-testid=download-xml]").exists()).toBe(true);
      for (const id of ["download-upo", "resend-email", "retry-ksef", "correct-buyer"]) {
        expect(wrapper.find(`[data-testid=${id}]`).exists()).toBe(false);
      }
    });

    it.each([
      ["download-pdf", "/api/v1/admin/invoices/{invoiceId}/pdf", "FV-1-12-2026.pdf"],
      ["download-xml", "/api/v1/admin/invoices/{invoiceId}/xml", "FV-1-12-2026.xml"],
      ["download-upo", "/api/v1/admin/invoices/{invoiceId}/upo", "UPO-FV-1-12-2026.xml"],
    ])("%s reads the file as a blob and saves it under the name of the API", async (button, path, name) => {
      serve();
      wrapper = await mountView();

      await wrapper.get(`[data-testid=${button}]`).trigger("click");
      await flushPromises();

      expect(mocks.get).toHaveBeenCalledWith(path, { params: { path: { invoiceId: "i1" } }, parseAs: "blob" });
      expect(mocks.saveFile).toHaveBeenCalledWith(expect.any(Blob), name);
    });

    it("says why the UPO was not given when the state changed meanwhile, and saves nothing", async () => {
      serve(card(), { "/api/v1/admin/invoices/{invoiceId}/upo": { data: undefined, response: { status: 409 } } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=download-upo]").trigger("click");
      await flushPromises();

      expect(text("file-error")).toBe("UPO jest tylko dla dokumentu przyjętego w KSeF. Odśwież kartę.");
      expect(wrapper.get("[data-testid=file-error]").attributes("aria-live")).toBe("polite");
      expect(mocks.saveFile).not.toHaveBeenCalled();
    });
  });

  describe("print", () => {
    function tab() {
      return { location: { href: "" }, close: vi.fn(), opener: {} as unknown };
    }

    beforeEach(() => {
      URL.createObjectURL = vi.fn(() => "blob:pdf-1");
      URL.revokeObjectURL = vi.fn();
    });

    it("opens the tab at the click, reads the PDF with the request of „Pobierz PDF” and shows it in that tab from a blob address", async () => {
      const opened = tab();
      const open = vi.spyOn(window, "open").mockReturnValue(opened as unknown as Window);
      serve();
      wrapper = await mountView();

      mocks.get.mockClear();
      const click = wrapper.get("[data-testid=print]").trigger("click");
      expect(open).toHaveBeenCalledWith("", "_blank");
      await click;
      await flushPromises();

      expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/invoices/{invoiceId}/pdf", { params: { path: { invoiceId: "i1" } }, parseAs: "blob" });
      expect(URL.createObjectURL).toHaveBeenCalledWith(expect.any(Blob));
      expect(opened.location.href).toBe("blob:pdf-1");
      expect(opened.close).not.toHaveBeenCalled();
      expect(mocks.saveFile).not.toHaveBeenCalled();
    });

    it("closes the tab and says the refusal next to the buttons when the PDF was not given", async () => {
      const opened = tab();
      vi.spyOn(window, "open").mockReturnValue(opened as unknown as Window);
      serve(card(), { "/api/v1/admin/invoices/{invoiceId}/pdf": { data: undefined, response: { status: 500 } } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=print]").trigger("click");
      await flushPromises();

      expect(opened.close).toHaveBeenCalledTimes(1);
      expect(URL.createObjectURL).not.toHaveBeenCalled();
      expect(text("file-error")).toBe("Nie udało się pobrać pliku (HTTP 500).");
      expect(wrapper.get("[data-testid=file-error]").attributes("aria-live")).toBe("polite");
    });

    it("says that the browser blocked the tab and reads no PDF", async () => {
      vi.spyOn(window, "open").mockReturnValue(null);
      serve();
      wrapper = await mountView();

      mocks.get.mockClear();
      await wrapper.get("[data-testid=print]").trigger("click");
      await flushPromises();

      expect(mocks.get).not.toHaveBeenCalled();
      expect(text("file-error")).toBe("Przeglądarka zablokowała nową kartę. Zezwól tej stronie na wyskakujące okna albo pobierz PDF.");
    });
  });

  describe("the card of the customer", () => {
    it("leads to it from the buyer, and has no link for a document without a customer", async () => {
      serve();
      wrapper = await mountView();
      expect(wrapper.get("[data-testid=customer-link]").attributes("href")).toBe("/customers/customer-1");
      wrapper.unmount();

      serve(card({ customerId: null }));
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=customer-link]").exists()).toBe(false);
    });
  });

  describe("the email to the buyer", () => {
    async function confirmResend(answer: Answer) {
      serve();
      wrapper = await mountView();
      mocks.post.mockResolvedValue(answer);
      wrapper.get<HTMLButtonElement>("[data-testid=resend-email]").element.focus();
      await wrapper.get("[data-testid=resend-email]").trigger("click");
      await flushPromises();
      expect(document.body.textContent).toContain("Wysłać ponownie FV/1/12/2026?");
      bodyButton("Wyślij e-mail")!.click();
      await flushPromises();
    }

    it("sends it after the confirmation, closes the dialog, says where it went and gives the focus back to the button", async () => {
      await confirmResend({ data: { email: "anna.nowak@example.com" }, response: { status: 202 } });

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/invoices/{invoiceId}/email", { params: { path: { invoiceId: "i1" } } });
      expect(successToast).toHaveBeenCalledWith("Wysłaliśmy dokument na adres anna.nowak@example.com.");
      expect(inBody("[role=alertdialog]")).toBeNull();
      expect(document.activeElement).toBe(wrapper!.get("[data-testid=resend-email]").element);
    });

    it("says the refusal of the API in the dialog (no address, the limit) and keeps it open", async () => {
      await confirmResend({ error: { detail: "Dokument nie ma adresu e-mail nabywcy." }, response: { status: 422 } });

      const alert = inBody("[role=alertdialog] [role=alert]");
      expect(alert?.textContent).toContain("Dokument nie ma adresu e-mail nabywcy.");
      expect(document.activeElement).toBe(alert);
      expect(successToast).not.toHaveBeenCalled();
    });

    it("says that the result is not known after a 5xx, never that the email failed", async () => {
      await confirmResend({ response: { status: 502 } });

      expect(inBody("[role=alertdialog] [role=alert]")?.textContent).toContain("Nie wiemy, czy e-mail został wysłany.");
    });
  });

  describe("the retry of KSeF", () => {
    async function confirmRetry(answer: Answer) {
      serve(card({ ksef: { status: "rejected", reference: "REF-1", number: null, acceptedAt: null, error: { code: 450, description: "Błędny NIP" } }, actions: { downloadUpo: false, retryKsef: true, resendEmail: true, correctBuyer: true } }));
      wrapper = await mountView();
      mocks.post.mockResolvedValue(answer);
      await wrapper.get("[data-testid=retry-ksef]").trigger("click");
      await flushPromises();
      expect(document.body.textContent).toContain("Wysłać ponownie FV/1/12/2026 do KSeF?");
      serve(card({ ksef: { status: "queued", reference: null, number: null, acceptedAt: null, error: null }, actions: { downloadUpo: false, retryKsef: false, resendEmail: true, correctBuyer: true } }));
      bodyButton("Ponów wysyłkę do KSeF")!.click();
      await flushPromises();
    }

    it("queues the document again, reads the card again and drops the button the API no longer allows, focusing the card of the actions", async () => {
      await confirmRetry({ data: {}, response: { status: 202 } });

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/invoices/{invoiceId}/ksef-retry", { params: { path: { invoiceId: "i1" } } });
      expect(cardReads()).toBe(2);
      expect(text("ksef-status")).toBe("KSeF: W kolejce");
      expect(wrapper!.find("[data-testid=retry-ksef]").exists()).toBe(false);
      expect(successToast).toHaveBeenCalledWith("Dokument wrócił do kolejki KSeF.");
      expect(document.activeElement?.textContent).toBe("Pliki i akcje");
    });

    it("says a 409 in the dialog and shows the state of the card read again", async () => {
      await confirmRetry({ error: { detail: "Ponowić można tylko dokument odrzucony przez KSeF." }, response: { status: 409 } });

      expect(inBody("[role=alertdialog] [role=alert]")?.textContent).toContain("Ponowić można tylko dokument odrzucony przez KSeF.");
      expect(cardReads()).toBe(2);
      expect(text("ksef-status")).toBe("KSeF: W kolejce");
    });

    it("does not read the card again when the result is not known", async () => {
      await confirmRetry({ response: { status: 500 } });

      expect(inBody("[role=alertdialog] [role=alert]")?.textContent).toContain("Nie wiemy, czy dokument wrócił do kolejki KSeF.");
      expect(cardReads()).toBe(1);
    });
  });

  describe("the correction of the buyer", () => {
    const field = (id: string) => inBody(`[data-testid=buyer-correction-dialog] [data-testid=${id}]`) as HTMLInputElement | null;

    async function openCorrection(shown = card()) {
      serve(shown);
      wrapper = await mountView();
      wrapper.get<HTMLButtonElement>("[data-testid=correct-buyer]").element.focus();
      await wrapper.get("[data-testid=correct-buyer]").trigger("click");
      await flushPromises();
    }

    async function type(id: string, value: string) {
      const input = field(id)!;
      input.value = value;
      input.dispatchEvent(new Event("input"));
      await flushPromises();
    }

    async function submit() {
      inBody("[data-testid=buyer-correction-submit]")!.click();
      await flushPromises();
    }

    it("keeps the card of the document the view moved to when the answer of the correction comes late", async () => {
      await openCorrection();
      await type("buyer-city", "Kraków");
      const request = pending();
      mocks.post.mockReturnValue(request.promise);
      inBody("[data-testid=buyer-correction-submit]")!.click();
      await flushPromises();
      const other = card({ invoiceId: "i9", number: "FV/9/12/2026" });
      mocks.get.mockImplementation(async (_path: string, options: { params: { path: { invoiceId: string } } }) =>
        options.params.path.invoiceId === "i9" ? { data: structuredClone(other), response: { status: 200 } } : { data: card(), response: { status: 200 } },
      );
      await wrapper!.router.push("/invoices/i9");
      await flushPromises();

      request.resolve({ data: card({ version: 4 }), response: { status: 201 } });
      await flushPromises();

      expect(wrapper!.get("h1").text()).toBe("Faktura VAT FV/9/12/2026");
    });

    it("opens filled with the buyer of the document, focused on the name, the NIP only for a company", async () => {
      await openCorrection();

      expect(field("buyer-name")?.value).toBe("Nowak Sp. z o.o.");
      expect(field("buyer-nip")?.value).toBe("5260250274");
      expect(field("buyer-street")?.value).toBe("Długa 1");
      expect(field("buyer-postal-code")?.value).toBe("00-950");
      expect(field("buyer-city")?.value).toBe("Warszawa");
      expect(document.activeElement).toBe(field("buyer-name"));

      inBody("[data-testid=buyer-type-person]")!.click();
      await flushPromises();
      expect(field("buyer-nip")).toBeNull();
    });

    it("sends the data at the version shown, shows the card of the answer with the new documents and gives the focus back", async () => {
      await openCorrection();
      await type("buyer-nip", "7010001454");
      const answer = card({
        version: 4,
        related: [
          { invoiceId: "i1", kind: "invoice", correctionKind: null, number: "FV/1/12/2026", issuedAt: "2026-12-02T10:15:00+00:00", totalGross: 24600, currency: "PLN", ksefStatus: "accepted", correctedInvoiceId: null, returnSequence: null },
          { invoiceId: "i2", kind: "correction", correctionKind: "zero", number: "KOR/1/12/2026", issuedAt: "2026-12-03T10:00:00+00:00", totalGross: -24600, currency: "PLN", ksefStatus: "queued", correctedInvoiceId: "i1", returnSequence: null },
          { invoiceId: "i3", kind: "invoice", correctionKind: null, number: "FV/2/12/2026", issuedAt: "2026-12-03T10:00:00+00:00", totalGross: 24600, currency: "PLN", ksefStatus: "queued", correctedInvoiceId: null, returnSequence: null },
        ],
      });
      mocks.post.mockResolvedValue({ data: answer, response: { status: 201 } });

      await submit();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/invoices/{invoiceId}/buyer-correction", {
        params: { path: { invoiceId: "i1" } },
        body: { version: 3, type: "company", name: "Nowak Sp. z o.o.", nip: "7010001454", street: "Długa 1", postalCode: "00-950", city: "Warszawa" },
      });
      expect(inBody("[data-testid=buyer-correction-dialog]")).toBeNull();
      expect(wrapper!.findAll("[data-testid=related-document]").map((item) => item.get("a").text())).toEqual(["KOR/1/12/2026", "FV/2/12/2026"]);
      expect(successToast).toHaveBeenCalledWith("Korekta wystawiona. Nowe dokumenty są w „Dokumentach powiązanych”.");
      expect(cardReads()).toBe(1);
      expect(document.activeElement).toBe(wrapper!.get("[data-testid=correct-buyer]").element);
    });

    it("keeps „Wystaw korektę” off until the data differ from the buyer of the document", async () => {
      await openCorrection();
      const button = () => inBody("[data-testid=buyer-correction-submit]")!;

      expect(button().getAttribute("aria-disabled")).toBe("true");
      expect(button().getAttribute("aria-describedby")).toBeTruthy();
      await submit();
      expect(mocks.post).not.toHaveBeenCalled();

      await type("buyer-city", "Kraków");
      expect(button().getAttribute("aria-disabled")).toBeNull();
      await type("buyer-city", "Warszawa");
      expect(button().getAttribute("aria-disabled")).toBe("true");
    });

    it("fills the window with the current buyer, its corrections included, and keeps „Wystaw korektę” off for it", async () => {
      await openCorrection(card({ currentBuyer: { type: "company", name: "Nowak Sp. z o.o.", nip: "5260250274", street: "Krótka 2", postalCode: "00-950", city: "Warszawa", country: "PL" } }));

      expect(field("buyer-street")?.value).toBe("Krótka 2");
      expect(inBody("[data-testid=buyer-correction-submit]")!.getAttribute("aria-disabled")).toBe("true");
      await type("buyer-street", "Długa 1");
      expect(inBody("[data-testid=buyer-correction-submit]")!.getAttribute("aria-disabled")).toBeNull();
    });

    it("sends no NIP for a private person", async () => {
      await openCorrection();
      inBody("[data-testid=buyer-type-person]")!.click();
      await flushPromises();
      mocks.post.mockResolvedValue({ data: card(), response: { status: 201 } });

      await submit();

      expect(mocks.post.mock.calls[0]![1].body).toMatchObject({ type: "person", nip: null });
    });

    it("says the 422 at the fields and focuses the first wrong one", async () => {
      await openCorrection();
      await type("buyer-nip", "5260250275");
      mocks.post.mockResolvedValue({
        error: { violations: [{ propertyPath: "nip", title: "NIP ma nieprawidłową sumę kontrolną." }, { propertyPath: "postalCode", title: "Kod pocztowy ma format NN-NNN." }] },
        response: { status: 422 },
      });

      await submit();

      expect(inBody("[data-testid=buyer-nip-error]")?.textContent).toContain("NIP ma nieprawidłową sumę kontrolną.");
      expect(inBody("[data-testid=buyer-postal-code-error]")?.textContent).toContain("Kod pocztowy ma format NN-NNN.");
      expect(field("buyer-nip")?.getAttribute("aria-invalid")).toBe("true");
      expect(document.activeElement).toBe(field("buyer-nip"));
      expect(inBody("[data-testid=buyer-correction-dialog]")).not.toBeNull();
    });

    it("says that the result is not known after a 5xx in the dialog, and keeps what was typed", async () => {
      await openCorrection();
      await type("buyer-city", "Kraków");
      mocks.post.mockResolvedValue({ response: { status: 503 } });

      await submit();

      expect(inBody("[data-testid=buyer-correction-error]")?.textContent).toContain("Nie wiemy, czy korekta została wystawiona.");
      expect(document.activeElement).toBe(inBody("[data-testid=buyer-correction-error]"));
      expect(field("buyer-city")?.value).toBe("Kraków");
    });

    it("closes on a 409, says why and shows the card read again", async () => {
      await openCorrection();
      await type("buyer-city", "Kraków");
      mocks.post.mockResolvedValue({ error: { detail: "Dokument zmienił się w międzyczasie." }, response: { status: 409 } });
      serve(card({ version: 5, actions: { downloadUpo: true, retryKsef: false, resendEmail: true, correctBuyer: false } }));

      await submit();

      expect(inBody("[data-testid=buyer-correction-dialog]")).toBeNull();
      expect(errorToast).toHaveBeenCalledWith("Dokument zmienił się w międzyczasie.");
      expect(cardReads()).toBe(2);
      expect(wrapper!.find("[data-testid=correct-buyer]").exists()).toBe(false);
      expect(document.activeElement?.textContent).toBe("Pliki i akcje");
    });

    it("takes no typing and cannot be dismissed while the correction is on the way", async () => {
      await openCorrection();
      await type("buyer-city", "Kraków");
      const request = pending();
      mocks.post.mockReturnValue(request.promise);

      await submit();
      expect(field("buyer-name")?.readOnly).toBe(true);
      expect(inBody("[data-testid=buyer-correction-submit]")?.getAttribute("aria-disabled")).toBe("true");
      document.activeElement!.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
      inBody("[data-testid=buyer-correction-cancel]")!.click();
      await flushPromises();
      expect(inBody("[data-testid=buyer-correction-dialog]")).not.toBeNull();

      request.resolve({ data: card(), response: { status: 201 } });
      await flushPromises();
      expect(inBody("[data-testid=buyer-correction-dialog]")).toBeNull();
    });

  });
});

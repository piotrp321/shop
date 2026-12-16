import { flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { Select } from "@/components/ui/select";
import { useAuthStore } from "@/stores/auth";
import InvoicesView from "@/views/InvoicesView.vue";
import type { WithOptionalTotal } from "./listPage";

type InvoiceList = WithOptionalTotal<components["schemas"]["BackofficeInvoiceList"]>;
type InvoiceListItem = components["schemas"]["BackofficeInvoiceListItem"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), saveFile: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));
vi.mock("@/csv/csvExport", () => ({ saveFile: mocks.saveFile }));

function invoice(id: string, overrides: Partial<InvoiceListItem> = {}): InvoiceListItem {
  return {
    invoiceId: id,
    kind: "invoice",
    correctionKind: null,
    number: "FV/1/12/2026",
    orderId: "o1",
    orderNumber: "R-100001",
    issuedAt: "2026-12-02T10:15:00+00:00",
    totalGross: 24600,
    currency: "PLN",
    buyerName: "Nowak Sp. z o.o.",
    buyerNip: "5260250274",
    personalDataRemoved: false,
    ksefStatus: "accepted",
    ...overrides,
  };
}

function serve(pages: Record<string, InvoiceList> | InvoiceList | number, body?: unknown) {
  mocks.get.mockImplementation(async (_path: string, options?: { params?: { query?: { after?: string } } }) => {
    if (typeof pages === "number") {
      return { data: undefined, error: body, response: { status: pages } };
    }
    const byCursor: Record<string, InvoiceList> = Array.isArray((pages as InvoiceList).items) ? { "": pages as InvoiceList } : (pages as Record<string, InvoiceList>);
    return { data: byCursor[options?.params?.query?.after ?? ""], response: { status: 200 } };
  });
}

function queries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

/** The screen is as wide as the real one when `wide` (a table from 640 px), a phone otherwise (cards). */
function screen(wide: boolean) {
  vi.stubGlobal("matchMedia", (query: string) => ({
    matches: wide && query === "(min-width: 640px)",
    media: query,
    addEventListener: () => undefined,
    removeEventListener: () => undefined,
    addListener: () => undefined,
    removeListener: () => undefined,
  }));
}

async function mountView(path = "/invoices", roles: string[] = ["admin"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/customers/:customerId", name: "customer", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/invoices", name: "invoices", component: empty },
      { path: "/invoices/:invoiceId", name: "invoice", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const wrapper = mount(InvoicesView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("InvoicesView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.saveFile.mockReset();
    screen(true);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
  });

  // The selects in the order of the page: Typ, Status KSeF, Data, Sortuj, the page size.
  const select = (index: number) => wrapper!.findAllComponents(Select)[index]!;
  const kindSelect = () => select(0);
  const ksefSelect = () => select(1);
  const daySelect = () => select(2);
  const sortSelect = () => select(3);
  const head = (label: string) => wrapper!.findAll("th").find((th) => th.text() === label)!;

  it("has the H1 „Faktury” and the crumbs „Pulpit › Zamówienia › Faktury”", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Faktury");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Zamówienia.*Faktury$/);
  });

  it("shows the document with its kind, order, buyer, gross and state in KSeF, the number leading to its card", async () => {
    serve({ items: [invoice("i1", { kind: "correction", correctionKind: "return", number: "KOR/1/12/2026" })], nextCursor: null, total: { value: 1, capped: false } });
    wrapper = await mountView();

    expect(wrapper.findAll("th").map((th) => th.text())).toEqual(["Numer", "Data wystawienia", "Nabywca", "Zamówienie", "Kwota", "KSeF", "Akcje"]);
    const row = wrapper.get("[data-testid=invoice-row]");
    expect(row.get("[data-testid=invoice-number]").text()).toBe("KOR/1/12/2026");
    expect(row.get("[data-testid=invoice-number]").attributes("href")).toBe("/invoices/i1");
    expect(row.get("[data-testid=invoice-kind]").text()).toBe("Korekta – zwrot");
    expect(row.get("[data-testid=invoice-order]").attributes("href")).toBe("/orders/o1");
    expect(row.get("[data-testid=buyer-name]").text()).toBe("Nowak Sp. z o.o.");
    expect(row.get("[data-testid=buyer-nip]").text()).toBe("NIP 5260250274");
    expect(row.get("[data-testid=total-gross]").text().replace(/\s/g, " ")).toBe("246,00 zł");
    expect(row.get("[data-testid=ksef-status]").text()).toBe("Przyjęty");
    expect(wrapper.get("[data-testid=range]").text()).toContain("z 1");
  });

  it("puts the NIP of a company under the name of the buyer, and nothing under a person", async () => {
    serve({ items: [invoice("i1"), invoice("i2", { buyerName: "Anna Nowak", buyerNip: null })], nextCursor: null });
    wrapper = await mountView();

    const [company, person] = wrapper.findAll("[data-testid=invoice-row]");
    const cell = company!.get("[data-testid=buyer-name]").element.parentElement!;
    expect([...cell.children].map((child) => child.getAttribute("data-testid"))).toEqual(["buyer-name", "buyer-nip"]);
    expect(person!.find("[data-testid=buyer-nip]").exists()).toBe(false);
  });

  it("has the actions of a row: the card of the document and its PDF, read as a blob and saved under the name of the API", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();

    const view = wrapper.get("[data-testid=action-view]");
    expect(view.attributes("href")).toBe("/invoices/i1");
    expect(view.attributes("aria-label")).toBe("Zobacz: FV/1/12/2026");

    mocks.get.mockClear();
    mocks.get.mockResolvedValue({ data: new Blob(["%PDF"]), response: { status: 200 } });
    await wrapper.get("[data-testid=action-pdf]").trigger("click");
    await flushPromises();

    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/invoices/{invoiceId}/pdf", { params: { path: { invoiceId: "i1" } }, parseAs: "blob" });
    expect(mocks.saveFile).toHaveBeenCalledWith(expect.any(Blob), "FV-1-12-2026.pdf");
  });

  it("says in a live region why the PDF of a row was not given, and saves nothing", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();

    mocks.get.mockResolvedValue({ data: undefined, response: { status: 500 } });
    await wrapper.get("[data-testid=action-pdf]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=file-error]").text()).toBe("Nie udało się pobrać pliku (HTTP 500).");
    expect(wrapper.get("[data-testid=file-error]").attributes("aria-live")).toBe("polite");
    expect(mocks.saveFile).not.toHaveBeenCalled();
  });

  it("drops the refusal of a PDF with the rows it was about", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 500 } });
    await wrapper.get("[data-testid=action-pdf]").trigger("click");
    await flushPromises();
    expect(wrapper.get("[data-testid=file-error]").text()).not.toBe("");

    serve({ items: [invoice("i2")], nextCursor: null });
    await wrapper.router.push("/invoices?kind=invoice");
    await flushPromises();

    expect(wrapper.get("[data-testid=file-error]").text()).toBe("");
  });

  it("drops a customer id the API would refuse, like any other wrong value of the address", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView("/invoices?customerId=%00abc");

    expect(queries().at(-1)).toEqual({});
  });

  it("shows the marker „Faktury klienta” with the link to the card of the customer, and drops the filter with its button", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView("/invoices?customerId=customer-1");

    expect(wrapper.get("[data-testid=customer-marker]").text()).toContain("Faktury klienta");
    expect(wrapper.get("[data-testid=customer-marker-link]").attributes("href")).toBe("/customers/customer-1");

    await wrapper.get("[data-testid=customer-marker-clear]").trigger("click");
    await flushPromises();

    expect(wrapper.find("[data-testid=customer-marker]").exists()).toBe(false);
    expect(queries().at(-1)).toEqual({});
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/invoices");
  });

  it("has no marker without the customer in the address", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.find("[data-testid=customer-marker]").exists()).toBe(false);
  });

  it("shows the rows as cards on a phone, and „Dane usunięte” for a buyer whose data the retention removed", async () => {
    screen(false);
    serve({ items: [invoice("i1"), invoice("i2", { buyerName: "", buyerNip: null, personalDataRemoved: true })], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.find("table").exists()).toBe(false);
    const rows = wrapper.findAll("[data-testid=invoice-row]");
    expect(rows).toHaveLength(2);
    expect(rows[1]!.get("[data-testid=invoice-number]").attributes("href")).toBe("/invoices/i2");
    expect(rows[1]!.get("[data-testid=buyer-name]").text()).toBe("Dane usunięte");
  });

  it("searches the trimmed term on Enter and keeps it in the address", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();

    await wrapper.get("[data-testid=search]").setValue("  5260250274 ");
    await wrapper.get("[data-testid=search]").trigger("keydown.enter");
    await flushPromises();

    expect(queries().at(-1)).toEqual({ q: "5260250274" });
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/invoices?q=5260250274");
  });

  it("says the reason of a 400 the API gave for a search in no format it takes", async () => {
    serve(400, { violations: [{ propertyPath: "q", title: "Wpisz pełny numer dokumentu, numer zamówienia albo NIP." }] });
    wrapper = await mountView("/invoices?q=abc");

    expect(wrapper.get("[data-testid=invoices-error]").text()).toContain("Wpisz pełny numer dokumentu, numer zamówienia albo NIP.");
  });

  it("filters by the kind and the state in KSeF as soon as they are chosen, and „Wszystkie” drops the filter", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();

    kindSelect().vm.$emit("update:modelValue", "correction");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ kind: "correction" });

    ksefSelect().vm.$emit("update:modelValue", "rejected");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ kind: "correction", ksefStatus: "rejected" });
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/invoices?kind=correction&ksefStatus=rejected");
    expect(wrapper.get("[data-testid=ksef-filter]").text()).toBe("Status KSeF: Odrzucony");

    kindSelect().vm.$emit("update:modelValue", "all");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ ksefStatus: "rejected" });
  });

  it("applies the days of the issue, and an end before the start is not applied and says why", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();
    daySelect().vm.$emit("update:modelValue", "custom");
    await flushPromises();

    await wrapper.get("[data-testid=range-from]").setValue("2026-12-01");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ issuedFrom: "2026-12-01" });

    const calls = mocks.get.mock.calls.length;
    await wrapper.get("[data-testid=range-to]").setValue("2026-11-30");
    await flushPromises();
    expect(mocks.get.mock.calls.length).toBe(calls);
    expect(wrapper.get("[data-testid=range-error]").text()).toBe("Data „Do” nie może być wcześniejsza niż data „Od”.");
    expect(wrapper.get("[data-testid=range-to]").attributes("aria-invalid")).toBe("true");

    await wrapper.get("[data-testid=range-to]").setValue("2026-12-31");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ issuedFrom: "2026-12-01", issuedTo: "2026-12-31" });
    expect(wrapper.find("[data-testid=range-error]").exists()).toBe(false);
  });

  it("lists the documents of the customer of the address, and picks a preset of days", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView("/invoices?customerId=customer-1");
    expect(queries().at(-1)).toEqual({ customerId: "customer-1" });

    daySelect().vm.$emit("update:modelValue", "30d");
    await flushPromises();

    expect(Object.keys(queries().at(-1)!).sort()).toEqual(["customerId", "issuedFrom", "issuedTo"]);
    expect(wrapper.get("[data-testid=day-filter]").text()).toBe("Ostatnie 30 dni");
    expect(wrapper.find("[data-testid=custom-range]").exists()).toBe(false);
  });

  it("sorts by the gross and marks the column, and a filter outside a search brings the newest first back with the reason", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView();
    expect(head("Data wystawienia").attributes("aria-sort")).toBe("descending");

    sortSelect().vm.$emit("update:modelValue", "-total");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ sort: "-total" });
    expect(head("Kwota").attributes("aria-sort")).toBe("descending");

    kindSelect().vm.$emit("update:modelValue", "invoice");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ kind: "invoice" });
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/invoices?kind=invoice");
    expect(wrapper.get("[data-testid=sort-hint]").text()).toBe("Kwoty nie da się sortować przy filtrach typu, statusu KSeF, dat i klienta (chyba że przy wyszukiwaniu).");
  });

  it("sends the gross sort with a filter during a search, and ignores it with a filter from the address outside one", async () => {
    serve({ items: [invoice("i1")], nextCursor: null });
    wrapper = await mountView("/invoices?q=R-100001&kind=invoice&sort=total");
    expect(queries().at(-1)).toEqual({ q: "R-100001", kind: "invoice", sort: "total" });
    wrapper.unmount();

    mocks.get.mockClear();
    wrapper = await mountView("/invoices?kind=invoice&sort=total");
    expect(queries().at(-1)).toEqual({ kind: "invoice" });
  });

  it("says that nothing matches the filters and clears them with „Wyczyść filtry”, focusing the search field", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView("/invoices?ksefStatus=rejected");

    expect(wrapper.get("[data-testid=empty]").text()).toContain("Brak wyników dla wybranych filtrów.");
    await wrapper.get("[data-testid=empty-clear-filters]").trigger("click");
    await flushPromises();

    expect(wrapper.router.currentRoute.value.fullPath).toBe("/invoices");
    expect(document.activeElement).toBe(wrapper.get("[data-testid=search]").element);
  });

  it("says that there are no invoices yet", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=empty]").text()).toContain("Nie ma jeszcze faktur.");
  });

  it("shows the error with a retry, and the message of a 403 without one", async () => {
    serve(500);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=invoices-error]").text()).toContain("Nie udało się pobrać faktur (HTTP 500).");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(true);
    wrapper.unmount();

    serve(403);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=invoices-error]").text()).toContain("Nie masz dostępu do faktur.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
  });

  it("pages with the next page and keeps the total of the first one", async () => {
    serve({ "": { items: [invoice("i1")], nextCursor: "n1", total: { value: 2, capped: false } }, n1: { items: [invoice("i2")], nextCursor: null } });
    wrapper = await mountView();

    await wrapper.get("[data-testid=next-page]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=invoice-row] [data-testid=invoice-number]").attributes("href")).toBe("/invoices/i2");
    expect(wrapper.get("[data-testid=range]").text()).toContain("z 2");
    expect(queries().at(-1)).toEqual({ after: "n1" });
  });
});

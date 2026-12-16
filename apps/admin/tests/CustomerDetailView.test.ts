import { flushPromises, mount } from "@vue/test-utils";
import { staffCan, staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import CustomerDetailView from "@/views/CustomerDetailView.vue";

type Customer = components["schemas"]["BackofficeCustomerResponse"];
type OrderListItem = components["schemas"]["BackofficeOrderListItem"];
type InvoiceListItem = components["schemas"]["BackofficeInvoiceListItem"];
type BillingDetails = components["schemas"]["BillingDetailsResponse"];
type RequestListItem = components["schemas"]["BackofficeReturnRequestListItem"];

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

function customer(overrides: Partial<Customer> = {}): Customer {
  return {
    customerId: "c-1",
    contact: { email: "anna.nowak@example.com", fullName: "Anna Nowak", phone: "+48600100200" },
    summary: { orderCount: 3, paidCount: 2, paidGross: 24600, refundedGross: 4900, currency: "PLN", firstOrderAt: "2026-10-01T10:00:00+00:00", lastOrderAt: "2026-11-05T12:30:00+00:00" },
    savedAddresses: [
      { fullName: "Anna Nowak", phone: "+48600100200", street: "Długa 1", postalCode: "00-950", city: "Warszawa", isDefault: true },
      { fullName: "Jan Nowak", phone: "+48600100300", street: "Krótka 2", postalCode: "30-001", city: "Kraków", isDefault: false },
    ],
    ...overrides,
  };
}

function order(number: string, overrides: Partial<OrderListItem> = {}): OrderListItem {
  return { orderId: `id-${number}`, number, placedAt: "2026-11-05T12:30:00+00:00", status: "paid", email: "anna.nowak@example.com", fullName: "Anna Nowak", totalGross: 39998, currency: "PLN", itemCount: 3, refund: null, paymentState: "paid", deliveryMethodName: "Kurier standardowy", pickup: false, ...overrides };
}

function invoice(number: string, overrides: Partial<InvoiceListItem> = {}): InvoiceListItem {
  return {
    invoiceId: `inv-${number.replace("/", "")}`,
    kind: "invoice",
    correctionKind: null,
    number,
    orderId: "o1",
    orderNumber: "R-1",
    issuedAt: "2026-12-02T10:15:00+00:00",
    totalGross: 24600,
    currency: "PLN",
    buyerName: "Anna Nowak",
    buyerNip: null,
    personalDataRemoved: false,
    ksefStatus: "accepted",
    ...overrides,
  };
}

function billing(overrides: Partial<BillingDetails> = {}): BillingDetails {
  return { type: "company", name: "Firma Żółw sp. z o.o.", nip: "5260250274", street: "ul. Długa 5/3", postalCode: "00-950", city: "Warszawa", country: "PL", ...overrides };
}

function request(number: string, overrides: Partial<RequestListItem> = {}): RequestListItem {
  return {
    id: `req-${number.replace("/", "-")}`,
    number,
    orderId: "o-1",
    orderNumber: "R-100001",
    kind: "withdrawal",
    reason: null,
    pieces: 1,
    submittedAt: "2026-11-12T10:00:00+00:00",
    status: "submitted",
    decidedAt: null,
    customer: { name: "Anna Nowak", email: "anna.nowak@example.com" },
    firstLine: { variantId: "v-1", productName: "Buty szosowe", image: null },
    lines: 1,
    refundAmount: null,
    currency: "PLN",
    answerDueOn: null,
    answerOverdue: false,
    ...overrides,
  };
}

interface Served {
  customer?: Customer | number;
  invoices?: { items: InvoiceListItem[]; nextCursor: string | null } | number;
  billing?: BillingDetails | number;
  requests?: { items: RequestListItem[]; nextCursor: string | null } | number;
  orders?: { items: OrderListItem[]; nextCursor: string | null; total?: { value: number; capped: boolean } | null } | number;
}

function serve({ customer: card = customer(), billing: billingDetails = billing(), requests = { items: [], nextCursor: null }, invoices = { items: [], nextCursor: null }, orders = { items: [order("R-2"), order("R-1", { status: "new" })], nextCursor: null, total: { value: 2, capped: false } } }: Served = {}) {
  mocks.get.mockImplementation(async (path: string) => {
    const answers: Record<string, unknown> = {
      "/api/v1/admin/orders": orders,
      "/api/v1/admin/invoices": invoices,
      "/api/v1/admin/return-requests": requests,
      "/api/v1/admin/customers/{customerId}/billing-details": billingDetails,
    };
    const answer = answers[path] ?? card;
    return typeof answer === "number" ? { data: undefined, response: { status: answer } } : { data: answer, response: { status: 200 } };
  });
}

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

async function mountView(customerId = "c-1", roles: string[] | StaffMe = ["admin"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/customers", name: "customers", component: empty },
      { path: "/customers/:customerId", name: "customer", component: CustomerDetailView },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/return-requests", name: "return-requests", component: empty },
      { path: "/return-requests/:requestId", name: "return-request", component: empty },
      { path: "/invoices", name: "invoices", component: empty },
      { path: "/invoices/:invoiceId", name: "invoice", component: empty },
    ],
  });
  await router.push(`/customers/${customerId}`);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = Array.isArray(roles) ? staffWith(roles) : roles;
  const wrapper = mount(CustomerDetailView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("CustomerDetailView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  const text = (id: string) => wrapper!.get(`[data-testid=${id}]`).text().replace(/\s+/g, " ");

  beforeEach(() => {
    mocks.get.mockReset();
    screen(true);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
  });

  it("has the name as the H1 and the crumbs „Pulpit › Klienci › Anna Nowak”", async () => {
    serve();
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Anna Nowak");
    const crumbs = wrapper.get("nav[aria-label=Okruszki]");
    expect(crumbs.text()).toMatch(/^Pulpit.*Klienci.*Anna Nowak$/);
    expect(crumbs.get("a[href='/customers']").text()).toBe("Klienci");
    expect(crumbs.get("[aria-current=page]").text()).toBe("Anna Nowak");
  });

  it("asks for the customer and for its orders by the id of the address", async () => {
    serve();
    wrapper = await mountView();

    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/customers/{customerId}", { params: { path: { customerId: "c-1" } } });
    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/orders", { params: { query: { customerId: "c-1", perPage: 10 } }, signal: expect.any(AbortSignal) });
  });

  it("puts the side column before the main one in the source, so that Tab starts there", async () => {
    serve();
    wrapper = await mountView();

    const side = wrapper.get("[data-testid=customer-side]").element;
    const main = wrapper.get("[data-testid=customer-main]").element;
    expect(side.compareDocumentPosition(main) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect([...wrapper.findAll("h2")].map((heading) => heading.text())).toEqual(["Klient", "Dane do faktury", "Zapisane adresy", "Podsumowanie", "Zamówienia", "Zwroty i reklamacje", "Faktury"]);
  });

  it("shows the avatar, the name and since when the customer buys, and links the e-mail with mailto: and the phone with tel:", async () => {
    serve();
    wrapper = await mountView();

    expect(text("profile-name")).toBe("Anna Nowak");
    expect(text("profile-since")).toMatch(/^Pierwsze zamówienie .*2026/);
    expect(wrapper.get("[data-testid=customer-side] [data-testid=customer-avatar]").text()).toBe("AN");
    expect(wrapper.get("[data-testid=contact-email]").attributes("href")).toBe("mailto:anna.nowak@example.com");
    expect(wrapper.get("[data-testid=contact-phone]").attributes("href")).toBe("tel:+48600100200");
  });

  it("shows „Dane usunięte” as the H1 and the crumb and „—” without links when the retention removed the contact", async () => {
    serve({ customer: customer({ contact: { email: "", fullName: "", phone: "" } }) });
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Dane usunięte");
    expect(wrapper.get("nav[aria-label=Okruszki] [aria-current=page]").text()).toBe("Dane usunięte");
    expect(text("profile-name")).toBe("Dane usunięte");
    expect(text("contact")).toBe("E-mail:—Telefon:—");
    expect(wrapper.find("[data-testid=contact] a").exists()).toBe(false);
  });

  it("shows the summary as the API sent it, the refunds apart from the money paid", async () => {
    serve();
    wrapper = await mountView();

    expect(text("summary-orders")).toBe("3");
    expect(text("summary-paid")).toBe("2");
    expect(text("summary-value")).toBe("246,00 zł");
    expect(text("summary-refunded")).toBe("49,00 zł");
    expect(text("summary-first")).toMatch(/2026/);
    expect(text("summary-last")).toMatch(/2026/);
    expect(text("summary")).toContain("Zwrócono");
  });

  it("lists the saved addresses in the order of the API with the badge „Domyślny” on the default one, or says there are none", async () => {
    serve();
    wrapper = await mountView();
    const addresses = wrapper.findAll("[data-testid=address]");
    expect(addresses.map((address) => address.text().replace(/\s+/g, " "))).toEqual([
      "Anna Nowak Domyślny Długa 1 00-950 Warszawa +48600100200",
      "Jan NowakKrótka 2 30-001 Kraków +48600100300",
    ]);
    expect(addresses[0]!.find("[data-testid=address-default]").exists()).toBe(true);
    expect(addresses[1]!.find("[data-testid=address-default]").exists()).toBe(false);
    wrapper.unmount();

    serve({ customer: customer({ savedAddresses: [] }) });
    wrapper = await mountView();
    expect(text("no-addresses")).toBe("Brak zapisanych adresów.");
  });

  describe("the billing details", () => {
    it("asks for them by the id of the customer and shows a company with the NIP and the badge „Firma”", async () => {
      serve();
      wrapper = await mountView();

      expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/customers/{customerId}/billing-details", { params: { path: { customerId: "c-1" } } });
      expect(text("billing-name")).toBe("Firma Żółw sp. z o.o.");
      expect(text("billing-type")).toBe("Firma");
      expect(text("billing-nip")).toBe("NIP 5260250274");
      expect(text("billing")).toContain("ul. Długa 5/3 00-950 Warszawa PL");
    });

    it("shows a person without the NIP and with the badge „Osoba prywatna”", async () => {
      serve({ billing: billing({ type: "person", name: "Anna Nowak", nip: null }) });
      wrapper = await mountView();

      expect(text("billing-type")).toBe("Osoba prywatna");
      expect(wrapper.find("[data-testid=billing-nip]").exists()).toBe(false);
    });

    it("says that the account has none on a 404, which is no error", async () => {
      serve({ billing: 404 });
      wrapper = await mountView();

      expect(text("no-billing")).toBe("Brak zapamiętanych danych do faktury.");
      expect(wrapper.find("[data-testid=billing-error]").exists()).toBe(false);
    });

    it("shows the error with a retry that loads them, and keeps the rest of the card", async () => {
      serve({ billing: 500 });
      wrapper = await mountView();

      expect(wrapper.get("h1").text()).toBe("Anna Nowak");
      expect(text("billing-error")).toContain("Nie udało się pobrać danych do faktury (HTTP 500).");

      serve();
      await wrapper.get("[data-testid=billing-retry]").trigger("click");
      await flushPromises();

      expect(wrapper.find("[data-testid=billing-error]").exists()).toBe(false);
      expect(text("billing-name")).toBe("Firma Żółw sp. z o.o.");
    });

    it("are part of the card: customers.view alone shows them and asks no list of another module", async () => {
      serve();
      wrapper = await mountView("c-1", staffCan("customers.view"));

      expect(text("billing-name")).toBe("Firma Żółw sp. z o.o.");
      expect(wrapper.find("[data-testid=customer-requests]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=customer-invoices]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=customer-orders]").exists()).toBe(false);
      const asked = mocks.get.mock.calls.map(([path]) => path);
      expect(asked).not.toContain("/api/v1/admin/orders");
      expect(asked).not.toContain("/api/v1/admin/return-requests");
      expect(asked).not.toContain("/api/v1/admin/invoices");
    });
  });

  it("lists the orders of the customer with the total, each number leading to the order, and the status", async () => {
    serve();
    wrapper = await mountView();

    const rows = wrapper.findAll("[data-testid=order-row]");
    expect(rows).toHaveLength(2);
    expect(rows[0]!.get("[data-testid=number]").text()).toBe("R-2");
    expect(rows[0]!.get("[data-testid=number]").attributes("href")).toBe("/orders/id-R-2");
    expect(rows[1]!.get("[data-testid=status]").text()).toBe("Czeka na płatność");
    expect(rows[0]!.get("[data-testid=total]").text().replace(/\s/g, " ")).toBe("399,98 zł");
    expect(rows[0]!.get("[data-testid=payment]").text()).toBe("Opłacone");
    expect(rows[0]!.get("[data-testid=line-payment]").text()).toBe("Płatność: Opłacone");
    expect(rows[0]!.get("[data-testid=action-view]").attributes("aria-label")).toBe("Zobacz: R-2");
    expect(rows[0]!.get("[data-testid=action-view]").attributes("href")).toBe("/orders/id-R-2");
    expect(wrapper.findAll("th").map((th) => th.text())).toEqual(["Numer", "Data", "Kwota", "Płatność", "Status", "Akcje"]);
    expect(wrapper.find("[data-testid=per-page]").exists()).toBe(false);
    expect(wrapper.get("[data-testid=range]").text()).toContain("z 2");
  });

  it("shows the orders as cards on a phone", async () => {
    screen(false);
    serve();
    wrapper = await mountView();

    expect(wrapper.find("table").exists()).toBe(false);
    expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(2);
  });

  it("pages the orders with the cursor of the API", async () => {
    serve({ orders: { items: [order("R-2")], nextCursor: "n1", total: { value: 30, capped: false } } });
    wrapper = await mountView();

    await wrapper.get("[data-testid=next-page]").trigger("click");
    await flushPromises();

    expect(mocks.get).toHaveBeenLastCalledWith("/api/v1/admin/orders", { params: { query: { customerId: "c-1", perPage: 10, after: "n1" } }, signal: expect.any(AbortSignal) });
  });

  it("says that the customer has no orders", async () => {
    serve({ orders: { items: [], nextCursor: null, total: { value: 0, capped: false } } });
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=empty]").text()).toContain("Ten klient nie ma zamówień.");
  });

  it("keeps the card when only its orders fail, with a retry", async () => {
    serve({ orders: 500 });
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Anna Nowak");
    expect(wrapper.get("[data-testid=orders-error]").text()).toContain("Nie udało się pobrać zamówień klienta (HTTP 500).");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(true);
  });

  it("says that the customer was not found on a 404, with a link to the list", async () => {
    serve({ customer: 404, orders: { items: [], nextCursor: null } });
    wrapper = await mountView("nobody");

    expect(wrapper.get("h1").text()).toBe("Nie znaleziono klienta");
    expect(text("not-found")).toContain("Nie znaleźliśmy klienta.");
    expect(wrapper.get("[data-testid=to-list]").attributes("href")).toBe("/customers");
    expect(wrapper.find("[data-testid=customer-side]").exists()).toBe(false);
  });

  it("shows the error of the card with a retry that loads it, and the message of a 403 without one", async () => {
    serve({ customer: 500 });
    wrapper = await mountView();
    expect(text("customer-error")).toContain("Nie udało się pobrać klienta (HTTP 500).");
    expect(wrapper.get("h1").text()).toBe("Nie udało się wczytać klienta");

    serve();
    await wrapper.get("[data-testid=retry]").trigger("click");
    await flushPromises();
    expect(wrapper.get("h1").text()).toBe("Anna Nowak");
    expect(wrapper.find("[data-testid=customer-error]").exists()).toBe(false);
    wrapper.unmount();

    serve({ customer: 403 });
    wrapper = await mountView();
    expect(text("customer-error")).toContain("Nie masz dostępu do klientów.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
  });
  describe("the return requests of the customer", () => {
    it("asks for the five newest requests of the customer and links each to its card and all of them to the list of the customer", async () => {
      serve({ requests: { items: [request("ZW/2", { kind: "complaint", reason: "defective", status: "accepted" }), request("ZW/1")], nextCursor: null } });
      wrapper = await mountView();

      expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/return-requests", { params: { query: { customerId: "c-1", perPage: 5 } } });
      const links = wrapper.findAll("[data-testid=customer-request-link]");
      expect(links.map((link) => link.text())).toEqual(["ZW/2", "ZW/1"]);
      expect(links[0]!.attributes("href")).toBe("/return-requests/req-ZW-2");
      expect(wrapper.findAll("[data-testid=customer-request]")[0]!.text()).toContain("Reklamacja, Produkt wadliwy");
      expect(wrapper.findAll("[data-testid=customer-request-status]").map((status) => status.text())).toEqual(["Przyjęte", "Zgłoszone"]);
      const all = wrapper.get("[data-testid=customer-requests-all]");
      expect(all.text()).toBe("Wszystkie zgłoszenia klienta");
      expect(all.attributes("href")).toBe("/return-requests?customerId=c-1&status=all");
    });

    it("says that the customer has no requests, without the link to the list", async () => {
      serve();
      wrapper = await mountView();

      expect(text("customer-requests-empty")).toBe("Klient nie ma zgłoszeń zwrotów ani reklamacji.");
      expect(wrapper.find("[data-testid=customer-requests-all]").exists()).toBe(false);
    });

    it("shows the error with a retry that loads them, keeping the rest of the card", async () => {
      serve({ requests: 500 });
      wrapper = await mountView();

      expect(wrapper.get("h1").text()).toBe("Anna Nowak");
      expect(text("customer-requests-error")).toContain("Nie udało się pobrać zgłoszeń (HTTP 500).");

      serve({ requests: { items: [request("ZW/1")], nextCursor: null } });
      await wrapper.get("[data-testid=customer-requests-retry]").trigger("click");
      await flushPromises();

      expect(wrapper.find("[data-testid=customer-requests-error]").exists()).toBe(false);
      expect(wrapper.findAll("[data-testid=customer-request]")).toHaveLength(1);
    });

    it("tells a role without access that it has none, without a retry", async () => {
      serve({ requests: 403 });
      wrapper = await mountView();

      expect(text("customer-requests-error")).toContain("Nie masz dostępu do zgłoszeń.");
      expect(wrapper.find("[data-testid=customer-requests-retry]").exists()).toBe(false);
    });
  });

  describe("the invoices of the customer", () => {
    const five = ["FV/5", "FV/4", "FV/3", "FV/2", "FV/1"].map((number) => invoice(number));

    it("asks for the five newest documents of the customer and links each to its card and all of them to the list with the customer filter", async () => {
      serve({ invoices: { items: five, nextCursor: "next" } });
      wrapper = await mountView();

      expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/invoices", { params: { query: { customerId: "c-1", perPage: 5 } } });
      const links = wrapper.findAll("[data-testid=customer-invoice-link]");
      expect(links.map((link) => link.text())).toEqual(["FV/5", "FV/4", "FV/3", "FV/2", "FV/1"]);
      expect(links[0]!.attributes("href")).toBe("/invoices/inv-FV5");
      expect(wrapper.get("[data-testid=customer-invoices-all]").text()).toBe("Wszystkie faktury klienta");
      expect(wrapper.get("[data-testid=customer-invoices-all]").attributes("href")).toBe("/invoices?customerId=c-1");
    });

    it("says that the customer has no invoices, without the link to the list", async () => {
      serve();
      wrapper = await mountView();

      expect(text("customer-invoices-empty")).toBe("Klient nie ma jeszcze faktur.");
      expect(wrapper.find("[data-testid=customer-invoices-all]").exists()).toBe(false);
    });

    it("has no section and asks for no documents for a role without access to the invoices", async () => {
      serve({ invoices: { items: five, nextCursor: null } });
      wrapper = await mountView("c-1", ["warehouse"]);

      expect(wrapper.find("[data-testid=customer-invoices]").exists()).toBe(false);
      expect(mocks.get).not.toHaveBeenCalledWith("/api/v1/admin/invoices", expect.anything());
    });
  });
});

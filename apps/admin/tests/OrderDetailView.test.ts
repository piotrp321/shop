import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { staffCan, staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import OrderDetailView from "@/views/OrderDetailView.vue";

type BackofficeOrder = components["schemas"]["BackofficeOrder"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, PUT: mocks.put }) }));

const STATUS_CHANGES = "/api/v1/admin/orders/{orderId}/status-changes";
const REFUND_COMPLETION = "/api/v1/admin/orders/{orderId}/refund-completion";
const TRACKING_NUMBER = "/api/v1/admin/orders/{orderId}/tracking-number";
const PAYMENT_ID = "0192f0c4-aaaa-7000-8000-000000000001";

function order(overrides: Partial<BackofficeOrder> = {}): BackofficeOrder {
  const built: BackofficeOrder = {
    orderId: "o-1",
    customerId: null,
    number: "R-100001",
    status: "paid",
    version: 2,
    email: "anna.nowak@example.com",
    fullName: "Anna Nowak",
    phone: "+48600100200",
    shippingAddress: { street: "ul. Długa 5/3", postalCode: "00-950", city: "Warszawa", country: "PL" },
    pickupPoint: null,
    billingDetails: null,
    lines: [
      { productId: "p-v-1", sku: null, image: null, variantId: "v-1", productName: "Buty szosowe Tarvik Asfalt 200", variantLabel: "czarne, 42", quantity: 2, unitGross: 19999, grossBeforeDiscount: 39998, discountGross: 0, lineGross: 39998, promotion: null, restockedQuantity: null, returnedQuantity: null, returnableQuantity: 2 },
      { productId: "p-v-2", sku: null, image: null, variantId: "v-2", productName: "Bidon", variantLabel: "", quantity: 1, unitGross: 2500, grossBeforeDiscount: 2500, discountGross: 0, lineGross: 2500, promotion: null, restockedQuantity: null, returnedQuantity: null, returnableQuantity: 1 },
    ],
    discount: null,
    cartPromotion: null,
    freeDelivery: null,
    // An order placed before the delivery; the totals are those of its lines.
    delivery: null,
    totals: { net: 32519, vat: 7479, gross: 39998, currency: "PLN" },
    placedAt: "2026-11-05T12:30:00+00:00",
    paymentDeadline: "2026-11-05T13:00:00+00:00",
    paidAt: "2026-11-05T12:40:00+00:00",
    paymentId: PAYMENT_ID,
    shippedAt: null,
    deliveredAt: null,
    cancelledAt: null,
    cancellationReason: null,
    returnedAt: null,
    history: [
      { from: null, to: "new", occurredAt: "2026-11-05T12:30:00+00:00", actorType: "customer", staffId: null, staffUsername: null, note: null },
      { from: "new", to: "paid", occurredAt: "2026-11-05T12:40:00+00:00", actorType: "system", staffId: null, staffUsername: null, note: null },
    ],
    refund: null,
    shipment: null,
    allowedTransitions: ["ship", "cancel"],
    paymentState: "paid",
    transitionEffects: [
      { transition: "ship", refund: null, customerNotified: true, stockReleased: false, invoiceIssued: false, invoiceCorrected: false },
      { transition: "cancel", refund: { amount: 39998, currency: "PLN", dueAt: "2026-11-12T12:40:00+00:00" }, customerNotified: true, stockReleased: true, invoiceIssued: false, invoiceCorrected: false },
    ],
    canCompleteRefund: false,
    canChangeTrackingNumber: false,
    returns: [],
    returnRequests: [],
    canRestockReturn: false,
    canEditDetails: false,
    emailChangeable: true,
    timeline: [],
    ...overrides,
  };
  // The timeline of the API is the history of the statuses, the returns with their restocks and the notes; a test that
  // gives no timeline gets the history and the returns (a return, then its restock when it has one).
  const history = built.history.map((change) => ({ type: "status" as const, ...change }));
  const returned = built.returns.flatMap((item) => [
    { type: "return" as const, returnId: item.returnId, sequence: item.sequence, occurredAt: item.registeredAt, staffId: item.staffId, staffUsername: item.staffUsername, note: item.note },
    ...(item.restock === null ? [] : [{ type: "restock" as const, returnId: item.returnId, sequence: item.sequence, ...item.restock }]),
  ]);
  return { ...built, timeline: overrides.timeline ?? [...history, ...returned] };
}

/** The windows are teleported to <body>, so a query through the whole document finds them. */
const page = () => new DOMWrapper(document.body);

async function mountView(orderId = "o-1", roles: string[] | StaffMe | null = ["admin"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: OrderDetailView },
      { path: "/orders/:orderId/edit", name: "order-details-edit", component: empty },
      { path: "/customers/:customerId", name: "customer", component: empty },
      { path: "/products/:id", name: "product", component: empty },
      { path: "/payment-refunds", name: "payment-refunds", component: empty },
      { path: "/invoices/:invoiceId", name: "invoice", component: empty },
      { path: "/return-requests/:requestId", name: "return-request", component: empty },
    ],
  });
  await router.push(`/orders/${orderId}`);
  const pinia = createPinia();
  setActivePinia(pinia);
  if (roles !== null) {
    useAuthStore().staff = Array.isArray(roles) ? staffWith(roles) : roles;
  }
  const wrapper = mount(OrderDetailView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

type OrderPayment = components["schemas"]["OrderPayment"];

const DETAIL = "/api/v1/admin/orders/{orderId}";
const PAYMENTS = "/api/v1/admin/orders/{orderId}/payments";
const RETURN_RESTOCK = "/api/v1/admin/orders/{orderId}/return-restock";

// What the payments of the order answer; each test starts with none and may change it before the order loads.
const INVOICES = "/api/v1/admin/orders/{orderId}/invoices";

let paymentsAnswer: () => Promise<unknown> = async () => ({ data: { items: [] }, response: { status: 200 } });
let invoicesAnswer: () => Promise<unknown> = async () => ({ data: { items: [] }, response: { status: 200 } });

const PICKING_PLAN = "/api/v1/admin/reservations/{reservationKey}/picking-plan";
const WAREHOUSES = "/api/v1/admin/warehouses";
const MAIN = { warehouseId: "w-main", code: "GLOWNY", name: "Magazyn główny", priority: 1, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version: 1 };
const POZNAN = { warehouseId: "w-poz", code: "POZNAN", name: "Poznań", priority: 2, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version: 1 };
// The picking plan of a paid order: one line from two warehouses (docs/features/warehouses/spec.md, R5).
const PLAN_LINES = [
  {
    variantId: "v-1",
    quantity: 2,
    warehouses: [
      { warehouseId: "w-main", code: "GLOWNY", name: "Magazyn główny", quantity: 1 },
      { warehouseId: "w-poz", code: "POZNAN", name: "Poznań", quantity: 1 },
    ],
  },
];
const PICKING = [
  { variantId: "v-1", warehouseId: "w-main", quantity: 1 },
  { variantId: "v-1", warehouseId: "w-poz", quantity: 1 },
];
let planAnswer: () => Promise<unknown> = async () => ({ data: { lines: PLAN_LINES }, response: { status: 200 } });
const warehousesAnswer = async () => ({ data: { items: [MAIN, POZNAN] }, response: { status: 200 } });

/** The answer of the order; the payments, the picking plan and the warehouses answer their own functions. */
function serve(data: BackofficeOrder | number) {
  const answer = typeof data === "number" ? { data: undefined, response: { status: data } } : { data, response: { status: 200 } };
  mocks.get.mockImplementation(async (path: string) => {
    switch (path) {
      case PAYMENTS:
        return paymentsAnswer();
      case INVOICES:
        return invoicesAnswer();
      case PICKING_PLAN:
        return planAnswer();
      case WAREHOUSES:
        return warehousesAnswer();
      default:
        return answer;
    }
  });
}

function servePlan(answer: number | "pending" | typeof PLAN_LINES) {
  planAnswer = async () => {
    if (answer === "pending") {
      return new Promise(() => {});
    }
    return typeof answer === "number" ? { data: undefined, response: { status: answer } } : { data: { lines: answer }, response: { status: 200 } };
  };
}

function servePayments(answer: OrderPayment[] | number | "pending") {
  paymentsAnswer = async () => {
    if (answer === "pending") {
      return new Promise(() => {});
    }
    return typeof answer === "number" ? { data: undefined, response: { status: answer } } : { data: { items: answer }, response: { status: 200 } };
  };
}

function payment(overrides: Partial<OrderPayment> = {}): OrderPayment {
  return {
    paymentId: "0192f0c4-bbbb-7000-8000-000000000002",
    provider: "demo-transfer",
    status: "succeeded",
    amount: 39998,
    currency: "PLN",
    createdAt: "2026-11-05T12:35:00+00:00",
    executedAt: "2026-11-05T12:40:00+00:00",
    refund: null,
    ...overrides,
  };
}

const detailReads = () => mocks.get.mock.calls.filter(([path]) => path === DETAIL).length;
const paymentReads = () => mocks.get.mock.calls.filter(([path]) => path === PAYMENTS).length;

function refundOf(overrides: Partial<NonNullable<BackofficeOrder["refund"]>> = {}): NonNullable<BackofficeOrder["refund"]> {
  return { amount: 39998, currency: "PLN", dueAt: "2026-11-19T12:30:00+00:00", overdue: false, completedAt: null, completedByStaffId: null, completedByUsername: null, note: null, ...overrides };
}

type OrderReturn = BackofficeOrder["returns"][number];

/** A return of 2 pairs and a bottle, as the API gives it: its own refund to do and its goods not restocked yet. */
function returnOf(overrides: Partial<OrderReturn> = {}): OrderReturn {
  return {
    returnId: "r-1",
    sequence: 1,
    registeredAt: "2026-11-10T09:00:00+00:00",
    staffId: "s1",
    staffUsername: "anna",
    note: "Telefon wrócił kurierem",
    lines: [
      { variantId: "v-1", quantity: 2, restockedQuantity: null },
      { variantId: "v-2", quantity: 1, restockedQuantity: null },
    ],
    refund: refundOf({ amount: 44497 }),
    restock: null,
    requestId: null,
    ...overrides,
  };
}

describe("OrderDetailView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  const text = (id: string) => wrapper!.get(`[data-testid=${id}]`).text().replace(/\s+/g, " ");
  const label = (id: string) => wrapper!.get(`[data-testid=${id}]`).attributes("aria-label");
  const dialog = (id: string) => page().get(`[data-testid=change-dialog] [data-testid=${id}]`);
  const heading = (name: string) => [...document.querySelectorAll("h2")].find((element) => element.textContent?.trim() === name);

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.put.mockReset();
    servePayments([]);
    servePlan(PLAN_LINES);
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  it("has the H1 „Zamówienie R-100001” with the status beside it, and the crumbs „Pulpit › Zamówienia › R-100001” instead of a back link", async () => {
    serve(order());
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Zamówienie R-100001");
    expect(text("status")).toBe("Do wysłania");
    expect(wrapper.get("[data-testid=status]").classes().join(" ")).toContain("text-status-info");
    const crumbs = wrapper.get("nav[aria-label=Okruszki]");
    expect(crumbs.text()).toMatch(/^Pulpit.*Zamówienia.*R-100001$/);
    expect(crumbs.get("a[href='/orders']").text()).toBe("Zamówienia");
    expect(crumbs.get("[aria-current=page]").text()).toBe("R-100001");
    expect(wrapper.find("[data-testid=back]").exists()).toBe(false);
  });

  describe("the link „Karta klienta”", () => {
    it.each(["admin", "support"] as const)("leads to the card of the customer of the order for %s", async (role) => {
      serve(order({ customerId: "c-1" }));
      wrapper = await mountView("o-1", [role]);

      const link = wrapper.get("[data-testid=customer-card]");
      expect(link.text()).toBe("Karta klienta");
      expect(link.attributes("href")).toBe("/customers/c-1");
      expect(wrapper.find("[data-testid=other-orders]").exists()).toBe(true);
    });

    it("is not there for the order of a guest, who has no customer card", async () => {
      serve(order({ customerId: null }));
      wrapper = await mountView("o-1", ["admin"]);

      expect(wrapper.find("[data-testid=customer-card]").exists()).toBe(false);
    });

    it.each([["warehouse"], ["marketing"]] as [string][])("is not there for %s, who may not see customers", async (role) => {
      serve(order({ customerId: "c-1" }));
      wrapper = await mountView("o-1", [role]);

      expect(wrapper.find("[data-testid=customer-card]").exists()).toBe(false);
    });

    it("is not there while the staff member is unknown", async () => {
      serve(order({ customerId: "c-1" }));
      wrapper = await mountView("o-1", null);

      expect(wrapper.find("[data-testid=customer-card]").exists()).toBe(false);
    });
  });

  it("puts the main column of three quarters before the side one, as Paces does, so that Tab starts there", async () => {
    serve(order());
    wrapper = await mountView();

    const side = wrapper.get("[data-testid=order-side]").element;
    const main = wrapper.get("[data-testid=order-main]").element;
    expect(main.compareDocumentPosition(side) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(main.parentElement!.className).toContain("lg:grid-cols-4");
    expect(main.className).toContain("lg:col-span-3");
    expect(main.querySelector("h2")?.textContent?.trim()).toBe("Pozycje");
  });

  it("has the header of the order: the moment of placement, the badges of the payment and the status, and the operations", async () => {
    serve(order());
    wrapper = await mountView();

    const summary = wrapper.get("[data-testid=order-summary]");
    expect(summary.get("[data-testid=placed-at]").text()).toMatch(/^05\.11\.2026\s*13:30$/);
    expect(summary.get("[data-testid=payment-state]").text()).toBe("Opłacone");
    expect(summary.get("[data-testid=status]").text()).toBe("Do wysłania");
    const actions = summary.get("[data-testid=actions]");
    expect(actions.attributes("role")).toBe("group");
    expect(actions.attributes("aria-label")).toBe("Akcje");
  });

  it("has the cards Klient, Adres dostawy, Dane do faktury, Płatność and Faktury in the side column and Pozycje, Kompletacja, Historia and Płatności in the main one", async () => {
    serve(order());
    wrapper = await mountView();

    const names = (id: string) => wrapper!.get(`[data-testid=${id}]`).findAll("h2").map((element) => element.text());
    expect(names("order-side")).toEqual(["Klient", "Adres dostawy", "Dane do faktury", "Płatność", "Faktury"]);
    expect(names("order-main")).toEqual(["Pozycje", "Kompletacja", "Historia", "Płatności"]);
  });

  it("shows the contact with a mailto link and a link to the other orders of the customer", async () => {
    serve(order());
    wrapper = await mountView();

    expect(text("contact")).toContain("Anna Nowak");
    expect(text("contact")).toContain("+48600100200");
    const mail = wrapper.get("[data-testid=contact] a[href^='mailto:']");
    expect(mail.attributes("href")).toBe("mailto:anna.nowak@example.com");
    // A long address wraps only where it does not fit (`break-words`), not at any letter (`break-all`).
    expect(mail.classes()).toContain("break-words");
    const others = wrapper.get("[data-testid=other-orders]");
    expect(others.text()).toBe("Inne zamówienia klienta");
    expect(decodeURIComponent(others.attributes("href")!)).toBe("/orders?q=anna.nowak@example.com");
  });

  it("shows „Dane usunięte” and „—” without links when the retention removed the contact and the address", async () => {
    serve(order({ email: "", fullName: "", phone: "", shippingAddress: { street: "", postalCode: "", city: "", country: "PL" } }));
    wrapper = await mountView();

    expect(text("contact")).toBe("Imię i nazwisko Dane usunięte E-mail — Telefon —");
    expect(wrapper.find("[data-testid=contact] a").exists()).toBe(false);
    expect(wrapper.find("[data-testid=other-orders]").exists()).toBe(false);
    expect(text("address")).toBe("Dane usunięte PL");
  });

  it("shows the details for the invoice of a company, of a person, and the buyer's when the order has none", async () => {
    serve(order({ billingDetails: { type: "company", name: "Firma Żółw sp. z o.o.", nip: "5260250274", street: "ul. Polna 2", postalCode: "31-000", city: "Kraków", country: "PL" } }));
    wrapper = await mountView();
    const terms = () => wrapper!.get("[data-testid=billing]").findAll("dt").map((term) => term.text());
    const values = () => wrapper!.get("[data-testid=billing]").findAll("dd").map((value) => value.text().replace(/\s+/g, " "));
    expect(terms()).toEqual(["Firma", "NIP", "Adres"]);
    expect(values()).toEqual(["Firma Żółw sp. z o.o.", "5260250274", "ul. Polna 2 31-000 Kraków PL"]);
    wrapper.unmount();

    serve(order({ billingDetails: { type: "person", name: "Ewa Wiśniewska", nip: null, street: "Polna 2", postalCode: "31-000", city: "Kraków", country: "PL" } }));
    wrapper = await mountView();
    expect(terms()).toEqual(["Osoba prywatna", "Adres"]);
    expect(values()).toEqual(["Ewa Wiśniewska", "Polna 2 31-000 Kraków PL"]);
    wrapper.unmount();

    serve(order());
    wrapper = await mountView();
    expect(text("billing")).toBe("Dane kupującego z kontaktu i adresu dostawy.");
  });

  it("shows the address, the dates of the payment and the payment id in a monospace font", async () => {
    serve(order({ status: "cancelled", cancelledAt: "2026-11-06T10:00:00+00:00", cancellationReason: "staff", allowedTransitions: [] }));
    wrapper = await mountView();

    expect(text("address")).toContain("ul. Długa 5/3");
    expect(text("address")).toContain("00-950 Warszawa");
    expect(text("dates")).toContain("Opłacone");
    expect(text("dates")).toContain("05.11.2026, 13:40:00");
    expect(text("cancelled-at")).toBe("06.11.2026, 11:00:00 (Anulowane przez pracownika)");
    expect(text("payment-id")).toBe(PAYMENT_ID);
    expect(wrapper.get("[data-testid=payment-id]").classes()).toContain("font-mono");
  });

  it("shows the payment deadline only for an order that waits for the payment", async () => {
    serve(order({ status: "new", paidAt: null, paymentId: null, allowedTransitions: [] }));
    wrapper = await mountView();
    expect(text("payment-deadline")).toBe("05.11.2026, 14:00:00");
    expect(wrapper.find("[data-testid=copy-payment-id]").exists()).toBe(false);
    wrapper.unmount();

    serve(order());
    wrapper = await mountView();
    expect(wrapper.find("[data-testid=payment-deadline]").exists()).toBe(false);
  });

  describe("the lines", () => {
    it("has the columns Produkt, Ilość, Cena brutto and Wartość brutto, and below 640 px the price is a line of the product cell", async () => {
      serve(order());
      wrapper = await mountView();

      const table = wrapper.get("[data-testid=lines]");
      expect(table.findAll("th").map((header) => header.text())).toEqual(["Produkt", "Ilość", "Cena brutto", "Wartość brutto"]);
      expect(wrapper.findAll("[data-testid=line-row]")).toHaveLength(2);
      const first = wrapper.get("[data-testid=line-row]");
      expect(first.get("[data-testid=line-name]").text()).toBe("Buty szosowe Tarvik Asfalt 200");
      expect(first.text()).toContain("czarne, 42");
      expect(first.get("[data-testid=line-quantity]").text()).toBe("2");
      expect(first.get("[data-testid=line-meta-unit]").text().replace(/\s/g, " ")).toBe("Cena brutto: 199,99 zł");
      expect(first.get("[data-testid=line-meta-unit]").element.parentElement!.classList.contains("sm:hidden")).toBe(true);
      expect(table.findAll("th")[2]!.classes()).toContain("hidden");
    });

    it("keeps the product, the quantity and the value visible below 640 px, and hides the other columns", async () => {
      serve(order());
      wrapper = await mountView();

      const headers = wrapper.get("[data-testid=lines]").findAll("th");
      expect(headers.map((header) => header.classes().includes("hidden"))).toEqual([false, false, true, false]);
    });

    it("has the columns for the discount of a code, and the lines of their values below 640 px", async () => {
      serve(order({ discount: { code: "MINUS50", kind: "amount", value: 5000, amountGross: 5000 } }));
      wrapper = await mountView();

      const headers = wrapper.get("[data-testid=lines]").findAll("th");
      expect(headers.map((header) => header.text())).toEqual(["Produkt", "Ilość", "Cena brutto", "Wartość przed rabatem", "Rabat", "Wartość po rabacie"]);
      expect(headers.map((header) => header.classes().includes("hidden"))).toEqual([false, false, true, true, true, false]);
      const first = wrapper.get("[data-testid=line-row]");
      expect(first.get("[data-testid=line-meta-before-discount]").text().replace(/\s/g, " ")).toBe("Wartość przed rabatem: 399,98 zł");
      expect(first.get("[data-testid=line-meta-discount]").text()).toContain("Rabat:");
    });
  });

  describe("the discount code and the promotion of the lines", () => {
    // 2 × 199,99 and 25,00 with a code of 50,00 zł: the lines carry their share, the totals are after the discount.
    function discounted(): BackofficeOrder {
      return order({
        lines: [
          { productId: "p-v-1", sku: null, image: null, variantId: "v-1", productName: "Buty szosowe Tarvik Asfalt 200", variantLabel: "czarne, 42", quantity: 2, unitGross: 19999, grossBeforeDiscount: 39998, discountGross: 4706, lineGross: 35292, promotion: { name: "Jesienna wyprzedaż", percentOff: 20, amountOff: null, regularUnitGross: 24999 }, restockedQuantity: null, returnedQuantity: null, returnableQuantity: 2 },
          { productId: "p-v-2", sku: null, image: null, variantId: "v-2", productName: "Bidon", variantLabel: "", quantity: 1, unitGross: 2500, grossBeforeDiscount: 2500, discountGross: 294, lineGross: 2206, promotion: null, restockedQuantity: null, returnedQuantity: null, returnableQuantity: 1 },
        ],
        discount: { code: "MINUS50", kind: "amount", value: 5000, amountGross: 5000 },
        totals: { net: 30486, vat: 7012, gross: 37498, currency: "PLN" },
      });
    }

    const rows = () => wrapper!.findAll("[data-testid=line-row]");
    const cell = (index: number, id: string) => rows()[index]!.get(`[data-testid=${id}]`).text().replace(/\s+/g, " ");

    it("shows the value of each line before the discount, its share of the discount and the value after it", async () => {
      serve(discounted());
      wrapper = await mountView();

      expect(cell(0, "line-gross-before-discount")).toBe("399,98 zł");
      expect(cell(0, "line-discount")).toBe("−47,06 zł");
      expect(cell(0, "line-gross")).toBe("352,92 zł");
      expect(cell(1, "line-gross-before-discount")).toBe("25,00 zł");
      expect(cell(1, "line-discount")).toBe("−2,94 zł");
      expect(cell(1, "line-gross")).toBe("22,06 zł");
      expect(wrapper.text()).toContain("Wartość przed rabatem");
      expect(wrapper.text()).toContain("Wartość po rabacie");
    });

    it("shows the copy of the promotion at the line that has one, and nothing at the others", async () => {
      serve(discounted());
      wrapper = await mountView();

      expect(cell(0, "line-promotion")).toBe("Promocja „Jesienna wyprzedaż”: −20% od ceny katalogowej 249,99 zł");
      expect(rows()[1]!.find("[data-testid=line-promotion]").exists()).toBe(false);
    });

    it("shows the line of the code and the totals after the discount", async () => {
      serve(discounted());
      wrapper = await mountView();

      expect(text("discount-line")).toBe("Kod MINUS50 −50,00 zł");
      expect(text("totals")).toContain("304,86 zł");
      expect(text("totals")).toContain("70,12 zł");
      expect(text("total-gross")).toBe("374,98 zł");
      expect(wrapper.get("[data-testid=totals]").text()).toContain("Razem brutto po rabacie");
    });

    it("shows the code of a percent code the same way", async () => {
      serve(order({ discount: { code: "WITAJ10", kind: "percent", value: 10, amountGross: 4250 } }));
      wrapper = await mountView();

      expect(text("discount-line")).toBe("Kod WITAJ10 −42,50 zł");
    });

    it("shows a line without a discount share as a dash", async () => {
      const data = discounted();
      data.lines[1] = { ...data.lines[1]!, discountGross: 0, lineGross: 2500 };
      serve(data);
      wrapper = await mountView();

      expect(cell(1, "line-discount")).toBe("—");
    });

    it("looks as before for an order without a code: one value per line, no discount line", async () => {
      serve(order());
      wrapper = await mountView();

      expect(cell(0, "line-gross")).toBe("399,98 zł");
      expect(rows()[0]!.find("[data-testid=line-gross-before-discount]").exists()).toBe(false);
      expect(rows()[0]!.find("[data-testid=line-discount]").exists()).toBe(false);
      expect(rows()[0]!.find("[data-testid=line-promotion]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=discount-line]").exists()).toBe(false);
      expect(wrapper.text()).toContain("Wartość brutto");
      expect(wrapper.text()).not.toContain("Wartość przed rabatem");
      expect(text("totals")).toContain("Razem brutto");
      expect(text("totals")).not.toContain("po rabacie");
    });

    it("shows the amount off of a line promotion when it has no percent", async () => {
      const data = order();
      data.lines[0] = { ...data.lines[0]!, promotion: { name: "Kwotowa", percentOff: null, amountOff: 1500, regularUnitGross: 21000 } };
      serve(data);
      wrapper = await mountView();

      expect(cell(0, "line-promotion")).toBe("Promocja „Kwotowa”: −15,00 zł od ceny katalogowej 210,00 zł");
    });

    it("shows the cart promotion and the free delivery apart from the code, and the discount columns without a code", async () => {
      serve(order({
        lines: [{ ...order().lines[0]!, grossBeforeDiscount: 39998, discountGross: 4000, lineGross: 35998 }],
        cartPromotion: { name: "Rabat od 300 zł", kind: "amount", value: 4000, amountGross: 4000 },
        freeDelivery: { name: "Darmowa dostawa od 200 zł", kind: "free_delivery", value: null, amountGross: null },
        delivery: { methodName: "Kurier standardowy", gross: 0 },
      }));
      wrapper = await mountView();

      expect(text("cart-promotion-line")).toBe("Promocja koszykowa „Rabat od 300 zł” (40,00 zł) −40,00 zł");
      expect(text("free-delivery-line")).toBe("Darmowa dostawa: promocja „Darmowa dostawa od 200 zł”");
      expect(wrapper.find("[data-testid=discount-line]").exists()).toBe(false);
      expect(wrapper.text()).toContain("Wartość po rabacie");
      expect(cell(0, "line-discount")).toBe("−40,00 zł");
    });

    it("shows a percent cart promotion with its percent", async () => {
      serve(order({ cartPromotion: { name: "Rabat 10%", kind: "percent", value: 10, amountGross: 4000 } }));
      wrapper = await mountView();

      expect(text("cart-promotion-line")).toBe("Promocja koszykowa „Rabat 10%” (10%) −40,00 zł");
    });

    it("shows the promotion copy of a line also when there is no code", async () => {
      const data = order();
      data.lines[0] = { ...data.lines[0]!, promotion: { name: "Wiosna", percentOff: 5, amountOff: null, regularUnitGross: 21000 } };
      serve(data);
      wrapper = await mountView();

      expect(cell(0, "line-promotion")).toBe("Promocja „Wiosna”: −5% od ceny katalogowej 210,00 zł");
    });
  });


  it("lists the history as a timeline of the entries of the API, in a card „Historia”", async () => {
    serve(order({ history: [...order().history, { from: "paid", to: "shipped", occurredAt: "2026-11-06T09:00:00+00:00", actorType: "staff", staffId: "s1", staffUsername: "bartek", note: "Kurier DPD" }] }));
    wrapper = await mountView();

    const history = wrapper.findAll("[data-testid=history-row]").map((row) => ["history-change", "history-actor"].map((id) => row.get(`[data-testid=${id}]`).text()));
    expect(history).toEqual([
      ["Czeka na płatność", "Klient"],
      ["Czeka na płatność → Do wysłania", "System"],
      ["Do wysłania → Wysłane", "bartek"],
    ]);
    expect(wrapper.get("[data-testid=order-main]").findAll("li[data-testid=history-row]")).toHaveLength(3);
    expect(wrapper.findAll("[data-testid=history-note]").map((note) => note.text())).toEqual(["Kurier DPD"]);
  });

  describe("copying the payment id", () => {
    const copy = async () => {
      await wrapper!.get("[data-testid=copy-payment-id]").trigger("click");
      await flushPromises();
    };

    it("has a button with a name, copies the id and announces „Skopiowano” in a status region", async () => {
      const writeText = vi.fn().mockResolvedValue(undefined);
      vi.stubGlobal("navigator", { ...navigator, clipboard: { writeText } });
      serve(order());
      wrapper = await mountView();
      const status = wrapper.get("[data-testid=copy-status]");
      expect(status.attributes("role")).toBe("status");
      expect(status.text()).toBe("");
      expect(wrapper.get("[data-testid=copy-payment-id]").attributes("aria-label")).toBe("Kopiuj identyfikator płatności");

      await copy();

      expect(writeText).toHaveBeenCalledWith(PAYMENT_ID);
      expect(wrapper.get("[data-testid=copy-status]").text()).toBe("Skopiowano");
    });

    it("says it could not copy and selects the id when the clipboard refuses", async () => {
      vi.stubGlobal("navigator", { ...navigator, clipboard: { writeText: vi.fn().mockRejectedValue(new DOMException("denied", "NotAllowedError")) } });
      serve(order());
      wrapper = await mountView();

      await copy();

      expect(wrapper.get("[data-testid=copy-status]").text()).toBe("Nie udało się skopiować – zaznacz identyfikator ręcznie");
      expect(window.getSelection()?.toString()).toBe(PAYMENT_ID);
    });

    it("does the same when there is no clipboard at all", async () => {
      vi.stubGlobal("navigator", { ...navigator, clipboard: undefined });
      serve(order());
      wrapper = await mountView();

      await copy();

      expect(wrapper.get("[data-testid=copy-status]").text()).toBe("Nie udało się skopiować – zaznacz identyfikator ręcznie");
      expect(window.getSelection()?.toString()).toBe(PAYMENT_ID);
    });
  });

  describe("the card Akcje", () => {
    it("shows only the buttons the API allows, the next step as the main one and the cancellation as a red outline", async () => {
      serve(order({ allowedTransitions: ["ship", "cancel"] }));
      wrapper = await mountView();

      expect(wrapper.findAll("[data-testid=actions] button").map((button) => button.text())).toEqual(["Oznacz jako wysłane", "Anuluj zamówienie"]);
      expect(wrapper.get("[data-testid=action-ship]").classes()).toContain("bg-interface");
      expect(wrapper.get("[data-testid=action-cancel]").classes()).toEqual(expect.arrayContaining(["border-destructive", "text-destructive"]));
      expect(wrapper.get("[data-testid=action-cancel]").classes()).not.toContain("bg-destructive");
      expect(wrapper.find("[data-testid=complete-refund]").exists()).toBe(false);
    });

    it("is not there when the API allows nothing", async () => {
      serve(order({ allowedTransitions: [], canCompleteRefund: false }));
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=actions]").exists()).toBe(false);
      expect(heading("Akcje")).toBeUndefined();
    });

    it("has „Oznacz zwrot jako wykonany” when the API allows completing the refund", async () => {
      serve(order({ status: "cancelled", allowedTransitions: [], canCompleteRefund: true, refund: refundOf() }));
      wrapper = await mountView();

      expect(text("complete-refund")).toBe("Oznacz zwrot jako wykonany");
    });

    it("links „Edytuj dane” to the form of the details only when the API says the staff member may correct them", async () => {
      serve(order({ allowedTransitions: [], canEditDetails: true }));
      wrapper = await mountView();

      const link = wrapper.get("[data-testid=edit-details]");
      expect(link.text()).toBe("Edytuj dane");
      expect(link.attributes("href")).toBe("/orders/o-1/edit");
      wrapper.unmount();

      serve(order({ canEditDetails: false }));
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=edit-details]").exists()).toBe(false);
    });
  });

  describe("the delivery and the shipment", () => {
    const FORMAT = "Numer przesyłki może mieć 1–40 znaków: litery bez polskich znaków, cyfry i myślniki.";
    const shipped = (overrides: Partial<BackofficeOrder> = {}) =>
      order({
        status: "shipped",
        version: 3,
        shippedAt: "2026-11-06T09:00:00+00:00",
        delivery: { methodName: "Kurier standardowy", gross: 1999 },
        totals: { net: 34144, vat: 7853, gross: 41997, currency: "PLN" },
        allowedTransitions: ["deliver", "return"],
        canChangeTrackingNumber: true,
        ...overrides,
      });
    const numbered = { carrier: "Kurier standardowy", trackingNumber: "JJD0002-4455", trackingUrl: "https://tracking.example.com/JJD0002-4455" };

    async function open(testid: string) {
      await wrapper!.get(`[data-testid=${testid}]`).trigger("click");
      await flushPromises();
    }
    const tracking = (id: string) => page().get(`[data-testid=tracking-dialog] [data-testid=${id}]`);

    it("shows the delivery method with its cost before the totals, which include it", async () => {
      serve(order({ delivery: { methodName: "Kurier standardowy", gross: 1999 }, totals: { net: 34144, vat: 7853, gross: 41997, currency: "PLN" } }));
      wrapper = await mountView();

      expect(text("delivery-line")).toBe("Dostawa (Kurier standardowy) 19,99 zł");
      expect(text("total-gross")).toBe("419,97 zł");
    });

    it("shows a free delivery as 0,00 zł and nothing for an order placed without a method", async () => {
      serve(order({ delivery: { methodName: "Kurier standardowy", gross: 0 } }));
      wrapper = await mountView();
      expect(text("delivery-line")).toBe("Dostawa (Kurier standardowy) 0,00 zł");
      wrapper.unmount();

      serve(order());
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=delivery-line]").exists()).toBe(false);
    });

    it("shows the number with a link that opens in a new tab only for an order with a shipment", async () => {
      serve(shipped({ shipment: numbered }));
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=shipment] h2").text()).toBe("Przesyłka");
      expect(text("tracking-number")).toBe("JJD0002-4455");
      const link = wrapper.get("[data-testid=tracking-link]");
      expect(link.text()).toBe("Śledź przesyłkę (otwiera się w nowej karcie)");
      expect(link.attributes("href")).toBe("https://tracking.example.com/JJD0002-4455");
      expect(link.attributes("target")).toBe("_blank");
      expect(link.attributes("rel")).toBe("noopener noreferrer");
      wrapper.unmount();

      serve(shipped());
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=shipment]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=tracking-link]").exists()).toBe(false);
    });

    it("shows the number without a link when the method has no template", async () => {
      serve(shipped({ shipment: { carrier: null, trackingNumber: "AB-12", trackingUrl: null } }));
      wrapper = await mountView();

      expect(text("tracking-number")).toBe("AB-12");
      expect(wrapper.find("[data-testid=tracking-link]").exists()).toBe(false);
    });

    it("has the action „Dodaj numer przesyłki” without a number and „Zmień numer przesyłki” with one, only when the API allows it", async () => {
      serve(shipped());
      wrapper = await mountView();
      expect(text("change-tracking-number")).toBe("Dodaj numer przesyłki");
      wrapper.unmount();

      serve(shipped({ shipment: numbered }));
      wrapper = await mountView();
      expect(text("change-tracking-number")).toBe("Zmień numer przesyłki");
      wrapper.unmount();

      serve(shipped({ canChangeTrackingNumber: false, shipment: numbered }));
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=change-tracking-number]").exists()).toBe(false);
    });

    it("keeps the card Akcje for an order that has no other action, so that the warehouse can still correct the number", async () => {
      serve(shipped({ status: "delivered", allowedTransitions: [], shipment: numbered }));
      wrapper = await mountView("o-1", ["warehouse"]);

      expect(wrapper.findAll("[data-testid=actions] button").map((button) => button.text())).toEqual(["Zmień numer przesyłki"]);
    });

    it("has the optional field „Numer przesyłki” with a hint in the window of a shipment, and in no other window", async () => {
      serve(order({ allowedTransitions: ["ship", "cancel"] }));
      wrapper = await mountView();

      await open("action-ship");
      const labels = page().findAll("[data-testid=change-dialog] label").map((label) => label.text());
      expect(labels).toEqual(["Notatka (opcjonalnie)", "Numer przesyłki (opcjonalnie)"]);
      const field = dialog("change-tracking-number-field");
      expect(page().get("label[for=" + field.attributes("id") + "]").text()).toBe("Numer przesyłki (opcjonalnie)");
      expect(page().get(`#${field.attributes("aria-describedby")!.split(" ")[0]}`).text()).toBe("Litery, cyfry i myślniki, do 40 znaków");
      await dialog("change-cancel").trigger("click");
      await flushPromises();

      await open("action-cancel");
      expect(page().find("[data-testid=change-tracking-number-field]").exists()).toBe(false);
    });

    it("limits the tracking number field of the shipping window to 40 characters, as the API does", async () => {
      serve(order({ allowedTransitions: ["ship", "cancel"] }));
      wrapper = await mountView();

      await open("action-ship");

      expect(dialog("change-tracking-number-field").attributes("maxlength")).toBe("40");
    });

    it("ships with the number, shows the shipment of the order the API answers with, and has no number in the field next time", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: shipped({ shipment: numbered }), response: { status: 200 } });

      await open("action-ship");
      await dialog("change-tracking-number-field").setValue("JJD0002-4455");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(STATUS_CHANGES, {
        params: { path: { orderId: "o-1" } },
        body: { transition: "ship", version: 2, note: null, trackingNumber: "JJD0002-4455", picking: PICKING, lines: null },
      });
      expect(text("tracking-number")).toBe("JJD0002-4455");
      expect(text("delivery-line")).toBe("Dostawa (Kurier standardowy) 19,99 zł");
    });

    it("submits the number with Enter in its field", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: shipped(), response: { status: 200 } });

      await open("action-ship");
      await dialog("change-tracking-number-field").setValue("AB-1");
      await dialog("change-tracking-number-field").trigger("keydown.enter");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledTimes(1);
    });

    it("shows a 422 of the number at its field, tied to it and with the focus in it, and keeps the window open", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { violations: [{ propertyPath: "trackingNumber", title: FORMAT }] }, response: { status: 422 } });

      await open("action-ship");
      await dialog("change-tracking-number-field").setValue("Żółć 1");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(dialog("change-tracking-number-field-error").text()).toBe(FORMAT);
      expect(dialog("change-tracking-number-field").attributes("aria-invalid")).toBe("true");
      expect(dialog("change-tracking-number-field").attributes("aria-describedby")).toContain("change-tracking-number-field-error");
      expect(document.activeElement).toBe(dialog("change-tracking-number-field").element);
      expect(page().find("[data-testid=change-dialog]").exists()).toBe(true);
      expect(successToast).not.toHaveBeenCalled();
    });

    it("opens the window of the number on its field, with the number there is, the title of the change and a hint", async () => {
      serve(shipped({ shipment: numbered }));
      wrapper = await mountView();

      await open("change-tracking-number");

      expect(page().get("[role=dialog] h2").text()).toBe("Zmienić numer przesyłki zamówienia R-100001?");
      expect(page().get("[role=dialog] label").text()).toBe("Numer przesyłki");
      expect((tracking("tracking-number-input").element as HTMLInputElement).value).toBe("JJD0002-4455");
      expect(document.activeElement).toBe(tracking("tracking-number-input").element);
      expect(page().get("#tracking-number-hint").text()).toBe("Litery, cyfry i myślniki, do 40 znaków. Puste pole usuwa numer.");
      expect(tracking("tracking-number-input").attributes("aria-describedby")).toBe("tracking-number-hint");
      expect(tracking("tracking-submit").text()).toBe("Zapisz numer");
      expect(tracking("tracking-cancel").text()).toBe("Wróć");
    });

    it("opens the window of a number to add with the title „Dodać” and an empty field", async () => {
      serve(shipped());
      wrapper = await mountView();

      await open("change-tracking-number");

      expect(page().get("[role=dialog] h2").text()).toBe("Dodać numer przesyłki zamówienia R-100001?");
      expect((tracking("tracking-number-input").element as HTMLInputElement).value).toBe("");
    });

    it("saves the number with the version, announces it, and gives the focus back to the action", async () => {
      serve(shipped());
      wrapper = await mountView();
      mocks.put.mockResolvedValue({ data: shipped({ version: 4, shipment: numbered }), response: { status: 200 } });

      const action = wrapper.get("[data-testid=change-tracking-number]").element as HTMLElement;
      action.focus();
      await open("change-tracking-number");
      await tracking("tracking-number-input").setValue("JJD0002-4455");
      await tracking("tracking-submit").trigger("click");
      await flushPromises();

      expect(mocks.put).toHaveBeenCalledWith(TRACKING_NUMBER, { params: { path: { orderId: "o-1" } }, body: { trackingNumber: "JJD0002-4455", version: 3 } });
      expect(page().find("[data-testid=tracking-dialog]").exists()).toBe(false);
      expect(text("tracking-number")).toBe("JJD0002-4455");
      expect(successToast).toHaveBeenCalledWith("Numer przesyłki zapisany.");
      expect(text("change-tracking-number")).toBe("Zmień numer przesyłki");
      expect(document.activeElement).toBe(wrapper.get("[data-testid=change-tracking-number]").element);
    });

    it("removes the number with an empty field and says so", async () => {
      serve(shipped({ shipment: numbered }));
      wrapper = await mountView();
      mocks.put.mockResolvedValue({ data: shipped({ version: 4 }), response: { status: 200 } });

      await open("change-tracking-number");
      await tracking("tracking-number-input").setValue("");
      await tracking("tracking-submit").trigger("click");
      await flushPromises();

      expect(mocks.put).toHaveBeenCalledWith(TRACKING_NUMBER, { params: { path: { orderId: "o-1" } }, body: { trackingNumber: null, version: 3 } });
      expect(wrapper.find("[data-testid=shipment]").exists()).toBe(false);
      expect(successToast).toHaveBeenCalledWith("Numer przesyłki usunięty.");
      expect(text("change-tracking-number")).toBe("Dodaj numer przesyłki");
    });

    it("shows a 422 at the field of the window, tied to it, with the focus in it, in a live region", async () => {
      serve(shipped());
      wrapper = await mountView();
      mocks.put.mockResolvedValue({ data: undefined, error: { violations: [{ propertyPath: "trackingNumber", title: FORMAT }] }, response: { status: 422 } });

      await open("change-tracking-number");
      await tracking("tracking-number-input").setValue("Żółć");
      await tracking("tracking-submit").trigger("click");
      await flushPromises();

      expect(tracking("tracking-number-error").text()).toBe(FORMAT);
      expect(tracking("tracking-number-input").attributes("aria-invalid")).toBe("true");
      expect(tracking("tracking-number-input").attributes("aria-describedby")).toBe("tracking-number-hint tracking-number-error");
      expect(document.activeElement).toBe(tracking("tracking-number-input").element);
      expect(page().find("[data-testid=tracking-dialog]").exists()).toBe(true);
      expect(successToast).not.toHaveBeenCalled();
    });

    it("says in the window, as an alert with the focus, that the order changed (409), and shows the reloaded order", async () => {
      serve(shipped());
      wrapper = await mountView();
      mocks.put.mockResolvedValue({ data: undefined, error: { status: 409 }, response: { status: 409 } });
      serve(order({ status: "returned", version: 5, allowedTransitions: [], canChangeTrackingNumber: false }));

      await open("change-tracking-number");
      await tracking("tracking-submit").trigger("click");
      await flushPromises();

      expect(tracking("tracking-error").text()).toBe("Zamówienie zostało w międzyczasie zmienione – sprawdź jego stan.");
      expect(tracking("tracking-error").attributes("role")).toBe("alert");
      expect(document.activeElement).toBe(tracking("tracking-error").element);
      expect(text("status")).toBe("Zwrócone");
      expect(wrapper.find("[data-testid=change-tracking-number]").exists()).toBe(false);
      expect(successToast).not.toHaveBeenCalled();
    });

    it("says in the window that the staff member may not make the change (403)", async () => {
      serve(shipped());
      wrapper = await mountView();
      mocks.put.mockResolvedValue({ data: undefined, response: { status: 403 } });

      await open("change-tracking-number");
      await tracking("tracking-submit").trigger("click");
      await flushPromises();

      expect(tracking("tracking-error").text()).toBe("Nie masz uprawnień do tej zmiany.");
      expect(tracking("tracking-error").attributes("role")).toBe("alert");
      expect(document.activeElement).toBe(tracking("tracking-error").element);
    });

    it("closes with „Wróć”, gives the focus back to the action, and opens a fresh window next time", async () => {
      serve(shipped({ shipment: numbered }));
      wrapper = await mountView();

      const action = wrapper.get("[data-testid=change-tracking-number]").element as HTMLElement;
      action.focus();
      await open("change-tracking-number");
      await tracking("tracking-number-input").setValue("ZMIENIONY-1");
      await tracking("tracking-cancel").trigger("click");
      await flushPromises();

      expect(page().find("[data-testid=tracking-dialog]").exists()).toBe(false);
      expect(document.activeElement).toBe(action);
      expect(mocks.put).not.toHaveBeenCalled();
      await open("change-tracking-number");
      expect((tracking("tracking-number-input").element as HTMLInputElement).value).toBe("JJD0002-4455");
    });

    it("closes the window of the number when the screen moves to another order", async () => {
      serve(shipped());
      wrapper = await mountView();
      await open("change-tracking-number");
      expect(page().find("[data-testid=tracking-dialog]").exists()).toBe(true);

      serve(order({ orderId: "o-2", number: "R-100002" }));
      await wrapper.router.push("/orders/o-2");
      await flushPromises();

      expect(page().find("[data-testid=tracking-dialog]").exists()).toBe(false);
      expect(wrapper.get("h1").text()).toBe("Zamówienie R-100002");
    });
  });

  describe("the card Zwrot pieniędzy", () => {
    it("shows the refund with „Po terminie” and the payment to refund", async () => {
      serve(order({ status: "cancelled", allowedTransitions: [], canCompleteRefund: true, refund: refundOf({ overdue: true }) }));
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=refund] h2").text()).toBe("Zwrot pieniędzy za anulowanie");
      expect(text("refund-amount")).toBe("399,98 zł");
      expect(text("refund-due")).toBe("19.11.2026, 13:30:00");
      expect(text("refund-overdue")).toBe("Po terminie");
      expect(text("refund-state")).toBe("Do wykonania");
      expect(text("refund-payment-id")).toBe(PAYMENT_ID);
    });

    it("shows who made the refund, when, and the note", async () => {
      serve(order({ status: "cancelled", allowedTransitions: [], refund: refundOf({ completedAt: "2026-11-10T08:00:00+00:00", completedByStaffId: "s2", completedByUsername: "celina", note: "Przelew wysłany" }) }));
      wrapper = await mountView();

      expect(text("refund-state")).toBe("Wykonany");
      expect(text("refund-completed")).toBe("10.11.2026, 09:00:00, celina");
      expect(text("refund-note")).toBe("Przelew wysłany");
      expect(wrapper.find("[data-testid=refund-overdue]").exists()).toBe(false);
    });

    it("is not there for an order without a refund", async () => {
      serve(order());
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=refund]").exists()).toBe(false);
    });
  });

  describe("the window of a change", () => {
    async function open(testid: string) {
      await wrapper!.get(`[data-testid=${testid}]`).trigger("click");
      await flushPromises();
    }

    it.each([
      ["action-cancel", "Anulować zamówienie R-100001?", "Anuluj zamówienie", true],
      ["action-ship", "Oznaczyć zamówienie R-100001 jako wysłane?", "Oznacz jako wysłane", false],
    ])("has the title with the effect and the number for %s, a button of the effect and „Wróć”", async (button, title, submit, destructive) => {
      serve(order());
      wrapper = await mountView();

      await open(button);

      expect(page().get("[role=dialog] h2").text()).toBe(title);
      expect(dialog("change-submit").text()).toBe(submit);
      expect(dialog("change-submit").classes().join(" ")).toContain(destructive ? "bg-destructive" : "bg-interface");
      expect(dialog("change-cancel").text()).toBe("Wróć");
      expect(page().get("[role=dialog] h2").element.id).toBeTruthy();
    });

    it.each([
      [["deliver"], "action-deliver", "Oznaczyć zamówienie R-100001 jako dostarczone?", "Oznacz jako dostarczone", false],
      [["return"], "action-return", "Przyjąć zwrot zamówienia R-100001?", "Przyjmij zwrot", true],
    ] as const)("has the title of %s", async (transitions, button, title, submit, destructive) => {
      serve(order({ status: "shipped", allowedTransitions: [...transitions] }));
      wrapper = await mountView();

      await open(button);

      expect(page().get("[role=dialog] h2").text()).toBe(title);
      expect(dialog("change-submit").text()).toBe(submit);
      expect(dialog("change-submit").classes().join(" ")).toContain(destructive ? "bg-destructive" : "bg-interface");
    });

    it("has the title of the completion of the refund and a button of its effect", async () => {
      serve(order({ status: "cancelled", allowedTransitions: [], canCompleteRefund: true, refund: refundOf() }));
      wrapper = await mountView();

      await open("complete-refund");

      expect(page().get("[role=dialog] h2").text()).toBe("Oznaczyć zwrot pieniędzy za R-100001 jako wykonany?");
      expect(dialog("change-submit").text()).toBe("Oznacz zwrot jako wykonany");
    });

    it("puts the focus in the field „Notatka”, which is required to cancel and optional to ship", async () => {
      serve(order());
      wrapper = await mountView();

      await open("action-cancel");
      expect(document.activeElement).toBe(dialog("change-note").element);
      // Twice the 500 code points of the API: the browser counts UTF-16 units.
      expect(dialog("change-note").attributes("maxlength")).toBe("1000");
      expect(page().get("[data-testid=change-dialog] label").text()).toBe("Notatka (wymagana)");
      await dialog("change-cancel").trigger("click");
      await flushPromises();

      await open("action-ship");
      expect(page().get("[data-testid=change-dialog] label").text()).toBe("Notatka (opcjonalnie)");
    });

    it("ships with an optional note and shows the order the API answers with, with a toast with the Polish name of its status", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: order({ status: "shipped", version: 3, allowedTransitions: ["deliver", "return"] }), response: { status: 200 } });

      await open("action-ship");
      await dialog("change-note").setValue("Kurier DPD");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(STATUS_CHANGES, {
        params: { path: { orderId: "o-1" } },
        body: { transition: "ship", version: 2, note: "Kurier DPD", trackingNumber: null, picking: PICKING, lines: null },
      });
      expect(page().find("[data-testid=change-dialog]").exists()).toBe(false);
      expect(text("status")).toBe("Wysłane");
      expect(wrapper.findAll("[data-testid=actions] button").map((button) => button.text())).toEqual(["Oznacz jako dostarczone", "Przyjmij zwrot"]);
      expect(successToast).toHaveBeenCalledWith("Status zamówienia zmieniony: Wysłane.");
    });

    it.each([
      ["paid", "Do wysłania"],
      ["delivered", "Dostarczone"],
      ["cancelled", "Anulowane"],
      ["returned", "Zwrócone"],
      ["new", "Czeka na płatność"],
    ] as const)("#15: the toast after a change to %s says „%s”, never an empty name", async (status, label) => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: order({ status, allowedTransitions: [] }), response: { status: 200 } });

      await open("action-ship");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(successToast).toHaveBeenCalledWith(`Status zamówienia zmieniony: ${label}.`);
    });

    it("#15: the toast names a status the panel does not know as the API sent it", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: order({ status: "on_hold" as never, allowedTransitions: [] }), response: { status: 200 } });

      await open("action-ship");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(successToast).toHaveBeenCalledWith("Status zamówienia zmieniony: on_hold.");
    });

    it("asks for a note to cancel, sends nothing without it and puts the focus in the field", async () => {
      serve(order());
      wrapper = await mountView();

      await open("action-cancel");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(dialog("change-note-error").text()).toBe("Podaj notatkę.");
      expect(dialog("change-note").attributes("aria-invalid")).toBe("true");
      expect(mocks.post).not.toHaveBeenCalled();
      expect(document.activeElement).toBe(dialog("change-note").element);
    });

    it("completes the refund with the version of the view, with a toast, and the focus on the H1 when the button is gone", async () => {
      serve(order({ status: "cancelled", version: 3, allowedTransitions: [], canCompleteRefund: true, refund: refundOf() }));
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: order({ status: "cancelled", version: 4, allowedTransitions: [], canCompleteRefund: false, refund: refundOf({ completedAt: "2026-11-10T08:00:00+00:00" }) }), response: { status: 200 } });

      await open("complete-refund");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(REFUND_COMPLETION, { params: { path: { orderId: "o-1" } }, body: { returnId: null, version: 3, note: null } });
      expect(wrapper.find("[data-testid=complete-refund]").exists()).toBe(false);
      expect(successToast).toHaveBeenCalledWith("Zwrot oznaczony jako wykonany.");
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("puts the focus on the H1 of the order after a change that leaves an action", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: order({ status: "shipped", version: 3, allowedTransitions: ["deliver"] }), response: { status: 200 } });

      await open("action-ship");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(document.activeElement).toBe(wrapper.get("h1").element);
      expect(wrapper.get("h1").attributes("tabindex")).toBe("-1");
      expect(wrapper.findAll("[data-testid=actions] button").map((button) => button.text())).toEqual(["Oznacz jako dostarczone"]);
    });

    it("puts the focus on the H1 of the order when the change leaves no action, and the group of operations goes away", async () => {
      serve(order({ allowedTransitions: ["cancel"] }));
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: order({ status: "cancelled", version: 3, allowedTransitions: [], canCompleteRefund: false }), response: { status: 200 } });

      await open("action-cancel");
      await dialog("change-note").setValue("Klient zrezygnował");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(wrapper.find("[data-testid=actions]").exists()).toBe(false);
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("closes the dialog on a 409, reloads the order, and shows the conflict with the focus on it", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { status: 409 }, response: { status: 409 } });
      serve(order({ status: "shipped", version: 3, allowedTransitions: ["deliver"] }));

      await open("action-ship");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(page().find("[data-testid=change-dialog]").exists()).toBe(false);
      expect(text("conflict")).toBe("Zamówienie zostało w międzyczasie zmienione – sprawdź jego stan.");
      expect(wrapper.get("[data-testid=conflict]").attributes("tabindex")).toBe("-1");
      expect(document.activeElement).toBe(wrapper.get("[data-testid=conflict]").element);
      expect(text("status")).toBe("Wysłane");
      expect(wrapper.findAll("[data-testid=actions] button").map((button) => button.text())).toEqual(["Oznacz jako dostarczone"]);
      expect(successToast).not.toHaveBeenCalled();
    });

    it("shows a 422 at the note field with the focus in it, and keeps the dialog open", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({
        data: undefined,
        error: { violations: [{ propertyPath: "note", title: "Notatka może mieć najwyżej 500 znaków." }] },
        response: { status: 422 },
      });

      await open("action-cancel");
      await dialog("change-note").setValue("Powód");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(dialog("change-note-error").text()).toBe("Notatka może mieć najwyżej 500 znaków.");
      expect(document.activeElement).toBe(dialog("change-note").element);
      expect(successToast).not.toHaveBeenCalled();
    });

    it("#260 F8: shows a 403 in the message of the dialog, with the focus on it", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, response: { status: 403 } });

      await open("action-ship");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(dialog("change-error").text()).toBe("Nie masz uprawnień do tej zmiany.");
      expect(dialog("change-error").attributes("role")).toBe("alert");
      expect(document.activeElement).toBe(dialog("change-error").element);
    });

  });

  // docs/features/admin-screens/spec.md, „Okna zamówienia w trakcie zapisu”: while a change is sent, the window it was
  // sent from stays open and takes no input.
  // Minimal sets of custom roles (docs/features/staff-rbac/spec.md, „Panel”): the card asks only what the permissions
  // allow and keeps the data of the order, without links to screens the staff member may not open.
  describe("with a minimal set of permissions", () => {
    const asked = () => mocks.get.mock.calls.map(([path]) => path);

    it("shows orders.view alone the order with its requests and lines, without the plan and links to other modules", async () => {
      serve(order({
        allowedTransitions: [],
        returnRequests: [{ id: "q-1", number: "R-100001/1", kind: "withdrawal", reason: null, status: "submitted", submittedAt: "2026-11-12T10:00:00+00:00", lines: [{ variantId: "v-1", quantity: 1 }] }],
      }));
      wrapper = await mountView("o-1", staffCan("orders.view"));

      expect(asked()).not.toContain(PICKING_PLAN);
      expect(asked()).not.toContain(WAREHOUSES);
      expect(asked()).not.toContain(INVOICES);
      expect(wrapper.find("[data-testid=picking-plan]").exists()).toBe(false);
      expect(wrapper.get("[data-testid=line-name]").attributes("href")).toBeUndefined();
      expect(wrapper.get("[data-testid=line-name]").text()).toBe("Buty szosowe Tarvik Asfalt 200");
      expect(wrapper.find("[data-testid=order-return-request-link]").exists()).toBe(false);
      expect(wrapper.get("[data-testid=order-return-request-number]").text()).toBe("R-100001/1");
    });

    it("lets orders.fulfil with what it requires read the plan and offer the shipment", async () => {
      serve(order());
      wrapper = await mountView("o-1", staffCan("orders.view", "orders.fulfil", "inventory.stock.view"));

      expect(asked()).toContain(PICKING_PLAN);
      expect(wrapper.get("[data-testid=action-ship]").attributes("disabled")).toBeUndefined();
    });
  });

  describe("the picking plan", () => {
    it("shows, for a paid order, the warehouses each line is taken from", async () => {
      serve(order());
      wrapper = await mountView();

      expect(mocks.get).toHaveBeenCalledWith(PICKING_PLAN, { params: { path: { reservationKey: "o-1" } } });
      const line = wrapper.get("[data-testid=picking-plan-line]");
      expect(line.text().replace(/\s+/g, " ")).toContain("Buty szosowe Tarvik Asfalt 200 (czarne, 42) – 2 szt.");
      expect(wrapper.findAll("[data-testid=picking-plan-warehouse]").map((part) => part.text().replace(/\s+/g, " "))).toEqual([
        "GLOWNY — Magazyn główny: 1 szt.",
        "POZNAN — Poznań: 1 szt.",
      ]);
      expect(wrapper.get("[data-testid=action-ship]").attributes("disabled")).toBeUndefined();
    });

    it("says that a line is in no warehouse", async () => {
      servePlan([{ variantId: "v-1", quantity: 2, warehouses: [] }]);
      serve(order());
      wrapper = await mountView();

      expect(text("picking-plan-empty")).toBe("Brak w magazynach.");
    });

    it("is not there, and not read, for an order that is not paid", async () => {
      serve(order({ status: "shipped", allowedTransitions: ["deliver"] }));
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=picking-plan]").exists()).toBe(false);
      expect(mocks.get.mock.calls.some(([path]) => path === PICKING_PLAN)).toBe(false);
    });

    it("blocks the shipment while the plan is read", async () => {
      servePlan("pending");
      serve(order());
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=picking-plan-loading]").exists()).toBe(true);
      expect(wrapper.get("[data-testid=action-ship]").attributes("disabled")).toBeDefined();
      expect(wrapper.get("[data-testid=action-cancel]").attributes("disabled")).toBeUndefined();
    });

    it("blocks the shipment after a failed read and reads again with „Spróbuj ponownie”", async () => {
      servePlan(503);
      serve(order());
      wrapper = await mountView();
      expect(text("picking-plan-error")).toContain("Nie udało się pobrać planu kompletacji (HTTP 503).");
      expect(wrapper.get("[data-testid=action-ship]").attributes("disabled")).toBeDefined();

      servePlan(PLAN_LINES);
      await wrapper.get("[data-testid=picking-plan-retry]").trigger("click");
      await flushPromises();

      expect(wrapper.find("[data-testid=picking-plan-error]").exists()).toBe(false);
      expect(wrapper.get("[data-testid=action-ship]").attributes("disabled")).toBeUndefined();
    });

    it("says the plan changed when the API refuses it, and reads the order and the plan again", async () => {
      serve(order());
      wrapper = await mountView();
      const planReads = () => mocks.get.mock.calls.filter(([path]) => path === PICKING_PLAN).length;
      const readsBefore = planReads();
      mocks.post.mockResolvedValue({
        data: undefined,
        error: { type: "tag:piotrp321.github.io,2026:shop/problems/picking-plan-changed", status: 409, detail: "Plan kompletacji się zmienił. Odśwież zamówienie." },
        response: { status: 409 },
      });

      await wrapper.get("[data-testid=action-ship]").trigger("click");
      await flushPromises();
      await page().get("[data-testid=change-dialog] [data-testid=change-submit]").trigger("click");
      await flushPromises();

      expect(text("conflict")).toBe("Plan kompletacji się zmienił. Wczytaliśmy aktualny plan – sprawdź go i wyślij ponownie.");
      expect(planReads()).toBeGreaterThan(readsBefore);
    });

    it("blocks the shipment with the old plan while the plan is read again after the conflict", async () => {
      serve(order());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({
        data: undefined,
        error: { type: "tag:piotrp321.github.io,2026:shop/problems/picking-plan-changed", status: 409, detail: "Plan kompletacji się zmienił. Odśwież zamówienie." },
        response: { status: 409 },
      });
      servePlan("pending");

      await wrapper.get("[data-testid=action-ship]").trigger("click");
      await flushPromises();
      await page().get("[data-testid=change-dialog] [data-testid=change-submit]").trigger("click");
      await flushPromises();

      expect(wrapper.get("[data-testid=action-ship]").attributes("disabled")).toBeDefined();
    });

    it("„Spróbuj ponownie” leaves the focus on the heading of the plan, not on the body", async () => {
      servePlan(503);
      serve(order());
      wrapper = await mountView();
      servePlan(PLAN_LINES);

      const retry = wrapper.get("[data-testid=picking-plan-retry]");
      (retry.element as HTMLElement).focus();
      await retry.trigger("click");
      await flushPromises();

      expect(document.activeElement?.textContent?.trim()).toBe("Kompletacja");
    });
  });

  describe("a save in flight", () => {
    interface SaveWindow {
      name: string;
      /** The order the window is opened on. */
      order: (overrides?: Partial<BackofficeOrder>) => BackofficeOrder;
      /** The action that opens the window. */
      opener: string;
      root: string;
      submit: string;
      cancel: string;
      /** The fields that take text. */
      fields: string[];
      /** The field a 422 points at, which Enter submits from. */
      field: string;
      send: () => typeof mocks.post;
      error: string;
    }

    const answered = (overrides: Partial<BackofficeOrder> = {}) => order({ status: "shipped", version: 3, allowedTransitions: ["deliver"], canChangeTrackingNumber: true, ...overrides });
    const windows: SaveWindow[] = [
      {
        name: "the window of a change",
        order: (overrides) => order(overrides),
        opener: "action-ship",
        root: "change-dialog",
        submit: "change-submit",
        cancel: "change-cancel",
        fields: ["change-note", "change-tracking-number-field"],
        field: "change-tracking-number-field",
        send: () => mocks.post,
        error: "change-error",
      },
      {
        name: "the window of the tracking number",
        order: (overrides) => answered(overrides),
        opener: "change-tracking-number",
        root: "tracking-dialog",
        submit: "tracking-submit",
        cancel: "tracking-cancel",
        fields: ["tracking-number-input"],
        field: "tracking-number-input",
        send: () => mocks.put,
        error: "tracking-error",
      },
    ];

    type Answer = { data?: BackofficeOrder; error?: unknown; response: { status: number } };
    function deferred() {
      let resolve!: (value: Answer) => void;
      let reject!: (reason: unknown) => void;
      const promise = new Promise<Answer>((done, fail) => {
        resolve = done;
        reject = fail;
      });
      return { promise, resolve, reject };
    }

    const pressEscape = () => (document.activeElement ?? document.body).dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
    const clickOutside = () => document.querySelector("[data-slot=dialog-overlay]")!.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0 }));
    const settle = async () => {
      await new Promise((done) => setTimeout(done, 10));
      await flushPromises();
    };

    describe.each(windows)("$name", (target) => {
      const inWindow = (id: string) => page().get(`[data-testid=${target.root}] [data-testid=${id}]`);
      const windowExists = () => page().find(`[data-testid=${target.root}]`).exists();
      const closeButton = () => page().get(`[data-testid=${target.root}] [data-slot=dialog-close]`);

      /** Opens the window, types into its field and sends the change, which the test answers later. */
      async function sendHeld() {
        serve(target.order());
        wrapper = await mountView();
        const held = deferred();
        target.send().mockReturnValue(held.promise);
        await wrapper.get(`[data-testid=${target.opener}]`).trigger("click");
        await settle();
        await inWindow(target.field).setValue("AB-1");
        (inWindow(target.submit).element as HTMLElement).focus();
        await inWindow(target.submit).trigger("click");
        await flushPromises();
        return held;
      }

      it.each(["Escape", "a click outside", "„Wróć”", "„Zamknij”"])("stays open on %s, and the change still ends with its toast", async (way) => {
        const held = await sendHeld();
        expect(target.send()).toHaveBeenCalledTimes(1);

        const close: Record<string, () => Promise<unknown> | unknown> = {
          Escape: pressEscape,
          "a click outside": clickOutside,
          "„Wróć”": () => inWindow(target.cancel).trigger("click"),
          "„Zamknij”": () => closeButton().trigger("click"),
        };
        await close[way]!();
        await settle();

        expect(windowExists()).toBe(true);
        expect(successToast).not.toHaveBeenCalled();
        held.resolve({ data: answered({ shipment: { carrier: "Kurier", trackingNumber: "AB-1", trackingUrl: null } }), response: { status: 200 } });
        await settle();

        expect(successToast).toHaveBeenCalledTimes(1);
        expect(windowExists()).toBe(false);
      });

      it("has aria-disabled instead of disabled on the button of the effect, keeps the focus on it, and takes no typing", async () => {
        await sendHeld();

        const submit = inWindow(target.submit);
        expect(submit.attributes("aria-disabled")).toBe("true");
        expect(submit.attributes("disabled")).toBeUndefined();
        expect(document.activeElement).toBe(submit.element);
        for (const id of target.fields) {
          expect(inWindow(id).attributes("readonly"), id).toBeDefined();
        }
      });

      it("sends one request for the second click, Enter and Space on the button and Enter in the field", async () => {
        await sendHeld();
        const submit = inWindow(target.submit);

        await submit.trigger("click");
        await submit.trigger("keydown.enter");
        await submit.trigger("keydown.space");
        await submit.trigger("keyup.space");
        await submit.trigger("click");
        await inWindow(target.field).trigger("keydown.enter");
        await flushPromises();

        expect(target.send()).toHaveBeenCalledTimes(1);
      });

      it("lifts the block after a 422: the window stays, the field keeps its value and takes changes, the error is at it with the focus", async () => {
        const held = await sendHeld();
        held.resolve({ data: undefined, error: { violations: [{ propertyPath: "trackingNumber", title: "Zły numer." }] }, response: { status: 422 } });
        await settle();

        expect(windowExists()).toBe(true);
        expect(inWindow(target.submit).attributes("aria-disabled")).toBeUndefined();
        expect((inWindow(target.field).element as HTMLInputElement).value).toBe("AB-1");
        expect(inWindow(target.field).attributes("readonly")).toBeUndefined();
        expect(page().get(`[data-testid=${target.root}] [data-form-error]`).text()).toBe("Zły numer.");
        expect(document.activeElement).toBe(inWindow(target.field).element);
        await inWindow(target.field).setValue("AB-2");
        target.send().mockResolvedValue({ data: answered(), response: { status: 200 } });
        await inWindow(target.submit).trigger("click");
        await settle();

        expect(target.send()).toHaveBeenCalledTimes(2);
        expect(successToast).toHaveBeenCalledTimes(1);
      });

      it.each([
        ["a network error", { reject: new Error("offline") }, /Sprawdź połączenie z API\./],
        ["a 403", { answer: { data: undefined, response: { status: 403 } } }, /^Nie masz uprawnień do tej zmiany\.$/],
        ["a 500", { answer: { data: undefined, response: { status: 500 } } }, /\(HTTP 500\)/],
      ] as const)("lifts the block after %s: the message is in the window with the focus, the value stays, and the next try sends a new request", async (_name, outcome, message) => {
        const held = await sendHeld();
        if ("reject" in outcome) {
          held.reject(outcome.reject);
        } else {
          held.resolve(outcome.answer);
        }
        await settle();

        expect(windowExists()).toBe(true);
        expect(inWindow(target.error).text()).toMatch(message);
        expect(document.activeElement).toBe(inWindow(target.error).element);
        expect(inWindow(target.submit).attributes("aria-disabled")).toBeUndefined();
        expect((inWindow(target.field).element as HTMLInputElement).value).toBe("AB-1");
        expect(inWindow(target.field).attributes("readonly")).toBeUndefined();
        target.send().mockResolvedValue({ data: answered(), response: { status: 200 } });
        await inWindow(target.submit).trigger("click");
        await settle();

        expect(target.send()).toHaveBeenCalledTimes(2);
        expect(successToast).toHaveBeenCalledTimes(1);
      });

      it("lifts the block after a 409 and reloads the order", async () => {
        const held = await sendHeld();
        serve(answered({ version: 5, allowedTransitions: [] }));
        held.resolve({ data: undefined, error: { status: 409 }, response: { status: 409 } });
        await settle();

        expect(detailReads()).toBe(2);
        expect(text("status")).toBe("Wysłane");
        expect(successToast).not.toHaveBeenCalled();
        if (target.root === "change-dialog") {
          // The window of a change closes, and the conflict, not the window, says what happened.
          expect(windowExists()).toBe(false);
          expect(document.activeElement).toBe(wrapper!.get("[data-testid=conflict]").element);
        } else {
          // The window of the number stays with the message and the value.
          expect(windowExists()).toBe(true);
          expect(inWindow(target.error).text()).toBe("Zamówienie zostało w międzyczasie zmienione – sprawdź jego stan.");
          expect(document.activeElement).toBe(inWindow(target.error).element);
          expect((inWindow(target.field).element as HTMLInputElement).value).toBe("AB-1");
          expect(inWindow(target.field).attributes("readonly")).toBeUndefined();
          expect(inWindow(target.submit).attributes("aria-disabled")).toBeUndefined();
        }
      });

      it("closes the window when the screen moves to another order, drops the late answer, and closes the window opened there with Escape", async () => {
        const held = await sendHeld();

        serve(target.order({ orderId: "o-2", number: "R-100002" }));
        await wrapper!.router.push("/orders/o-2");
        await settle();
        expect(windowExists()).toBe(false);
        expect(wrapper!.get("h1").text()).toBe("Zamówienie R-100002");

        // The save of the first order is still in flight: the new window waits for it, but is not locked.
        const statusBefore = text("status");
        await wrapper!.get(`[data-testid=${target.opener}]`).trigger("click");
        await settle();
        expect(windowExists()).toBe(true);
        expect(inWindow(target.submit).attributes("aria-disabled")).toBe("true");
        held.resolve({ data: answered(), response: { status: 200 } });
        await settle();

        expect(successToast).not.toHaveBeenCalled();
        expect(wrapper!.get("h1").text()).toBe("Zamówienie R-100002");
        expect(text("status")).toBe(statusBefore);
        expect(windowExists()).toBe(true);
        expect(inWindow(target.submit).attributes("aria-disabled")).toBeUndefined();
        pressEscape();
        await settle();
        expect(windowExists()).toBe(false);
      });
    });
  });

  describe("the card Płatności", () => {
    const rows = () => wrapper!.findAll("[data-testid=payment-row]");

    it("shows each payment of the order: provider, status, amount, dates and the id", async () => {
      servePayments([
        payment({ paymentId: "p-2", provider: "demo-card", status: "failed", amount: 2500, createdAt: "2026-11-05T12:50:00+00:00", executedAt: null }),
        payment({ paymentId: "p-1" }),
      ]);
      serve(order());
      wrapper = await mountView();

      expect(heading("Płatności")).toBeDefined();
      expect(rows()).toHaveLength(2);
      const [failed, paid] = rows();
      expect(failed!.get("[data-testid=payment-provider]").text()).toBe("Karta płatnicza (demo)");
      expect(failed!.get("[data-testid=payment-status]").text()).toBe("Nieudana");
      expect(failed!.get("[data-testid=payment-amount]").text().replace(/\s/g, " ")).toBe("25,00 zł");
      expect(failed!.get("[data-testid=payment-created]").text()).toMatch(/^05\.11\.2026.*13:50:00$/);
      expect(failed!.find("[data-testid=payment-executed]").exists()).toBe(false);
      expect(failed!.get("[data-testid=payment-row-id]").text()).toBe("p-2");
      expect(paid!.get("[data-testid=payment-provider]").text()).toBe("Szybki przelew (demo)");
      expect(paid!.get("[data-testid=payment-status]").text()).toBe("Zapłacona");
      expect(paid!.get("[data-testid=payment-executed]").text()).toMatch(/^05\.11\.2026.*13:40:00$/);
      expect(paid!.find("[data-testid=payment-refund]").exists()).toBe(false);
      expect(mocks.get).toHaveBeenCalledWith(PAYMENTS, { params: { path: { orderId: "o-1" } } });
    });

    it("marks a payment to refund with the reason and since when, and links the refunds of payments for who completes them", async () => {
      servePayments([payment({ refund: { reason: "order_cancelled", requiredAt: "2026-11-06T09:00:00+00:00", completion: null } })]);
      serve(order({ status: "cancelled", allowedTransitions: [] }));
      wrapper = await mountView("o-1", ["support"]);

      const refund = rows()[0]!.get("[data-testid=payment-refund]");
      expect(refund.get("[data-testid=payment-refund-state]").text()).toBe("Do zwrotu: Zapłacono po anulowaniu");
      expect(refund.get("[data-testid=payment-refund-since]").text()).toMatch(/^Od 06\.11\.2026.*10:00:00$/);
      expect(refund.get("[data-testid=payment-refund-link]").attributes("href")).toBe("/payment-refunds");
    });

    it("has no link to the refunds of payments for warehouse, who does not complete them", async () => {
      servePayments([payment({ refund: { reason: "duplicate", requiredAt: "2026-11-06T09:00:00+00:00", completion: null } })]);
      serve(order());
      wrapper = await mountView("o-1", ["warehouse"]);

      expect(rows()[0]!.get("[data-testid=payment-refund-state]").text()).toBe("Do zwrotu: Podwójna płatność");
      expect(wrapper.find("[data-testid=payment-refund-link]").exists()).toBe(false);
    });

    it("shows a refund done with when, who and the note, without a link", async () => {
      servePayments([
        payment({
          refund: { reason: "paid_after_deadline", requiredAt: "2026-11-06T09:00:00+00:00", completion: { completedAt: "2026-11-07T10:00:00+00:00", staffUsername: "ola", note: "Przelew zwrotny" } },
        }),
      ]);
      serve(order({ status: "cancelled", allowedTransitions: [] }));
      wrapper = await mountView();

      const refund = rows()[0]!.get("[data-testid=payment-refund]");
      expect(refund.get("[data-testid=payment-refund-state]").text()).toBe("Zwrócona: Zapłacono po terminie");
      expect(refund.get("[data-testid=payment-refund-completed]").text()).toMatch(/^07\.11\.2026.*11:00:00, ola$/);
      expect(refund.get("[data-testid=payment-refund-note]").text()).toBe("Przelew zwrotny");
      expect(wrapper.find("[data-testid=payment-refund-link]").exists()).toBe(false);
    });

    it("says the order has no payments", async () => {
      serve(order({ status: "new", paidAt: null, paymentId: null, allowedTransitions: ["cancel"] }));
      wrapper = await mountView();

      expect(text("payments-empty")).toBe("Zamówienie nie ma płatności.");
      expect(rows()).toHaveLength(0);
    });

    it("shows a skeleton while the payments load", async () => {
      servePayments("pending");
      serve(order());
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=payments-loading]").exists()).toBe(true);
      expect(wrapper.find("[data-testid=payments-empty]").exists()).toBe(false);
    });

    it("shows a read error of the payments with a retry, while the order stays", async () => {
      servePayments(500);
      serve(order());
      wrapper = await mountView();

      expect(text("payments-error")).toContain("Nie udało się pobrać płatności (HTTP 500).");
      expect(wrapper.get("h1").text()).toBe("Zamówienie R-100001");

      servePayments([payment()]);
      await wrapper.get("[data-testid=payments-retry]").trigger("click");
      await flushPromises();

      expect(wrapper.find("[data-testid=payments-error]").exists()).toBe(false);
      expect(rows()).toHaveLength(1);
    });

    it("tells a role without access that it has none, without a retry", async () => {
      servePayments(403);
      serve(order());
      wrapper = await mountView();

      expect(text("payments-error")).toBe("Nie masz dostępu do płatności zamówień.");
      expect(wrapper.find("[data-testid=payments-retry]").exists()).toBe(false);
    });

    it("reads the payments again when a change gives a new version of the order", async () => {
      serve(order({ status: "new", paidAt: null, allowedTransitions: ["cancel"] }));
      wrapper = await mountView();
      expect(paymentReads()).toBe(1);

      mocks.post.mockResolvedValue({ data: order({ status: "cancelled", version: 3, allowedTransitions: [] }), response: { status: 200 } });
      await wrapper.get("[data-testid=action-cancel]").trigger("click");
      await flushPromises();
      await dialog("change-note").setValue("Klient zrezygnował");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(paymentReads()).toBe(2);
    });
  });

  describe("the card Faktury", () => {
    type OrderInvoice = components["schemas"]["BackofficeInvoiceDocument"];
    const invoiceDocument = (overrides: Partial<OrderInvoice> = {}): OrderInvoice => ({
      invoiceId: "i-1",
      kind: "invoice",
      correctionKind: null,
      number: "FV/1/12/2026",
      issuedAt: "2026-12-02T10:15:00+00:00",
      totalGross: 39998,
      currency: "PLN",
      ksefStatus: "accepted",
      correctedInvoiceId: null,
      returnSequence: null,
      ...overrides,
    });
    const invoiceReads = () => mocks.get.mock.calls.filter(([path]) => path === INVOICES).length;

    afterEach(() => {
      invoicesAnswer = async () => ({ data: { items: [] }, response: { status: 200 } });
    });

    it.each([["admin"], ["support"]] as string[][])("lists the documents of the order for %s, each leading to its card", async (role) => {
      invoicesAnswer = async () => ({ data: { items: [invoiceDocument(), invoiceDocument({ invoiceId: "i-2", kind: "correction", correctionKind: "return", number: "KOR/1/12/2026", totalGross: -2500, ksefStatus: "queued" })] }, response: { status: 200 } });
      serve(order());
      wrapper = await mountView("o-1", [role]);

      expect(mocks.get).toHaveBeenCalledWith(INVOICES, { params: { path: { orderId: "o-1" } } });
      const rows = wrapper.findAll("[data-testid=order-invoice]");
      expect(rows.map((row) => row.get("[data-testid=order-invoice-link]").text())).toEqual(["FV/1/12/2026", "KOR/1/12/2026"]);
      expect(rows[1]!.get("[data-testid=order-invoice-link]").attributes("href")).toBe("/invoices/i-2");
      expect(rows[1]!.text()).toContain("Korekta – zwrot");
      expect(rows[1]!.text()).toContain("KSeF: W kolejce");
    });

    it.each([["warehouse"], ["marketing"]] as string[][])("is not there for %s, and the documents are not read", async (role) => {
      serve(order());
      wrapper = await mountView("o-1", [role]);

      expect(wrapper.find("[data-testid=order-invoices]").exists()).toBe(false);
      expect(invoiceReads()).toBe(0);
    });

    it("says that the order has no documents yet, with a refresh that shows the invoice issued after the shipment", async () => {
      serve(order({ status: "new" }));
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=order-invoices-empty]").text()).toContain("Zamówienie nie ma jeszcze dokumentów.");

      invoicesAnswer = async () => ({ data: { items: [invoiceDocument()] }, response: { status: 200 } });
      await wrapper.get("[data-testid=order-invoices-refresh]").trigger("click");
      await flushPromises();

      expect(wrapper.findAll("[data-testid=order-invoice]")).toHaveLength(1);
      expect(invoiceReads()).toBe(2);
    });

    it("shows the error with a retry that reads the documents again", async () => {
      invoicesAnswer = async () => ({ data: undefined, response: { status: 500 } });
      serve(order());
      wrapper = await mountView();
      expect(wrapper.get("[data-testid=order-invoices-error]").text()).toContain("Nie udało się pobrać faktur (HTTP 500).");

      invoicesAnswer = async () => ({ data: { items: [invoiceDocument()] }, response: { status: 200 } });
      await wrapper.get("[data-testid=order-invoices-retry]").trigger("click");
      await flushPromises();

      expect(wrapper.findAll("[data-testid=order-invoice]")).toHaveLength(1);
      expect(invoiceReads()).toBe(2);
    });
  });

  describe("the warning in the window cancelling a new order", () => {
    const WARNING = "Klient mógł już zapłacić. Po anulowaniu wpłatę trzeba będzie zwrócić.";
    const newOrder = () => order({ status: "new", paidAt: null, paymentId: null, allowedTransitions: ["cancel"] });

    async function openCancel() {
      await wrapper!.get("[data-testid=action-cancel]").trigger("click");
      await flushPromises();
    }

    it.each(["pending", "succeeded"] as const)("warns when a payment is %s", async (status) => {
      servePayments([payment({ status: "failed" }), payment({ status })]);
      serve(newOrder());
      wrapper = await mountView();

      await openCancel();

      expect(dialog("cancel-payment-warning").text()).toBe(WARNING);
    });

    it.each([
      ["no payment", [] as OrderPayment[]],
      ["only failed and cancelled payments", [payment({ status: "failed" }), payment({ status: "cancelled" })]],
    ])("does not warn with %s", async (_name, payments) => {
      servePayments(payments);
      serve(newOrder());
      wrapper = await mountView();

      await openCancel();

      expect(page().find("[data-testid=change-dialog] [data-testid=cancel-payment-warning]").exists()).toBe(false);
    });

    it.each([
      ["failed", 500 as const],
      ["are still loading", "pending" as const],
    ])("warns when the payments %s, since a payment cannot be ruled out", async (_name, answer) => {
      servePayments(answer);
      serve(newOrder());
      wrapper = await mountView();

      await openCancel();

      expect(dialog("cancel-payment-warning").text()).toBe(WARNING);
    });

    it("does not warn when cancelling a paid order, whose refund the order itself records", async () => {
      servePayments([payment()]);
      serve(order());
      wrapper = await mountView();

      await openCancel();

      expect(page().find("[data-testid=change-dialog] [data-testid=cancel-payment-warning]").exists()).toBe(false);
    });
  });

  describe("the effects in the window of a change of the status", () => {
    async function openCancel() {
      await wrapper!.get("[data-testid=action-cancel]").trigger("click");
      await flushPromises();
    }

    it("lists what the API says the cancellation does: the refund with its due date, the email, the stock", async () => {
      serve(order());
      wrapper = await mountView();

      await openCancel();

      const effects = dialog("transition-effects").text().replace(/\s+/g, " ");
      expect(effects).toContain("Zwrot pieniędzy: 399,98 zł");
      expect(effects).toContain("termin do");
      expect(effects).toContain("Klient dostanie e-mail");
      expect(effects).toContain("Rezerwacja wróci na stan");
      expect(effects).not.toContain("faktura");
      expect(page().find("[data-testid=change-dialog] [data-testid=cancel-payment-warning]").exists()).toBe(false);
    });

    it("shows the effects of the chosen change only, and says when the customer gets no email", async () => {
      serve(order({ transitionEffects: [{ transition: "ship", refund: null, customerNotified: false, stockReleased: false, invoiceIssued: true, invoiceCorrected: false }, { transition: "cancel", refund: null, customerNotified: true, stockReleased: false, invoiceIssued: false, invoiceCorrected: false }] }));
      wrapper = await mountView();

      await wrapper.get("[data-testid=action-ship]").trigger("click");
      await flushPromises();

      expect(dialog("effect-email").text()).toBe("Klient nie dostanie e-maila");
      expect(dialog("effect-invoice").text()).toBe("Zostanie wystawiona faktura");
      expect(page().find("[data-testid=change-dialog] [data-testid=effect-refund]").exists()).toBe(false);
    });
  });

  describe("the lines of the order", () => {
    it("shows the thumbnail, the link to the product and the SKU, and a placeholder without an image", async () => {
      const [first, second] = order().lines;
      serve(
        order({
          lines: [
            { ...first!, sku: "TAR-ASF-200", image: { alt: "Buty szosowe", variants: { webp: [{ width: 96, url: "https://img.example/buty-96.webp" }] } } },
            { ...second!, sku: null, image: null },
          ],
        }),
      );
      wrapper = await mountView();

      const rows = wrapper.findAll("[data-testid=line-row]");
      expect(rows[0]!.get("[data-testid=line-image]").attributes("alt")).toBe("Buty szosowe");
      expect(rows[0]!.get("[data-testid=line-name]").attributes("href")).toBe("/products/p-v-1");
      expect(rows[0]!.get("[data-testid=line-sku]").text()).toBe("SKU: TAR-ASF-200");
      expect(rows[1]!.find("[data-testid=line-image]").exists()).toBe(false);
      expect(rows[1]!.find("[data-testid=line-image-placeholder]").exists()).toBe(true);
      expect(rows[1]!.find("[data-testid=line-sku]").exists()).toBe(false);
    });

    it("shows the payment state next to the status of the order", async () => {
      serve(order({ paymentState: "refund_pending" }));
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=payment-state]").text()).toBe("Zwrot do wykonania");
    });
  });

  describe("the restock of a returned order", () => {
    // An order with one return (2 pairs and a bottle) whose goods wait for the restock.
    const returned = (overrides: Partial<BackofficeOrder> = {}) =>
      order({ status: "returned", version: 4, allowedTransitions: [], returnedAt: "2026-11-10T09:00:00+00:00", canRestockReturn: true, returns: [returnOf()], ...overrides });
    const restockedReturn = () =>
      returnOf({
        lines: [
          { variantId: "v-1", quantity: 2, restockedQuantity: 1 },
          { variantId: "v-2", quantity: 1, restockedQuantity: 0 },
        ],
        restock: { restockedAt: "2026-11-11T08:00:00+00:00", staffId: "u1", staffUsername: "anna", note: "Jedna para zniszczona" },
      });
    const restocked = () =>
      returned({
        version: 5,
        canRestockReturn: false,
        returns: [restockedReturn()],
        lines: [
          { productId: "p-v-1", sku: null, image: null, variantId: "v-1", productName: "Buty szosowe Tarvik Asfalt 200", variantLabel: "czarne, 42", quantity: 2, unitGross: 19999, grossBeforeDiscount: 39998, discountGross: 0, lineGross: 39998, promotion: null, restockedQuantity: 1, returnedQuantity: 2, returnableQuantity: 0 },
          { productId: "p-v-2", sku: null, image: null, variantId: "v-2", productName: "Bidon", variantLabel: "", quantity: 1, unitGross: 2500, grossBeforeDiscount: 2500, discountGross: 0, lineGross: 2500, promotion: null, restockedQuantity: 0, returnedQuantity: 1, returnableQuantity: 0 },
        ],
      });
    const quantities = () => page().findAll("[data-testid=change-dialog] [data-testid=restock-quantity]");

    async function openRestock() {
      await wrapper!.get("[data-testid=restock-return-1]").trigger("click");
      await flushPromises();
    }

    it("has the required field „Magazyn” with the first warehouse by priority", async () => {
      serve(returned());
      wrapper = await mountView();

      await openRestock();

      const field = page().get("[data-testid=change-dialog] #restock-warehouse");
      expect(field.attributes("aria-required")).toBe("true");
      expect((field.element as HTMLInputElement).value).toBe("GLOWNY — Magazyn główny");
    });

    it("sends nothing without a warehouse when the warehouses could not be read", async () => {
      serve(returned());
      const served = mocks.get.getMockImplementation()!;
      mocks.get.mockImplementation(async (path: string, ...rest: unknown[]) =>
        path === WAREHOUSES ? { data: undefined, response: { status: 503 } } : served(path, ...rest),
      );
      wrapper = await mountView();

      await openRestock();
      expect(page().get("[data-testid=change-dialog] [data-testid=restock-warehouses-error]").text()).toContain("Nie udało się pobrać magazynów (HTTP 503).");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).not.toHaveBeenCalled();
      expect(dialog("restock-warehouse-error").text()).toBe("Wybierz magazyn, na który wraca towar.");
      expect(document.activeElement).toBe(page().get("[data-testid=change-dialog] #restock-warehouse").element);
    });

    it("„Spróbuj ponownie” of the warehouses moves the focus to the field „Magazyn”, not to the body", async () => {
      serve(returned());
      const served = mocks.get.getMockImplementation()!;
      let failing = true;
      mocks.get.mockImplementation(async (path: string, ...rest: unknown[]) =>
        path === WAREHOUSES && failing ? { data: undefined, response: { status: 503 } } : served(path, ...rest),
      );
      wrapper = await mountView();
      await openRestock();
      failing = false;

      const retry = page().get("[data-testid=change-dialog] [data-testid=restock-warehouses-error] button");
      (retry.element as HTMLElement).focus();
      await retry.trigger("click");
      await flushPromises();

      expect(document.activeElement).toBe(page().get("[data-testid=change-dialog] #restock-warehouse").element);
    });

    it("offers the restock of a return only when the API allows it and the return is not restocked, also as the only action", async () => {
      serve(returned());
      wrapper = await mountView();
      expect(label("restock-return-1")).toBe("Przyjmij towar na stan: zwrot 1");
      // The action is in the row of the return, so the card of the actions is not there for it alone.
      expect(wrapper.find("[data-testid=actions]").exists()).toBe(false);
      wrapper.unmount();

      serve(returned({ canRestockReturn: false }));
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=restock-return-1]").exists()).toBe(false);
      wrapper.unmount();

      serve(returned({ returns: [restockedReturn()] }));
      wrapper = await mountView();
      expect(wrapper.find("[data-testid=restock-return-1]").exists()).toBe(false);
    });

    it("lists the lines with their quantity, each field at 0, and puts the focus on the first", async () => {
      serve(returned());
      wrapper = await mountView();

      await openRestock();

      expect(page().get("[role=dialog] h2").text()).toBe("Przyjąć na stan towar zwrotu 1 zamówienia R-100001?");
      expect(dialog("change-submit").text()).toBe("Przyjmij na stan");
      expect(dialog("change-submit").classes().join(" ")).toContain("bg-interface");
      expect(quantities()).toHaveLength(2);
      const labels = page().findAll("[data-testid=change-dialog] [data-testid=restock-label]").map((label) => label.text());
      expect(labels).toEqual(["Buty szosowe Tarvik Asfalt 200 (czarne, 42)", "Bidon"]);
      const hints = page().findAll("[data-testid=change-dialog] [data-testid=restock-hint]").map((hint) => hint.text());
      expect(hints).toEqual(["z 2 zwróconych szt.", "z 1 zwróconych szt."]);
      expect(quantities().map((field) => (field.element as HTMLInputElement).value)).toEqual(["0", "0"]);
      expect(quantities()[0]!.attributes("max")).toBe("2");
      expect(quantities()[0]!.attributes("min")).toBe("0");
      expect(dialog("change-note").attributes("aria-describedby")).toBeUndefined();
      expect(document.activeElement).toBe(quantities()[0]!.element);
    });

    it("sends the version of the view, every line and the note, then shows what was restocked and the entry of the history", async () => {
      serve(returned());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: restocked(), response: { status: 200 } });

      await openRestock();
      await quantities()[0]!.setValue("1");
      await dialog("change-note").setValue("Jedna para zniszczona");
      await dialog("change-submit").trigger("click");
      await flushPromises();
      await new Promise((done) => setTimeout(done, 10));

      expect(mocks.post).toHaveBeenCalledWith(RETURN_RESTOCK, {
        params: { path: { orderId: "o-1" } },
        body: { returnId: "r-1", version: 4, warehouseId: "w-main", note: "Jedna para zniszczona", lines: [{ variantId: "v-1", quantity: 1 }, { variantId: "v-2", quantity: 0 }] },
      });
      expect(successToast).toHaveBeenCalledWith("Towar przyjęty na stan.");
      expect(page().find("[data-testid=change-dialog]").exists()).toBe(false);
      expect(wrapper.findAll("[data-testid=line-restocked]").map((line) => line.text())).toEqual(["Przyjęto na stan: 1 z 2", "Przyjęto na stan: 0 z 1"]);
      const entry = wrapper.get("[data-testid=history-restock]");
      expect(entry.get("[data-testid=history-restock-title]").text()).toBe("Przyjęto na stan towar zwrotu 1");
      expect(entry.get("[data-testid=history-at]").text()).toMatch(/^11\.11\.2026.*09:00:00$/);
      expect(entry.get("[data-testid=history-actor]").text()).toBe("anna");
      expect(entry.get("[data-testid=history-note]").text()).toBe("Jedna para zniszczona");
      expect(entry.findAll("[data-testid=history-restock-line]").map((line) => line.text())).toEqual(["Buty szosowe Tarvik Asfalt 200 (czarne, 42): 1 z 2", "Bidon: 0 z 1"]);
      // The button is gone with the group of operations, so the focus goes to the H1 of the order.
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("sends no note when it is blank", async () => {
      serve(returned());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: restocked(), response: { status: 200 } });

      await openRestock();
      await dialog("change-note").setValue("   ");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(mocks.post.mock.calls[0]![1].body.note).toBeNull();
    });

    it.each(["3", "-1", "1.5", ""])("refuses %j pieces at the field, without a request", async (value) => {
      serve(returned());
      wrapper = await mountView();

      await openRestock();
      await quantities()[0]!.setValue(value);
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).not.toHaveBeenCalled();
      const field = quantities()[0]!;
      expect(field.attributes("aria-invalid")).toBe("true");
      const error = page().get(`#${field.attributes("aria-describedby")!.split(" ")[1]}`);
      expect(error.text()).toBe("Wpisz liczbę sztuk od 0 do 2.");
      expect(document.activeElement).toBe(field.element);
    });

    it("reloads the order on a 409 and says why", async () => {
      serve(returned());
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: { status: 409 }, response: { status: 409 } });

      await openRestock();
      serve(restocked());
      await dialog("change-submit").trigger("click");
      await flushPromises();
      await new Promise((done) => setTimeout(done, 10));

      expect(detailReads()).toBe(2);
      expect(text("conflict")).toBe("Zamówienie zostało w międzyczasie zmienione – sprawdź jego stan.");
      expect(document.activeElement).toBe(wrapper.get("[data-testid=conflict]").element);
    });

    it("puts a 422 of the note at its field and another one in the window", async () => {
      serve(returned());
      wrapper = await mountView();
      mocks.post.mockResolvedValueOnce({
        data: undefined,
        error: { status: 422, detail: "Popraw dane.", violations: [{ propertyPath: "note", title: "Notatka może mieć najwyżej 500 znaków." }] },
        response: { status: 422 },
      });

      await openRestock();
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(dialog("change-note-error").text()).toBe("Notatka może mieć najwyżej 500 znaków.");
      expect(document.activeElement).toBe(dialog("change-note").element);

      mocks.post.mockResolvedValueOnce({
        data: undefined,
        error: { status: 422, detail: "Części produktów nie ma już w katalogu. Przy tych pozycjach wpisz 0." },
        response: { status: 422 },
      });
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(dialog("change-error").text()).toBe("Części produktów nie ma już w katalogu. Przy tych pozycjach wpisz 0.");
    });

    it("takes no typing in the fields of the pieces while the restock is on the way", async () => {
      serve(returned());
      wrapper = await mountView();
      mocks.post.mockReturnValue(new Promise(() => {}));

      await openRestock();
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(quantities().map((field) => field.attributes("readonly"))).toEqual(["", ""]);
      expect(dialog("change-submit").attributes("aria-disabled")).toBe("true");
    });
  });

  describe("the return of some pieces", () => {
    const RETURN_QUOTE = "/api/v1/admin/orders/{orderId}/return-quote";
    const shipped = (overrides: Partial<BackofficeOrder> = {}) =>
      order({ status: "shipped", version: 3, allowedTransitions: ["deliver", "return"], delivery: { methodName: "Kurier", gross: 1999 }, ...overrides });
    const quantities = () => page().findAll("[data-testid=change-dialog] [data-testid=return-quantity]");
    const settle = async (ms = 0) => {
      await flushPromises();
      await new Promise((done) => setTimeout(done, ms));
      await flushPromises();
    };
    // The refund the API quotes for the pieces sent: 199,99 a pair, 25,00 a bottle, 19,99 the delivery when all come back.
    function quoteOf(lines: { variantId: string; quantity: number }[]) {
      const [pairs, bottles] = [lines[0]!.quantity, lines[1]!.quantity];
      return pairs * 19999 + bottles * 2500 + (pairs === 2 && bottles === 1 ? 1999 : 0);
    }
    let returnAnswer: unknown;

    beforeEach(() => {
      returnAnswer = { data: order({ status: "returned", version: 4, allowedTransitions: [], returns: [returnOf({ refund: refundOf({ amount: 19999 }) })] }), response: { status: 200 } };
      mocks.post.mockImplementation(async (path: string, options: { body: { lines: { variantId: string; quantity: number }[] } }) =>
        path === RETURN_QUOTE ? { data: { amount: quoteOf(options.body.lines), currency: "PLN", dueAt: "2026-11-12T12:40:00+00:00", customerNotified: true }, response: { status: 200 } } : returnAnswer,
      );
    });

    async function openReturn() {
      await wrapper!.get("[data-testid=action-return]").trigger("click");
      await settle();
    }

    it("says under the refund when it is due, and the email and the invoice correction once, in the effects", async () => {
      serve(shipped({ transitionEffects: [{ transition: "return", refund: null, customerNotified: true, stockReleased: false, invoiceIssued: false, invoiceCorrected: true }] }));
      wrapper = await mountView();

      await openReturn();

      expect(dialog("return-quote-due").text()).toMatch(/^Termin zwrotu: /);
      expect(dialog("effect-invoice-correction").text()).toBe("Zostanie wystawiona korekta faktury");
      expect(page().get("[data-testid=change-dialog]").text().match(/Klient dostanie e-mail/g)).toHaveLength(1);
    });

    it("starts from every piece of every line, with the focus on the first, and shows the refund the API quotes", async () => {
      serve(shipped());
      wrapper = await mountView();

      await openReturn();

      expect(quantities().map((field) => (field.element as HTMLInputElement).value)).toEqual(["2", "1"]);
      expect(quantities()[0]!.attributes("max")).toBe("2");
      expect(page().findAll("[data-testid=change-dialog] [data-testid=return-label]").map((label) => label.text())).toEqual(["Buty szosowe Tarvik Asfalt 200 (czarne, 42)", "Bidon"]);
      expect(document.activeElement).toBe(quantities()[0]!.element);
      expect(mocks.post).toHaveBeenCalledWith(RETURN_QUOTE, { params: { path: { orderId: "o-1" } }, body: { lines: [{ variantId: "v-1", quantity: 2 }, { variantId: "v-2", quantity: 1 }] } });
      expect(dialog("return-quote").text().replace(/\s+/g, " ")).toContain("Kwota zwrotu: 444,97 zł");
      expect(dialog("return-quote").attributes("aria-live")).toBe("polite");
      expect(dialog("return-delivery-note").text()).toBe("Koszt dostawy wraca tylko przy zwrocie wszystkich sztuk.");
    });

    it.each([
      ["a free delivery", { methodName: "Kurier", gross: 0 }],
      ["no delivery", null],
    ] as const)("says nothing about the delivery for an order with %s", async (_, delivery) => {
      serve(shipped({ delivery }));
      wrapper = await mountView();

      await openReturn();

      expect(page().find("[data-testid=change-dialog] [data-testid=return-delivery-note]").exists()).toBe(false);
    });

    it("asks the API again once the staff member stops typing and shows only the answer for the pieces typed", async () => {
      serve(shipped());
      wrapper = await mountView();
      await openReturn();

      await quantities()[1]!.setValue("0");
      expect(dialog("return-quote").text()).toBe("Liczymy kwotę zwrotu…");
      await quantities()[0]!.setValue("1");
      await settle(350);

      const quotes = mocks.post.mock.calls.filter(([path]) => path === RETURN_QUOTE);
      expect(quotes).toHaveLength(2);
      expect(quotes[1]![1].body.lines).toEqual([{ variantId: "v-1", quantity: 1 }, { variantId: "v-2", quantity: 0 }]);
      expect(dialog("return-quote").text().replace(/\s+/g, " ")).toContain("Kwota zwrotu: 199,99 zł");
    });

    it("asks nothing for pieces out of range and says so at the field", async () => {
      serve(shipped());
      wrapper = await mountView();
      await openReturn();
      mocks.post.mockClear();

      await quantities()[0]!.setValue("3");
      await settle(350);

      expect(mocks.post).not.toHaveBeenCalled();
      expect(page().get("#return-quantity-0-error").text()).toBe("Wpisz liczbę sztuk od 0 do 2.");
      expect(dialog("return-quote").text()).toBe("Popraw liczby sztuk, a policzymy kwotę zwrotu.");
    });

    it("sends the pieces of every line with the note and tells the refund of the order the API answers with", async () => {
      serve(shipped());
      wrapper = await mountView();
      await openReturn();

      await quantities()[0]!.setValue("1");
      await quantities()[1]!.setValue("0");
      await dialog("change-note").setValue("Klient odesłał jedną parę");
      await dialog("change-submit").trigger("click");
      await settle(10);

      expect(mocks.post).toHaveBeenCalledWith(STATUS_CHANGES, {
        params: { path: { orderId: "o-1" } },
        body: { transition: "return", version: 3, note: "Klient odesłał jedną parę", trackingNumber: null, picking: null, lines: [{ variantId: "v-1", quantity: 1 }, { variantId: "v-2", quantity: 0 }] },
      });
      expect(successToast).toHaveBeenCalledWith("Status zamówienia zmieniony: Zwrócone. Kwota zwrotu: 199,99\u00a0zł.");
      expect(page().find("[data-testid=change-dialog]").exists()).toBe(false);
      // The question of the last typing is asked with the return, and its answer is dropped with the window.
      expect(mocks.post.mock.calls.filter(([path]) => path === RETURN_QUOTE)).toHaveLength(2);
      expect(page().find("[data-testid=change-dialog] [data-testid=return-quote]").exists()).toBe(false);
    });

    it("still quotes the pieces typed just before a return the API refused", async () => {
      serve(shipped());
      wrapper = await mountView();
      await openReturn();
      returnAnswer = { data: undefined, error: { violations: [{ propertyPath: "note", title: "Podaj notatkę." }] }, response: { status: 422 } };

      await quantities()[0]!.setValue("1");
      await dialog("change-submit").trigger("click");
      await settle(350);

      expect(dialog("change-note-error").text()).toBe("Podaj notatkę.");
      expect(dialog("return-quote").text().replace(/\s+/g, " ")).toContain("Kwota zwrotu: 224,99 zł");
    });

    it("still says to correct the pieces when a return is not sent for pieces out of range typed just before", async () => {
      serve(shipped());
      wrapper = await mountView();
      await openReturn();

      await quantities()[0]!.setValue("3");
      await dialog("change-submit").trigger("click");
      await settle(350);

      expect(page().get("#return-quantity-0-error").text()).toBe("Wpisz liczbę sztuk od 0 do 2.");
      expect(dialog("return-quote").text()).toBe("Popraw liczby sztuk, a policzymy kwotę zwrotu.");
    });

    it("puts a refusal of the API at a line at its field, with the focus there, and one of the list in the message", async () => {
      serve(shipped());
      wrapper = await mountView();
      await openReturn();
      returnAnswer = {
        data: undefined,
        error: { violations: [{ propertyPath: "lines[1].quantity", title: "Podaj liczbę sztuk od 0 do ilości z zamówienia." }, { propertyPath: "lines", title: "Zwróć co najmniej jedną sztukę." }] },
        response: { status: 422 },
      };

      await dialog("change-note").setValue("Zwrot");
      await dialog("change-submit").trigger("click");
      await settle(10);

      expect(page().get("#return-quantity-1-error").text()).toBe("Podaj liczbę sztuk od 0 do ilości z zamówienia.");
      expect(quantities()[1]!.attributes("aria-invalid")).toBe("true");
      expect(document.activeElement).toBe(quantities()[1]!.element);
      expect(dialog("change-error").text()).toBe("Zwróć co najmniej jedną sztukę.");
    });

    it("shows the returned pieces of each line of a returned order and asks for the restock only the pieces of the return", async () => {
      serve(
        shipped({
          status: "returned",
          allowedTransitions: [],
          lines: [
            { productId: "p-v-1", sku: null, image: null, variantId: "v-1", productName: "Buty", variantLabel: "", quantity: 2, unitGross: 19999, grossBeforeDiscount: 39998, discountGross: 0, lineGross: 39998, promotion: null, restockedQuantity: null, returnedQuantity: 1, returnableQuantity: 1 },
            { productId: "p-v-2", sku: null, image: null, variantId: "v-2", productName: "Bidon", variantLabel: "", quantity: 1, unitGross: 2500, grossBeforeDiscount: 2500, discountGross: 0, lineGross: 2500, promotion: null, restockedQuantity: null, returnedQuantity: 0, returnableQuantity: 1 },
          ],
          returns: [returnOf({ lines: [{ variantId: "v-1", quantity: 1, restockedQuantity: null }] })],
          canRestockReturn: true,
        }),
      );
      wrapper = await mountView();

      expect(wrapper.findAll("[data-testid=line-returned]").map((line) => line.text())).toEqual(["Zwrócono: 1 z 2", "Zwrócono: 0 z 1"]);

      await wrapper.get("[data-testid=restock-return-1]").trigger("click");
      await settle();
      const restock = page().findAll("[data-testid=change-dialog] [data-testid=restock-quantity]");
      expect(restock.map((field) => field.attributes("max"))).toEqual(["1"]);
      expect(page().findAll("[data-testid=change-dialog] [data-testid=restock-hint]").map((hint) => hint.text())).toEqual(["z 1 zwróconych szt."]);
    });

    it("asks only for the pieces that may still come back, with the most each takes", async () => {
      serve(
        shipped({
          lines: [
            { productId: "p-v-1", sku: null, image: null, variantId: "v-1", productName: "Buty", variantLabel: "", quantity: 2, unitGross: 19999, grossBeforeDiscount: 39998, discountGross: 0, lineGross: 39998, promotion: null, restockedQuantity: null, returnedQuantity: 1, returnableQuantity: 1 },
            { productId: "p-v-2", sku: null, image: null, variantId: "v-2", productName: "Bidon", variantLabel: "", quantity: 1, unitGross: 2500, grossBeforeDiscount: 2500, discountGross: 0, lineGross: 2500, promotion: null, restockedQuantity: null, returnedQuantity: 1, returnableQuantity: 0 },
          ],
        }),
      );
      wrapper = await mountView();

      await openReturn();

      expect(quantities().map((field) => (field.element as HTMLInputElement).value)).toEqual(["1"]);
      expect(quantities().map((field) => field.attributes("max"))).toEqual(["1"]);
      expect(page().findAll("[data-testid=change-dialog] [data-testid=return-hint]").map((hint) => hint.text())).toEqual(["z 1 szt. do zwrotu"]);
      expect(mocks.post).toHaveBeenCalledWith(RETURN_QUOTE, { params: { path: { orderId: "o-1" } }, body: { lines: [{ variantId: "v-1", quantity: 1 }] } });
    });
  });

  describe("the returns of an order", () => {
    const delivered = (overrides: Partial<BackofficeOrder> = {}) => order({ status: "delivered", version: 6, allowedTransitions: [], ...overrides });
    // The first return is refunded and waits for its goods, the second has its refund to do and its goods are on the stock.
    const two = () => [
      returnOf({ refund: refundOf({ amount: 19999, completedAt: "2026-11-12T08:00:00+00:00", completedByStaffId: "s2", completedByUsername: "celina" }) }),
      returnOf({
        returnId: "r-2",
        sequence: 2,
        lines: [{ variantId: "v-2", quantity: 1, restockedQuantity: 1 }],
        refund: refundOf({ amount: 2500, overdue: true }),
        restock: { restockedAt: "2026-11-13T08:00:00+00:00", staffId: "s3", staffUsername: "marek", note: null },
      }),
    ];

    it("lists the returns with their pieces, refunds and restocks, and the payment while a refund is to do", async () => {
      serve(delivered({ returns: two(), canCompleteRefund: true }));
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=order-returns] h2").text()).toBe("Zwroty");
      const items = wrapper.findAll("[data-testid=order-return]");
      expect(items.map((item) => item.get("[data-testid=order-return-title]").text())).toEqual(["Zwrot 1", "Zwrot 2"]);
      expect(items[0]!.findAll("[data-testid=order-return-line]").map((line) => line.text())).toEqual(["Buty szosowe Tarvik Asfalt 200 (czarne, 42): 2 szt.", "Bidon: 1 szt."]);
      expect(items[0]!.get("[data-testid=order-return-refund-state]").text()).toMatch(/^Wykonany\s*12\.11\.2026.*, celina$/);
      expect(items[0]!.get("[data-testid=order-return-restock]").text()).toBe("Czeka na przyjęcie");
      expect(items[1]!.get("[data-testid=order-return-refund-amount]").text().replace(/\s/g, " ")).toBe("25,00 zł");
      expect(items[1]!.get("[data-testid=order-return-refund-overdue]").text()).toBe("Po terminie");
      expect(items[1]!.get("[data-testid=order-return-refund-due]").text()).toMatch(/^\d\d\.\d\d\.\d{4}/);
      expect(items[1]!.get("[data-testid=order-return-restock]").text()).toMatch(/^Przyjęty na stan\s*13\.11\.2026.*, marek$/);
      expect(text("order-returns-payment-id")).toBe(PAYMENT_ID);
    });

    it("has no section of returns for an order without one", async () => {
      serve(order());
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=order-returns]").exists()).toBe(false);
    });

    it("has an action for each refund to do and each return to restock, and none for the ones done", async () => {
      serve(delivered({ returns: two(), canCompleteRefund: true, canRestockReturn: true }));
      wrapper = await mountView();

      expect(label("complete-return-refund-2")).toBe("Oznacz zwrot pieniędzy jako wykonany: zwrot 2");
      expect(wrapper.find("[data-testid=complete-return-refund-1]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=complete-refund]").exists()).toBe(false);
      expect(label("restock-return-1")).toBe("Przyjmij towar na stan: zwrot 1");
      expect(wrapper.find("[data-testid=restock-return-2]").exists()).toBe(false);
    });

    it("leads from a return to its request and to its correction, read once with the documents of „Faktury”", async () => {
      const correction = { invoiceId: "i-2", kind: "correction", correctionKind: "return", number: "KOR/1/12/2026", issuedAt: "2026-11-12T10:15:00+00:00", totalGross: -19999, currency: "PLN", ksefStatus: "accepted", correctedInvoiceId: "i-1", returnSequence: 1 } as const;
      invoicesAnswer = async () => ({ data: { items: [correction] }, response: { status: 200 } });
      const [first, second] = two();
      serve(delivered({ returns: [{ ...first!, requestId: "rq-1" }, second!] }));
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=order-return-request-1]").attributes("href")).toBe("/return-requests/rq-1");
      expect(label("order-return-correction-1")).toBe("Zobacz korektę KOR/1/12/2026: zwrot 1");
      expect(wrapper.get("[data-testid=order-return-correction-1]").attributes("href")).toBe("/invoices/i-2");
      expect(wrapper.find("[data-testid=order-return-request-2]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=order-return-correction-2]").exists()).toBe(false);
      expect(mocks.get.mock.calls.filter(([path]) => path === INVOICES)).toHaveLength(1);
      invoicesAnswer = async () => ({ data: { items: [] }, response: { status: 200 } });
    });

    it("has no refund or restock actions when the API does not allow them", async () => {
      serve(delivered({ returns: two(), canCompleteRefund: false, canRestockReturn: false }));
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=complete-return-refund-2]").exists()).toBe(false);
      expect(wrapper.find("[data-testid=restock-return-1]").exists()).toBe(false);
    });

    it("completes the refund of the return it names, with the title of that return", async () => {
      serve(delivered({ returns: two(), canCompleteRefund: true }));
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: delivered({ version: 7, returns: two().map((item) => ({ ...item, refund: { ...item.refund, completedAt: "2026-11-14T08:00:00+00:00" } })) }), response: { status: 200 } });

      await wrapper.get("[data-testid=complete-return-refund-2]").trigger("click");
      await flushPromises();
      expect(page().get("[role=dialog] h2").text()).toBe("Oznaczyć zwrot pieniędzy za zwrot 2 zamówienia R-100001 jako wykonany?");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(REFUND_COMPLETION, { params: { path: { orderId: "o-1" } }, body: { returnId: "r-2", version: 6, note: null } });
      expect(successToast).toHaveBeenCalledWith("Zwrot oznaczony jako wykonany.");
      expect(wrapper.find("[data-testid=complete-return-refund-2]").exists()).toBe(false);
    });

    it("restocks the return it names with only the pieces of that return", async () => {
      serve(delivered({ returns: [returnOf({ lines: [{ variantId: "v-1", quantity: 1, restockedQuantity: null }] }), returnOf({ returnId: "r-2", sequence: 2, lines: [{ variantId: "v-2", quantity: 1, restockedQuantity: null }] })], canRestockReturn: true }));
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: delivered({ version: 7 }), response: { status: 200 } });

      await wrapper.get("[data-testid=restock-return-2]").trigger("click");
      await flushPromises();
      expect(page().findAll("[data-testid=change-dialog] [data-testid=restock-label]").map((label) => label.text())).toEqual(["Bidon"]);
      await page().get("[data-testid=change-dialog] [data-testid=restock-quantity]").setValue("1");
      await dialog("change-submit").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(RETURN_RESTOCK, {
        params: { path: { orderId: "o-1" } },
        body: { returnId: "r-2", version: 6, warehouseId: "w-main", note: null, lines: [{ variantId: "v-2", quantity: 1 }] },
      });
    });
  });

  describe("the requests of the customer", () => {
    const request = (overrides: Partial<BackofficeOrder["returnRequests"][number]> = {}): BackofficeOrder["returnRequests"][number] => ({
      id: "q-1",
      number: "R-100001/1",
      kind: "withdrawal",
      reason: null,
      status: "submitted",
      submittedAt: "2026-11-12T10:00:00+00:00",
      lines: [{ variantId: "v-1", quantity: 1 }],
      ...overrides,
    });

    it("lists them with the number as a link to the card, the kind, the reason and the status, in the section „Zgłoszenia”", async () => {
      serve(order({ returnRequests: [request(), request({ id: "q-2", number: "R-100001/2", kind: "complaint", reason: "defective", status: "rejected" })] }));
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=order-return-requests] h2").text()).toBe("Zgłoszenia");
      const items = wrapper.findAll("[data-testid=order-return-request]");
      expect(items.map((item) => item.get("[data-testid=order-return-request-link]").text())).toEqual(["R-100001/1", "R-100001/2"]);
      expect(items.map((item) => item.get("[data-testid=order-return-request-link]").attributes("href"))).toEqual(["/return-requests/q-1", "/return-requests/q-2"]);
      expect(items[0]!.text()).toContain("Zwrot");
      expect(items[1]!.text()).toContain("Reklamacja, Produkt wadliwy");
      expect(items.map((item) => item.get("[data-testid=order-return-request-status]").text())).toEqual(["Zgłoszone", "Odrzucone"]);
    });

    it("has no section „Zgłoszenia” for an order without requests", async () => {
      serve(order());
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=order-return-requests]").exists()).toBe(false);
    });
  });

  describe("the states of the screen", () => {
    it("says the order was not found, with the H1 „Nie znaleziono zamówienia” and a link to the list", async () => {
      serve(404);
      wrapper = await mountView("nie-ma");

      expect(wrapper.get("h1").text()).toBe("Nie znaleziono zamówienia");
      expect(text("not-found")).toContain("Nie znaleźliśmy zamówienia.");
      expect(wrapper.get("[data-testid=to-list]").attributes("href")).toBe("/orders");
      expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
    });

    it("shows another read error with a retry, and puts the focus on the H1 when the retry works", async () => {
      serve(500);
      wrapper = await mountView();
      expect(text("order-error")).toContain("Nie udało się pobrać zamówienia (HTTP 500).");

      serve(order());
      (wrapper.get("[data-testid=retry]").element as HTMLElement).focus();
      await wrapper.get("[data-testid=retry]").trigger("click");
      await flushPromises();

      expect(wrapper.find("[data-testid=order-error]").exists()).toBe(false);
      expect(wrapper.get("h1").text()).toBe("Zamówienie R-100001");
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("keeps the focus on the retry button when the retry fails again", async () => {
      serve(500);
      wrapper = await mountView();

      (wrapper.get("[data-testid=retry]").element as HTMLElement).focus();
      await wrapper.get("[data-testid=retry]").trigger("click");
      await flushPromises();

      expect(document.activeElement).toBe(wrapper.get("[data-testid=retry]").element);
    });

    it("tells a role without access that it has none, without a retry", async () => {
      serve(403);
      wrapper = await mountView();

      expect(text("order-error")).toBe("Nie masz dostępu do zamówień.");
      expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
    });

    it("shows a skeleton while the order loads", async () => {
      mocks.get.mockReturnValue(new Promise(() => {}));
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=order-loading]").exists()).toBe(true);
      expect(wrapper.get("h1").text()).toBe("Zamówienie");
    });
  });

  describe("internal notes", () => {
    const NOTES = "/api/v1/admin/orders/{orderId}/notes";
    const note = { type: "note" as const, noteId: "n-1", text: "Klient dzwonił.\nProsi o dostawę po 16.", occurredAt: "2026-11-05T13:00:00+00:00", staffId: "s1", staffUsername: "ewa" };

    it("shows the notes of the timeline and adds one with the form under it", async () => {
      serve(order());
      wrapper = await mountView();
      const saved = order({ timeline: [...order().timeline, note] });
      mocks.post.mockResolvedValue({ data: saved, response: { status: 201 } });

      await wrapper.get("[data-testid=order-note-input]").setValue(note.text);
      await wrapper.get("[data-testid=order-note-form]").trigger("submit");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(NOTES, { params: { path: { orderId: "o-1" } }, body: { text: note.text } });
      expect(wrapper.get("[data-testid=timeline-note-text]").element.textContent).toBe(note.text);
      expect(wrapper.get("[data-testid=order-note-status]").text()).toBe("Notatka dodana.");
      expect((wrapper.get("[data-testid=order-note-input]").element as HTMLTextAreaElement).value).toBe("");
    });

    it("asks before leaving the page with a draft of a note", async () => {
      serve(order());
      wrapper = await mountView();

      await wrapper.get("[data-testid=order-note-input]").setValue("Szkic");
      void wrapper.router.push("/orders");
      await flushPromises();

      expect(page().text()).toContain("Masz niezapisane zmiany");
      expect(wrapper.router.currentRoute.value.path).toBe("/orders/o-1");
    });
  });
});


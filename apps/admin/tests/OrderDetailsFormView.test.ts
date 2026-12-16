import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { type Mock, afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter, RouterView } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { useAuthStore } from "@/stores/auth";
import OrderDetailsFormView from "@/views/OrderDetailsFormView.vue";
import { staffWith } from "./staffAccess";

type BackofficeOrder = components["schemas"]["BackofficeOrder"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, PUT: mocks.put }) }));

const PREFIX = "tag:piotrp321.github.io,2026:shop/problems/";
const POINT = { code: "KRA001", name: "Punkt Kraków Rynek", street: "Rynek Główny 1", postalCode: "31-042", city: "Kraków", openingHours: "pn–pt 8–20" };
const OTHER = { id: "0192f0c4-7c1a-7c4e-9a6e-0000000000b2", code: "KRA002", name: "Punkt Kraków Dworzec", street: "Pawia 5", postalCode: "31-154", city: "Kraków", openingHours: "pn–nd 6–22" };

function order(overrides: Partial<BackofficeOrder> = {}): BackofficeOrder {
  return {
    orderId: "o-1",
    customerId: null,
    number: "R-100001",
    status: "paid",
    version: 2,
    email: "jan@example.com",
    fullName: "Jan Kowalski",
    phone: "+48600100200",
    shippingAddress: { street: "Długa 1", postalCode: "00-950", city: "Warszawa", country: "PL" },
    pickupPoint: null,
    billingDetails: null,
    lines: [],
    discount: null,
    cartPromotion: null,
    freeDelivery: null,
    delivery: null,
    totals: { net: 0, vat: 0, gross: 0, currency: "PLN" },
    placedAt: "2026-11-05T12:30:00+00:00",
    paymentDeadline: "2026-11-05T13:00:00+00:00",
    paidAt: "2026-11-05T12:40:00+00:00",
    paymentId: null,
    shippedAt: null,
    deliveredAt: null,
    cancelledAt: null,
    cancellationReason: null,
    returnedAt: null,
    history: [],
    refund: null,
    shipment: null,
    allowedTransitions: [],
    paymentState: "paid",
    transitionEffects: [],
    canCompleteRefund: false,
    canChangeTrackingNumber: false,
    returns: [],
    returnRequests: [],
    canRestockReturn: false,
    canEditDetails: true,
    emailChangeable: true,
    timeline: [],
    ...overrides,
  };
}

function serve(data: BackofficeOrder) {
  mocks.get.mockImplementation(async (path: string) =>
    path === "/api/v1/admin/pickup-points" ? { data: { items: [OTHER] }, response: { status: 200 } } : { data, response: { status: 200 } },
  );
}

function refusal(status: number, error: object) {
  return { data: undefined, error: { status, ...error }, response: { status } };
}

async function mountForm() {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(["admin"]);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/orders/:orderId/edit", name: "order-details-edit", component: OrderDetailsFormView },
    ],
  });
  await router.push("/orders/o-1/edit");
  const wrapper = mount({ components: { RouterView }, template: "<RouterView />" }, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return { wrapper, router };
}

describe("OrderDetailsFormView", () => {
  let mounted: Awaited<ReturnType<typeof mountForm>> | undefined;
  let successToast: Mock<typeof toast.success>;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.put.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => "id") as unknown as Mock<typeof toast.success>;
  });

  afterEach(() => {
    mounted?.wrapper.unmount();
    mounted = undefined;
    vi.restoreAllMocks();
  });

  it("shows the details of a courier order, offers no save without a change and saves a change with the version, then goes back to the order", async () => {
    serve(order());
    mounted = await mountForm();
    const { wrapper, router } = mounted;

    expect(wrapper.get<HTMLInputElement>("[data-testid=email-input]").element.value).toBe("jan@example.com");
    expect(wrapper.get<HTMLInputElement>("[data-testid=city-input]").element.value).toBe("Warszawa");
    expect(wrapper.find("[data-testid=pickup-point]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=save]").exists()).toBe(false);

    await wrapper.get("[data-testid=city-input]").setValue("Kraków");
    await wrapper.get("[data-testid=billing-company]").trigger("click");
    await wrapper.get("[data-testid=billingName-input]").setValue("Firma Żółw");
    await wrapper.get("[data-testid=billingNip-input]").setValue("526-025-02-74");
    mocks.put.mockResolvedValue({ data: order({ version: 3 }), response: { status: 200 } });
    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/orders/{orderId}/details", {
      params: { path: { orderId: "o-1" } },
      body: {
        version: 2,
        email: "jan@example.com",
        fullName: "Jan Kowalski",
        phone: "+48600100200",
        street: "Długa 1",
        postalCode: "00-950",
        city: "Kraków",
        pickupPointId: null,
        billingDetails: { type: "company", name: "Firma Żółw", nip: "526-025-02-74", street: "", postalCode: "", city: "" },
      },
    });
    expect(successToast).toHaveBeenCalledWith("Zapisano dane zamówienia.");
    expect(router.currentRoute.value.name).toBe("order-detail");
  });

  it("puts the violations of the API at their fields and keeps the draft", async () => {
    serve(order());
    mounted = await mountForm();
    const { wrapper } = mounted;
    await wrapper.get("[data-testid=billing-person]").trigger("click");
    await wrapper.get("[data-testid=billingName-input]").setValue("Jan");
    mocks.put.mockResolvedValue(refusal(422, { violations: [{ propertyPath: "billingDetails.city", title: "Miejscowość jest wymagana." }] }));

    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=billingCity-error]").text()).toBe("Miejscowość jest wymagana.");
    expect(wrapper.get<HTMLInputElement>("[data-testid=billingName-input]").element.value).toBe("Jan");
  });

  it("shows the message of a 409 of an order that can no longer change with the way back to it, and a 409 of another version offers the order of the server", async () => {
    serve(order());
    mounted = await mountForm();
    const { wrapper } = mounted;
    await wrapper.get("[data-testid=email-input]").setValue("anna@example.com");
    const detail = "Dane można zmienić tylko w zamówieniu nowym albo opłaconym, przed wysyłką.";
    mocks.put.mockResolvedValueOnce(refusal(409, { type: `${PREFIX}order-details-not-changeable`, title: "Conflict", detail }));

    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=form-error]").text()).toContain(detail);
    expect(wrapper.get("[data-testid=form-error] a").text()).toBe("Wróć do zamówienia");
    expect(wrapper.get<HTMLInputElement>("[data-testid=email-input]").element.value).toBe("anna@example.com");

    mocks.put.mockResolvedValueOnce(refusal(409, { type: "about:blank", title: "Conflict", detail: "Zamówienie zostało w międzyczasie zmienione." }));
    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=form-error]").text()).toBe("Zamówienie zostało w międzyczasie zmienione. Twoje zmiany zostają w formularzu.");
    expect(wrapper.find("[data-testid=form-error] a").exists()).toBe(false);
    expect(wrapper.text()).toContain("Odrzuć moje zmiany i pokaż stan z serwera");
  });

  it("changes the point of an order to a pickup point through the search and offers no invoice without details", async () => {
    serve(order({ shippingAddress: null, pickupPoint: POINT, billingDetails: { type: "person", name: "Jan Kowalski", nip: null, street: "Polna 2", postalCode: "31-000", city: "Kraków", country: "PL" } }));
    mounted = await mountForm();
    const { wrapper } = mounted;

    expect(wrapper.find("[data-testid=street-input]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=billing-none]").exists()).toBe(false);
    expect(wrapper.get("[data-testid=pickup-point]").text()).toBe("Punkt Kraków Rynek (KRA001), Rynek Główny 1, 31-042 Kraków");

    await wrapper.get("[data-testid=pickup-query]").setValue("Kra");
    await wrapper.get("[data-testid=pickup-search]").trigger("submit");
    await flushPromises();
    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/pickup-points", { params: { query: { query: "Kra" } } });
    await wrapper.get("[data-testid=pickup-result] button").trigger("click");
    await flushPromises();
    expect(wrapper.get("[data-testid=pickup-point]").text()).toBe("Punkt Kraków Dworzec (KRA002), Pawia 5, 31-154 Kraków");

    mocks.put.mockResolvedValue({ data: order({ version: 3 }), response: { status: 200 } });
    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    const call = mocks.put.mock.calls[0] as [string, { body: Record<string, unknown> }];
    expect(call[1].body).toMatchObject({ street: null, postalCode: null, city: null, pickupPointId: OTHER.id });
  });

  it("says the details can no longer change when the API does not allow it", async () => {
    serve(order({ status: "shipped", canEditDetails: false }));
    mounted = await mountForm();

    expect(mounted.wrapper.get("[data-testid=not-editable]").text()).toContain("przed wysyłką");
    expect(mounted.wrapper.get("[data-testid=not-editable] a").attributes("href")).toBe("/orders/o-1");
    expect(mounted.wrapper.get("fieldset").attributes("disabled")).toBeDefined();
  });

  it("locks the e-mail of a guest order before its payment and keeps the other fields editable", async () => {
    serve(order({ status: "new", emailChangeable: false }));
    mounted = await mountForm();

    const email = mounted.wrapper.get<HTMLInputElement>("[data-testid=email-input]");
    expect(email.element.disabled).toBe(true);
    expect(email.attributes("aria-describedby")).toContain(mounted.wrapper.get("[data-testid=email-locked-hint]").element.parentElement?.id);
    expect(mounted.wrapper.get<HTMLInputElement>("[data-testid=fullName-input]").element.disabled).toBe(false);
  });
});

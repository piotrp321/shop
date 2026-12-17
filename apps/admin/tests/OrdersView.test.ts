import { flushPromises, mount } from "@vue/test-utils";
import { staffCan, staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { Select } from "@/components/ui/select";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import OrdersView from "@/views/OrdersView.vue";
import type { WithOptionalTotal } from "./listPage";

type OrderList = WithOptionalTotal<components["schemas"]["BackofficeOrderList"]>;
type OrderListItem = components["schemas"]["BackofficeOrderListItem"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

function order(number: string, overrides: Partial<OrderListItem> = {}): OrderListItem {
  return {
    orderId: `id-${number}`,
    number,
    placedAt: "2026-11-05T12:30:00+00:00",
    status: "paid",
    email: "anna.nowak@example.com",
    fullName: "Anna Nowak",
    totalGross: 39998,
    currency: "PLN",
    itemCount: 3,
    refund: null,
    paymentState: "paid",
    deliveryMethodName: "Kurier standardowy",
    pickup: false,
    ...overrides,
  };
}

const ORDERS = "/api/v1/admin/orders";
const QUEUES = "/api/v1/admin/orders/queues";
const DELIVERY_METHODS = "/api/v1/admin/delivery-methods";
const COUNT = { value: 4, capped: false };
const ALL_QUEUES = { paidToShip: COUNT, awaitingPayment: { value: 1000, capped: true }, pendingRefunds: COUNT, overdueRefunds: COUNT, returnRequests: COUNT, limit: 1000 };
const METHODS = { items: [{ id: "0192f0c4-aaaa-7000-8000-000000000001", name: "Kurier standardowy", active: true }, { id: "0192f0c4-aaaa-7000-8000-000000000002", name: "Paczkomat", active: false }] };

// What the cards and the filter of the delivery get; a test changes it to make them fail or to take a count away.
let queuesAnswer: () => Promise<unknown>;
let deliveryAnswer: () => Promise<unknown>;

function serve(pages: Record<string, OrderList> | OrderList | number) {
  mocks.get.mockImplementation(async (path: string, options?: { params?: { query?: { after?: string } } }) => {
    if (path === QUEUES) {
      return queuesAnswer();
    }
    if (path === DELIVERY_METHODS) {
      return deliveryAnswer();
    }
    if (typeof pages === "number") {
      return { data: undefined, response: { status: pages } };
    }
    const byCursor: Record<string, OrderList> = Array.isArray((pages as OrderList).items) ? { "": pages as OrderList } : (pages as Record<string, OrderList>);
    return { data: byCursor[options?.params?.query?.after ?? ""], response: { status: 200 } };
  });
}

function queries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.filter(([path]) => path === ORDERS).map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

/**
 * The screen is as wide as the real one when `wide` (a table from 640 px), a phone otherwise (cards); `resize` changes
 * the width and reports it to the listeners of the media query, as a browser does.
 */
function screen(wide: boolean) {
  let isWide = wide;
  const listeners = new Set<(event: { matches: boolean }) => void>();
  vi.stubGlobal("matchMedia", (query: string) => ({
    get matches() {
      return isWide && query === "(min-width: 640px)";
    },
    media: query,
    addEventListener: (_type: string, listener: (event: { matches: boolean }) => void) => listeners.add(listener),
    removeEventListener: (_type: string, listener: (event: { matches: boolean }) => void) => listeners.delete(listener),
    addListener: (listener: (event: { matches: boolean }) => void) => listeners.add(listener),
    removeListener: (listener: (event: { matches: boolean }) => void) => listeners.delete(listener),
  }));
  return {
    resize(nowWide: boolean) {
      isWide = nowWide;
      for (const listener of listeners) {
        listener({ matches: nowWide });
      }
    },
  };
}

async function mountView(path = "/orders", roles: string[] | StaffMe = ["admin"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/return-requests", name: "return-requests", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = Array.isArray(roles) ? staffWith(roles) : roles;
  const wrapper = mount(OrdersView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("OrdersView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
    queuesAnswer = async () => ({ data: ALL_QUEUES, response: { status: 200 } });
    deliveryAnswer = async () => ({ data: METHODS, response: { status: 200 } });
    mocks.post.mockReset();
    mocks.post.mockResolvedValue({ data: { id: "e-1", status: "pending" }, response: { status: 202 } });
    screen(true);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
  });

  const statusSelect = () => wrapper!.findAllComponents(Select)[0]!;
  // The selects in the order of the toolbar: status, payment, delivery, the days, the sort and the page size.
  const paymentSelect = () => wrapper!.findAllComponents(Select)[1]!;
  const deliverySelect = () => wrapper!.findAllComponents(Select)[2]!;
  const sortSelect = () => wrapper!.findAllComponents(Select)[4]!;
  const pager = (testid: string) => wrapper!.get(`[data-testid=${testid}]`);

  it("has the H1 „Zamówienia” and the crumbs „Pulpit › Zamówienia”", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Zamówienia");
    const crumbs = wrapper.get("nav[aria-label=Okruszki]");
    expect(crumbs.text()).toMatch(/^Pulpit.*Zamówienia$/);
    expect(crumbs.get("[aria-current=page]").text()).toBe("Zamówienia");
  });

  it("has the H1 „Zwroty pieniędzy” and the crumbs „Pulpit › Zamówienia › Zwroty pieniędzy” for the refunds, with a link back to the list", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView("/orders?refund=pending");

    expect(wrapper.get("h1").text()).toBe("Zwroty pieniędzy");
    const crumbs = wrapper.get("nav[aria-label=Okruszki]");
    expect(crumbs.text()).toMatch(/^Pulpit.*Zamówienia.*Zwroty pieniędzy$/);
    expect(crumbs.get("[aria-current=page]").text()).toBe("Zwroty pieniędzy");
    expect(crumbs.get("a[href='/orders']").text()).toBe("Zamówienia");
  });

  it("shows the number as a link to the detail, the customer with the email, the count of items, the status and the amount", async () => {
    serve({ items: [order("R-100001", { status: "shipped" })], nextCursor: null });
    wrapper = await mountView();

    const row = wrapper.get("[data-testid=order-row]");
    expect(row.get("[data-testid=number]").text()).toBe("R-100001");
    expect(row.get("[data-testid=number]").attributes("href")).toBe("/orders/id-R-100001");
    expect(row.get("[data-testid=number]").classes()).toContain("whitespace-nowrap");
    // The date column of the pattern: the day, and the time under it in `small`.
    expect(row.get("[data-testid=placed-at] span").text()).toBe("05.11.2026");
    expect(row.get("[data-testid=placed-at] small").text()).toBe("13:30");
    expect(row.get("[data-testid=full-name]").text()).toBe("Anna Nowak");
    const email = row.get("[data-testid=email]");
    expect(email.text()).toBe("anna.nowak@example.com");
    expect(email.attributes("title")).toBe("anna.nowak@example.com");
    expect(email.classes()).toContain("truncate");
    expect(row.get("[data-testid=items]").text()).toBe("3");
    expect(row.get("[data-testid=status]").text()).toBe("Wysłane");
    expect(row.get("[data-testid=status]").classes().join(" ")).toContain("text-status-success");
    expect(row.get("[data-testid=total]").text().replace(/\s/g, " ")).toBe("399,98 zł");
    expect(row.find("[data-testid=refund-due]").exists()).toBe(false);
  });

  it("names the customer of an order whose data the retention removed „Dane usunięte” with „—” for the e-mail, in the table and in the cards", async () => {
    for (const wide of [true, false]) {
      screen(wide);
      serve({ items: [order("R-100001", { email: "", fullName: "" })], nextCursor: null });
      wrapper = await mountView();

      const row = wrapper.get("[data-testid=order-row]");
      expect(row.get("[data-testid=full-name]").text()).toBe("Dane usunięte");
      expect(row.get("[data-testid=email]").text()).toBe("—");
      wrapper.unmount();
      wrapper = undefined;
    }
  });

  it("has the columns of Paces, Akcje with „Zobacz” last, and the date and the items as lines of the cell Numer below 1024 px", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.findAll("th[scope=col]").map((header) => header.text())).toEqual(["Numer", "Data", "Klient", "Pozycje", "Kwota", "Płatność", "Status", "Dostawa", "Akcje"]);
    const row = wrapper.get("[data-testid=order-row]");
    const view = row.get<HTMLAnchorElement>("[data-testid=action-view]");
    expect(view.attributes("aria-label")).toBe("Zobacz: R-100001");
    expect(view.attributes("href")).toBe("/orders/id-R-100001");
    expect(row.get("[data-testid=line-placedAt]").text()).toBe("Data: 05.11.2026, 13:30:00");
    expect(row.get("[data-testid=line-items]").text()).toBe("Pozycje: 3");
    expect(row.get("td").text()).toContain("Data: 05.11.2026, 13:30:00");
  });

  it("shows the refunds of money as their own queue: the order with the day it was placed, the customer, the amount and the due date, with „Po terminie” for an overdue one", async () => {
    serve({
      items: [
        order("R-1", { status: "cancelled", refund: { amount: 39998, dueAt: "2026-11-01T12:30:00+00:00", overdue: true } }),
        order("R-2", { status: "returned", refund: { amount: 1000, dueAt: "2026-11-19T12:30:00+00:00", overdue: false } }),
      ],
      nextCursor: null,
    });
    wrapper = await mountView("/orders?refund=pending");

    expect(wrapper.findAll("th[scope=col]").map((header) => header.text())).toEqual(["Zamówienie", "Klient", "Kwota zwrotu", "Termin zwrotu", "Status", "Akcje"]);
    expect(wrapper.get("h1").text()).toBe("Zwroty pieniędzy");
    expect(wrapper.get("[data-testid=refunds-description]").text()).toContain("14 dni od zwrotu albo anulowania");
    const rows = wrapper.findAll("[data-testid=order-row]");
    expect(rows[0]!.get("[data-testid=placed-at]").text()).not.toBe("");
    expect(rows[0]!.get("[data-testid=refund-amount]").text().replace(/\s/g, " ")).toBe("399,98 zł");
    expect(rows[0]!.get("[data-testid=refund-due] span").text()).toBe("01.11.2026");
    expect(rows[0]!.get("[data-testid=refund-due] small").text()).toBe("13:30");
    expect(rows[0]!.get("[data-testid=refund-overdue]").text()).toBe("Po terminie");
    expect(rows[1]!.find("[data-testid=refund-overdue]").exists()).toBe(false);
  });

  describe("the sort", () => {
    const sortTrigger = () => wrapper!.get<HTMLButtonElement>("[data-testid=sort]");
    const head = (title: string) => wrapper!.findAll("th").find((th) => th.text() === title)!;

    it("has a Select „Sortuj” with a visible label that shows the newest first and offers every order of the API", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      expect(sortTrigger().element.labels?.[0]?.textContent?.trim()).toBe("Sortuj");
      expect(sortTrigger().text()).toBe("Sortuj: Najnowsze");
      sortTrigger().element.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, ctrlKey: false }));
      await flushPromises();
      expect([...document.body.querySelectorAll("[role=option]")].map((option) => option.textContent?.trim()).slice(-4)).toEqual([
        "Najnowsze",
        "Najstarsze",
        "Najwyższa kwota",
        "Najniższa kwota",
      ]);
    });

    it("sets the sort in the address with one request from the first page, and marks the sorted column with aria-sort", async () => {
      serve({ "": { items: [order("R-100002")], nextCursor: "c1" }, c1: { items: [order("R-100001")], nextCursor: null } });
      wrapper = await mountView();
      expect(head("Data").attributes("aria-sort")).toBe("descending");
      await pager("next-page").trigger("click");
      await flushPromises();
      expect(pager("page-number").text()).toBe("Strona 2");

      sortSelect().vm.$emit("update:modelValue", "-total");
      await flushPromises();

      expect(queries().at(-1)).toEqual({ sort: "-total" });
      expect(queries().filter((query) => query.sort === "-total")).toHaveLength(1);
      expect(pager("page-number").text()).toBe("Strona 1");
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?sort=-total");
      expect(sortTrigger().text()).toBe("Sortuj: Najwyższa kwota");
      expect(head("Kwota").attributes("aria-sort")).toBe("descending");
      expect(head("Data").attributes("aria-sort")).toBeUndefined();

      sortSelect().vm.$emit("update:modelValue", "placedAt");
      await flushPromises();
      expect(head("Data").attributes("aria-sort")).toBe("ascending");
      expect(head("Kwota").attributes("aria-sort")).toBeUndefined();
    });

    it("applies a sort that the address brings from outside with one request", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();
      mocks.get.mockClear();

      await wrapper.router.push("/orders?sort=total");
      await flushPromises();

      expect(queries()).toEqual([{ sort: "total" }]);
      expect(sortTrigger().text()).toBe("Sortuj: Najniższa kwota");
      expect(head("Kwota").attributes("aria-sort")).toBe("ascending");
    });

    it("disables every sort for the refunds to do, says why, and shows the order of the due date", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView("/orders?refund=pending");

      expect(sortTrigger().text()).toBe("Sortuj: Termin zwrotu");
      expect(wrapper.get("[data-testid=sort-hint]").text()).toBe("Zwroty pieniędzy są w kolejności terminu zwrotu.");
      sortTrigger().element.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, ctrlKey: false }));
      await flushPromises();
      const options = [...document.body.querySelectorAll<HTMLElement>("[role=option]")].slice(-4);
      expect(options.map((option) => option.getAttribute("aria-disabled"))).toEqual(["true", "true", "true", "true"]);
      // The order of the due date is the one sort of the list, so its header says so and no other does.
      const sorted = wrapper.findAll("th[aria-sort]");
      expect(sorted.map((th) => th.text())).toEqual(["Termin zwrotu"]);
      expect(sorted[0]!.attributes("aria-sort")).toBe("ascending");
    });

    it("disables the amount while a search is applied and says why", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView("/orders?q=R-100001");

      expect(wrapper.get("[data-testid=sort-hint]").text()).toBe("Kwoty nie da się sortować przy wyszukiwaniu.");
      sortTrigger().element.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, ctrlKey: false }));
      await flushPromises();
      const options = [...document.body.querySelectorAll<HTMLElement>("[role=option]")].slice(-4);
      expect(options.map((option) => option.getAttribute("aria-disabled") === "true")).toEqual([false, false, true, true]);
    });

    it("returns to the first page with the newest first when the filters are cleared", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView("/orders?sort=total&status=paid");

      await wrapper.get("[data-testid=clear-filters]").trigger("click");
      await flushPromises();

      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders");
      expect(queries().at(-1)).toEqual({});
      expect(sortTrigger().text()).toBe("Sortuj: Najnowsze");
    });
  });

  describe("below 640 px", () => {
    beforeEach(() => screen(false));

    it("offers the same sort as the table, which sets the address and asks once", async () => {
      serve({ items: [order("R-100002"), order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      const trigger = wrapper.get<HTMLButtonElement>("[data-testid=sort]");
      expect(trigger.element.labels?.[0]?.textContent?.trim()).toBe("Sortuj");
      expect(trigger.text()).toBe("Sortuj: Najnowsze");
      expect(wrapper.find("table").exists()).toBe(false);

      wrapper.findAllComponents(Select)[4]!.vm.$emit("update:modelValue", "total");
      await flushPromises();

      expect(queries().at(-1)).toEqual({ sort: "total" });
      expect(queries().filter((query) => query.sort === "total")).toHaveLength(1);
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?sort=total");
      expect(wrapper.get("[data-testid=sort]").text()).toBe("Sortuj: Najniższa kwota");
      expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(2);
    });

    it("applies a sort of the address from outside with one request", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();
      mocks.get.mockClear();

      await wrapper.router.push("/orders?sort=-total");
      await flushPromises();

      expect(queries()).toEqual([{ sort: "-total" }]);
      expect(wrapper.get("[data-testid=sort]").text()).toBe("Sortuj: Najwyższa kwota");
    });

    it("lists the orders as cards of a list named „Zamówienia”, with no table, and one row per order", async () => {
      serve({ items: [order("R-100002", { status: "new" }), order("R-100001", { status: "shipped" })], nextCursor: null });
      wrapper = await mountView();

      expect(wrapper.find("table").exists()).toBe(false);
      expect(wrapper.find("ul[aria-label=Zamówienia]").exists()).toBe(true);
      const cards = wrapper.findAll("[data-testid=order-row]");
      expect(cards).toHaveLength(2);
      expect(cards.every((card) => card.element.tagName === "LI")).toBe(true);
      const first = cards[0]!;
      expect(first.get("[data-testid=number]").text()).toBe("R-100002");
      expect(first.get("[data-testid=number]").attributes("href")).toBe("/orders/id-R-100002");
      expect(first.get("[data-testid=status]").text()).toBe("Czeka na płatność");
      expect(first.get("[data-testid=total]").text().replace(/\s/g, " ")).toBe("399,98 zł");
      expect(first.get("[data-testid=full-name]").text()).toBe("Anna Nowak");
      expect(first.get("[data-testid=email]").text()).toBe("anna.nowak@example.com");
      expect(first.get("[data-testid=placed-at]").text()).toBe("05.11.2026, 13:30:00");
    });

    it("shows the amount and the due date of the refund on the card of a refund", async () => {
      serve({ items: [order("R-1", { status: "cancelled", refund: { amount: 39998, dueAt: "2026-11-01T12:30:00+00:00", overdue: true } })], nextCursor: null });
      wrapper = await mountView("/orders?refund=pending");

      const card = wrapper.get("[data-testid=order-row]");
      expect(card.get("[data-testid=refund-amount]").text().replace(/\s/g, " ")).toBe("399,98 zł");
      expect(card.get("[data-testid=refund-due]").text()).toBe("01.11.2026, 13:30:00");
      expect(card.get("[data-testid=refund-overdue]").text()).toBe("Po terminie");
    });

    it("shows the count of items on the card, as the table does", async () => {
      serve({ items: [order("R-100001", { itemCount: 3 })], nextCursor: null });
      wrapper = await mountView();

      const card = wrapper.get("[data-testid=order-row]");
      expect(card.get("[data-testid=items]").text()).toBe("3");
      expect(card.text()).toContain("Pozycje: 3");
    });

    it("shows no refund on the card outside the refunds to do, as the table has no refund columns there", async () => {
      serve({ items: [order("R-1", { status: "cancelled", refund: { amount: 39998, dueAt: "2026-11-01T12:30:00+00:00", overdue: true } })], nextCursor: null });
      wrapper = await mountView();

      const card = wrapper.get("[data-testid=order-row]");
      expect(card.find("[data-testid=refund-amount]").exists()).toBe(false);
      expect(card.find("[data-testid=refund-due]").exists()).toBe(false);
      expect(card.find("[data-testid=refund-overdue]").exists()).toBe(false);
    });

    it("keeps the states of the list: the error with a retry, and the empty state", async () => {
      serve(500);
      wrapper = await mountView();
      expect(wrapper.get("[data-testid=orders-error]").text()).toContain("Nie udało się pobrać zamówień (HTTP 500).");
      expect(wrapper.find("ul[aria-label=Zamówienia]").exists()).toBe(false);

      serve({ items: [], nextCursor: null });
      await wrapper.get("[data-testid=retry]").trigger("click");
      await flushPromises();
      expect(wrapper.get("[data-testid=empty]").text()).toContain("Nie ma jeszcze zamówień.");
    });
  });

  it("changes the layout with the width of the screen, never showing both, with one row per order in each", async () => {
    const viewport = screen(true);
    serve({ items: [order("R-100002"), order("R-100001")], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(2);
    expect(wrapper.find("table").exists()).toBe(true);
    expect(wrapper.find("ul[aria-label=Zamówienia]").exists()).toBe(false);

    viewport.resize(false);
    await flushPromises();
    expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(2);
    expect(wrapper.find("table").exists()).toBe(false);
    expect(wrapper.find("ul[aria-label=Zamówienia]").exists()).toBe(true);

    viewport.resize(true);
    await flushPromises();
    expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(2);
    expect(wrapper.find("table").exists()).toBe(true);
    expect(wrapper.find("ul[aria-label=Zamówienia]").exists()).toBe(false);
  });

  it("searches an exact number or email on Enter, not while typing, and writes the search to the address", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView();
    const search = wrapper.get("[data-testid=search]");
    expect(search.attributes("aria-label")).toBe("Szukaj po numerze zamówienia lub e-mailu");
    expect(search.attributes("maxlength")).toBe("254");

    await search.setValue("R-100001");
    expect(queries()).toEqual([{}]);
    await search.trigger("keydown.enter");
    await flushPromises();

    expect(queries()).toEqual([{}, { q: "R-100001" }]);
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?q=R-100001");
    // The rule of the search is in the accessible description of the field, not shown under it (no permanent hints).
    expect(wrapper.get("[data-testid=search-hint]").text()).toBe("");
    const description = search
      .attributes("aria-describedby")!
      .split(" ")
      .map((id) => document.getElementById(id)?.textContent?.trim() ?? "")
      .join(" ");
    expect(description).toContain("Numer, e-mail albo fragment (od 3 znaków) numeru, e-maila lub nazwiska. Enter wyszukuje.");
  });

  it("puts the search of the address in the field and asks with it (the link „Inne zamówienia klienta”)", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView("/orders?q=anna.nowak%40example.com");

    expect(queries()).toEqual([{ q: "anna.nowak@example.com" }]);
    expect((wrapper.get("[data-testid=search]").element as HTMLInputElement).value).toBe("anna.nowak@example.com");
  });

  it("filters by status with the Select „Status” and writes it to the address, from the first page", async () => {
    serve({ "": { items: [order("R-2")], nextCursor: "c1" }, c1: { items: [order("R-1")], nextCursor: null } });
    wrapper = await mountView();
    await pager("next-page").trigger("click");
    await flushPromises();

    statusSelect().vm.$emit("update:modelValue", "cancelled");
    await flushPromises();

    expect(queries().at(-1)).toEqual({ status: "cancelled" });
    expect(pager("page-number").text()).toBe("Strona 1");
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?status=cancelled");

    statusSelect().vm.$emit("update:modelValue", "all");
    await flushPromises();
    expect(queries().at(-1)).toEqual({});
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders");
  });

  it("offers the refunds to do and the overdue ones in „Płatność”, which change the list, the H1 and the address", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView();

    paymentSelect().vm.$emit("update:modelValue", "refund:pending");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ refund: "pending" });
    expect(wrapper.get("h1").text()).toBe("Zwroty pieniędzy");
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?refund=pending");
    expect(wrapper.get("[data-testid=payment-filter]").text()).toBe("Zwroty pieniędzy");

    paymentSelect().vm.$emit("update:modelValue", "refund:overdue");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ refund: "overdue" });
    expect(wrapper.get("[data-testid=payment-filter]").text()).toBe("Zwroty po terminie");

    paymentSelect().vm.$emit("update:modelValue", "all");
    await flushPromises();
    expect(queries().at(-1)).toEqual({});
    expect(wrapper.get("h1").text()).toBe("Zamówienia");
    expect(wrapper.get("[data-testid=payment-filter]").text()).toBe("Płatność");
  });

  it("opens the overdue refunds from the address (the link of the dashboard) with „Zwroty po terminie” chosen", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView("/orders?refund=overdue");

    expect(queries()).toEqual([{ refund: "overdue" }]);
    expect(wrapper.get("h1").text()).toBe("Zwroty pieniędzy");
    expect(wrapper.get("[data-testid=payment-filter]").text()).toBe("Zwroty po terminie");
  });

  it("switches the open list to the refunds when the address changes (the menu item „Zwroty pieniędzy”), without a reload", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView();
    mocks.get.mockClear();

    await wrapper.router.push({ name: "orders", query: { refund: "pending" } });
    await flushPromises();

    expect(queries()).toEqual([{ refund: "pending" }]);
    expect(wrapper.get("h1").text()).toBe("Zwroty pieniędzy");
    expect(wrapper.get("[data-testid=payment-filter]").text()).toBe("Zwroty pieniędzy");
  });

  it("shows the list filtered by the address, with the filters filled in", async () => {
    serve({ items: [order("R-100001")], nextCursor: null });
    wrapper = await mountView("/orders?status=paid&perPage=10");

    expect(queries()).toEqual([{ status: "paid", perPage: 10 }]);
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Do wysłania");
    expect(wrapper.get("[data-testid=per-page]").text()).toBe("Na stronie: 10");
  });

  it("says there are no orders yet, and no results for the filters with a way to clear them, the focus going to the search", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=empty]").text()).toBe("Nie ma jeszcze zamówień.");

    (wrapper.get("[data-testid=search]").element as HTMLElement).focus();
    await wrapper.get("[data-testid=search]").setValue("nikt@example.com");
    await wrapper.get("[data-testid=search]").trigger("keydown.enter");
    await flushPromises();
    expect(wrapper.get("[data-testid=empty]").text()).toContain("Brak wyników dla wybranych filtrów.");

    await wrapper.get("[data-testid=empty-clear-filters]").trigger("click");
    await flushPromises();
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders");
    expect((wrapper.get("[data-testid=search]").element as HTMLInputElement).value).toBe("");
    expect(document.activeElement).toBe(wrapper.get("[data-testid=search]").element);
  });

  it("tells a role without access that it has none, without a retry", async () => {
    serve(403);
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=orders-error]").text()).toBe("Nie masz dostępu do zamówień.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
  });

  describe("the queue cards", () => {
    const tiles = () => wrapper!.findAll("[data-testid=stat-card]");

    it("shows a count for each queue the role sees, „1000+” for a capped one, each linking to its filter of the list", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      expect(tiles().map((tile) => tile.get("h2").text())).toEqual(["Opłacone do wysłania", "Oczekuje na płatność", "Zwroty pieniędzy", "Zwroty po terminie", "Zgłoszenia do decyzji"]);
      expect(tiles().map((tile) => tile.get("[data-testid=stat-value]").text())).toEqual(["4", "1000+", "4", "4", "4"]);
      expect(wrapper.get("[data-testid=queue-paid]").attributes("href")).toBe("/orders?status=paid");
      expect(wrapper.get("[data-testid=queue-awaiting]").attributes("href")).toBe("/orders?status=new");
      expect(wrapper.get("[data-testid=queue-overdue]").attributes("href")).toBe("/orders?refund=overdue");
      expect(wrapper.get("[data-testid=queue-return-requests]").attributes("href")).toBe("/return-requests");
    });

    it("has no card for a queue the role does not see", async () => {
      queuesAnswer = async () => ({ data: { ...ALL_QUEUES, awaitingPayment: null, pendingRefunds: null, overdueRefunds: null, returnRequests: null }, response: { status: 200 } });
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      expect(tiles().map((tile) => tile.get("h2").text())).toEqual(["Opłacone do wysłania"]);
    });

    it("loads on its own: a skeleton while the counts load, and an error with a retry that leaves the list working", async () => {
      let release: (answer: unknown) => void = () => undefined;
      queuesAnswer = () => new Promise((resolve) => (release = resolve));
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      expect(wrapper.find("[data-testid=queues-loading]").exists()).toBe(true);
      expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(1);

      release({ data: undefined, response: { status: 500 } });
      await flushPromises();
      expect(wrapper.get("[data-testid=queues-error]").text()).toContain("Nie udało się pobrać liczników zamówień (HTTP 500).");
      expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(1);

      queuesAnswer = async () => ({ data: ALL_QUEUES, response: { status: 200 } });
      await wrapper.get("[data-testid=queues-retry]").trigger("click");
      await flushPromises();
      expect(wrapper.find("[data-testid=queues-error]").exists()).toBe(false);
      expect(tiles()).toHaveLength(5);
    });
  });

  describe("the payment and delivery columns and filters", () => {
    it("shows the payment state and the delivery of each order, with „punkt odbioru” for a pickup", async () => {
      serve({
        items: [order("R-1", { paymentState: "refund_pending" }), order("R-2", { paymentState: "paid", deliveryMethodName: "Paczkomat", pickup: true }), order("R-3", { deliveryMethodName: null })],
        nextCursor: null,
      });
      wrapper = await mountView();

      const rows = wrapper.findAll("[data-testid=order-row]");
      expect(rows.map((row) => row.get("[data-testid=payment]").text())).toEqual(["Zwrot do wykonania", "Opłacone", "Opłacone"]);
      expect(rows[1]!.get("[data-testid=delivery]").text()).toBe("Paczkomatpunkt odbioru");
      expect(rows[2]!.get("[data-testid=delivery]").text()).toBe("—");
    });

    it("shows them on the cards too", async () => {
      screen(false);
      serve({ items: [order("R-2", { paymentState: "unpaid", deliveryMethodName: "Paczkomat", pickup: true })], nextCursor: null });
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=payment]").text()).toBe("Nieopłacone");
      expect(wrapper.get("[data-testid=delivery]").text()).toBe("Paczkomat (punkt odbioru)");
    });

    it("writes the payment state and the delivery method to the address and asks with them, from the first page", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      paymentSelect().vm.$emit("update:modelValue", "partially_refunded");
      await flushPromises();
      deliverySelect().vm.$emit("update:modelValue", METHODS.items[0]!.id);
      await flushPromises();

      expect(wrapper.router.currentRoute.value.query).toEqual({ payment: "partially_refunded", deliveryMethodId: METHODS.items[0]!.id });
      expect(queries().at(-1)).toEqual({ payment: "partially_refunded", deliveryMethodId: METHODS.items[0]!.id });
      expect(wrapper.get("[data-testid=payment-filter]").text()).toBe("Częściowo zwrócone");
      expect(wrapper.get("[data-testid=delivery-filter]").text()).toBe("Kurier standardowy");

      await wrapper.get("[data-testid=clear-filters]").trigger("click");
      await flushPromises();
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders");
      expect(queries().at(-1)).toEqual({});
    });

    it("sends both filters in the export", async () => {
      const id = METHODS.items[0]!.id;
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView(`/orders?payment=paid&deliveryMethodId=${id}`);

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "orders", filters: { payment: "paid", deliveryMethodId: id } } });
    });

    it("drops the refunds to do for a payment state and the payment state for the refunds to do: the API takes one of them", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView("/orders?refund=pending");

      paymentSelect().vm.$emit("update:modelValue", "paid");
      await flushPromises();
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?payment=paid");

      paymentSelect().vm.$emit("update:modelValue", "refund:overdue");
      await flushPromises();
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?refund=overdue");
      expect(queries().at(-1)).toEqual({ refund: "overdue" });
    });

    it("offers a pending refund once, as „Zwroty pieniędzy” with the columns of the refund", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      const labels = paymentSelect().findAllComponents({ name: "SelectItem" }).map((item) => item.text());
      expect(labels).toContain("Zwroty pieniędzy");
      expect(labels).not.toContain("Zwrot do wykonania");
    });

    it("refuses the amount with a delivery method and chooses a method over it with the newest first, as the API takes it", async () => {
      const id = METHODS.items[0]!.id;
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView("/orders?sort=-total");

      deliverySelect().vm.$emit("update:modelValue", id);
      await flushPromises();

      expect(wrapper.router.currentRoute.value.query).toEqual({ deliveryMethodId: id });
      expect(queries().at(-1)).toEqual({ deliveryMethodId: id });
      expect(wrapper.get("[data-testid=sort-hint]").text()).toBe("Kwoty nie da się sortować przy filtrze dostawy.");
    });

    it("keeps the delivery filter off while the methods load and says so", async () => {
      let answer: (value: unknown) => void = () => undefined;
      deliveryAnswer = () => new Promise((resolve) => (answer = resolve));
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=delivery-filter]").attributes("disabled")).toBeDefined();
      expect(wrapper.get("[data-testid=delivery-hint]").text()).toBe("Wczytywanie metod dostawy…");

      answer({ data: METHODS, response: { status: 200 } });
      await flushPromises();
      expect(wrapper.get("[data-testid=delivery-filter]").attributes("disabled")).toBeUndefined();
      expect(wrapper.get("[data-testid=delivery-hint]").text()).toBe("");
    });

    it("turns the delivery filter off with a short note when the methods cannot be read, and the list works on", async () => {
      deliveryAnswer = async () => ({ data: undefined, response: { status: 500 } });
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=delivery-filter]").attributes("disabled")).toBeDefined();
      expect(wrapper.get("[data-testid=delivery-hint]").text()).toBe("Nie udało się pobrać metod dostawy.");
      expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(1);
    });

    it("has no delivery filter and does not read the methods without their permission", async () => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView("/orders", staffCan("orders.view"));

      expect(wrapper.find("[data-testid=delivery-filter]").exists()).toBe(false);
      expect(mocks.get.mock.calls.map(([path]) => path)).not.toContain(DELIVERY_METHODS);
      expect(wrapper.findAll("[data-testid=order-row]")).toHaveLength(1);
    });
  });

  describe("„Eksportuj CSV”", () => {
    it.each([["admin"], ["support"]] as const)("starts for the %s an export with the search, the filters and the order of the list, without paging", async (role) => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView("/orders?q=nowak&status=paid&placedFrom=2026-11-01&placedTo=2026-11-30&sort=placedAt&perPage=50", [role]);

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "orders", filters: { q: "nowak", status: "paid", placedFrom: "2026-11-01", placedTo: "2026-11-30", sort: "placedAt" } } });
      expect(wrapper.get("[data-testid=csv-export-status]").text()).toContain("Eksport dodany do kolejki.");
    });

    it.each([[["warehouse"]], [["warehouse", "marketing"]]] as const)("is not there for %j", async (roles) => {
      serve({ items: [order("R-100001")], nextCursor: null });
      wrapper = await mountView("/orders", [...roles]);

      expect(wrapper.find("[data-testid=csv-export]").exists()).toBe(false);
    });
  });
});


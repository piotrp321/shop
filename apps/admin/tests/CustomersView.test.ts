import { flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createPinia, setActivePinia } from "pinia";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { Select } from "@/components/ui/select";
import { useAuthStore } from "@/stores/auth";
import CustomersView from "@/views/CustomersView.vue";
import type { WithOptionalTotal } from "./listPage";

type CustomerList = WithOptionalTotal<components["schemas"]["BackofficeCustomerListResponse"]>;
type CustomerListItem = components["schemas"]["BackofficeCustomerListItemResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

function customer(id: string, overrides: Partial<CustomerListItem> = {}): CustomerListItem {
  return { customerId: id, email: "anna.nowak@example.com", fullName: "Anna Nowak", phone: "+48600100200", orderCount: 3, paidGross: 24600, currency: "PLN", firstOrderAt: "2026-10-01T10:00:00+00:00", lastOrderAt: "2026-11-05T12:30:00+00:00", ...overrides };
}

function serve(pages: Record<string, CustomerList> | CustomerList | number) {
  mocks.get.mockImplementation(async (_path: string, options?: { params?: { query?: { after?: string } } }) => {
    if (typeof pages === "number") {
      return { data: undefined, response: { status: pages } };
    }
    const byCursor: Record<string, CustomerList> = Array.isArray((pages as CustomerList).items) ? { "": pages as CustomerList } : (pages as Record<string, CustomerList>);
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

async function mountView(path = "/customers", roles: string[] = ["support"]) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
      { path: "/customers", name: "customers", component: empty },
      { path: "/customers/:customerId", name: "customer", component: empty },
    ],
  });
  await router.push(path);
  const wrapper = mount(CustomersView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("CustomersView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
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

  const head = (label: string) => wrapper!.findAll("th").find((th) => th.text() === label)!;
  const sortSelect = () => wrapper!.findAllComponents(Select)[0]!;
  const sortTrigger = () => wrapper!.get("[data-testid=sort]");

  it("has the H1 „Klienci” and the crumbs „Pulpit › Klienci”", async () => {
    serve({ items: [customer("c1")], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Klienci");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Klienci$/);
  });

  it("shows the customer with the e-mail, the phone, the first and the last order, the orders and the paid value, the name leading to the card", async () => {
    serve({ items: [customer("c1")], nextCursor: null, total: { value: 1, capped: false } });
    wrapper = await mountView();

    expect(wrapper.findAll("th").map((th) => th.text())).toEqual(["Klient", "E-mail", "Telefon", "Pierwsze zamówienie", "Ostatnie zamówienie", "Zamówienia", "Wpłacono", "Akcje"]);
    const row = wrapper.get("[data-testid=customer-row]");
    expect(row.get("[data-testid=full-name]").text()).toBe("Anna Nowak");
    expect(row.get("[data-testid=full-name]").attributes("href")).toBe("/customers/c1");
    expect(row.get("[data-testid=email]").text()).toBe("anna.nowak@example.com");
    expect(row.get("[data-testid=customer-avatar]").text()).toBe("AN");
    expect(row.get("[data-testid=phone]").text()).toBe("+48600100200");
    // Below the breakpoint of a column its value is a line under the name.
    expect(row.get("[data-testid=line-email]").text()).toBe("E-mail: anna.nowak@example.com");
    expect(row.get("[data-testid=line-phone]").text()).toBe("Telefon: +48600100200");
    expect(row.get("[data-testid=first-order-at]").text()).toMatch(/01\.10\.2026|2026/);
    expect(row.get("[data-testid=order-count]").text()).toBe("3");
    expect(row.get("[data-testid=paid-gross]").text().replace(/\s/g, " ")).toBe("246,00 zł");
    expect(row.get("[data-testid=last-order-at]").text()).toMatch(/05\.11\.2026|2026/);
    expect(wrapper.get("[data-testid=range]").text()).toContain("z 1");
  });

  it("has the action „Zobacz: <name>” leading to the card of the customer, and for a removed name „Zobacz: Dane usunięte”", async () => {
    serve({ items: [customer("c1"), customer("c2", { email: "", fullName: "", phone: "" })], nextCursor: null });
    wrapper = await mountView();

    const views = wrapper.findAll("[data-testid=action-view]");
    expect(views.map((view) => view.attributes("aria-label"))).toEqual(["Zobacz: Anna Nowak", "Zobacz: Dane usunięte"]);
    expect(views.map((view) => view.attributes("href"))).toEqual(["/customers/c1", "/customers/c2"]);
    expect(wrapper.findAll("[data-testid=phone]")[1]!.text()).toBe("—");
  });

  it("shows the rows as cards on a phone, each name leading to the card", async () => {
    screen(false);
    serve({ items: [customer("c1"), customer("c2")], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.find("table").exists()).toBe(false);
    const rows = wrapper.findAll("[data-testid=customer-row]");
    expect(rows).toHaveLength(2);
    expect(rows[1]!.get("[data-testid=full-name]").attributes("href")).toBe("/customers/c2");
    expect(rows[0]!.get("[data-testid=customer-avatar]").text()).toBe("AN");
    expect(rows[0]!.get("[data-testid=paid-gross]").text().replace(/\s/g, " ")).toBe("246,00 zł");
    expect(rows[0]!.get("[data-testid=order-count]").text()).toBe("3");
  });

  it("names a customer whose data the retention removed „Dane usunięte” with „—” for the e-mail, in the table and in the cards", async () => {
    for (const wide of [true, false]) {
      screen(wide);
      serve({ items: [customer("c1", { email: "", fullName: "" })], nextCursor: null });
      wrapper = await mountView();

      const row = wrapper.get("[data-testid=customer-row]");
      expect(row.get("[data-testid=full-name]").text()).toBe("Dane usunięte");
      expect(row.get("[data-testid=full-name]").attributes("href")).toBe("/customers/c1");
      expect(row.get("[data-testid=email]").text()).toBe("—");
      wrapper.unmount();
      wrapper = undefined;
    }
  });

  it("marks the column of the sort with aria-sort, none for the others, and follows the sort of the address", async () => {
    serve({ items: [customer("c1")], nextCursor: null });
    wrapper = await mountView();
    expect(head("Ostatnie zamówienie").attributes("aria-sort")).toBe("descending");
    expect(head("Klient").attributes("aria-sort")).toBeUndefined();

    sortSelect().vm.$emit("update:modelValue", "name");
    await flushPromises();

    expect(queries().at(-1)).toEqual({ sort: "name" });
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/customers?sort=name");
    expect(sortTrigger().text()).toBe("Sortuj: Nazwa A–Z");
    expect(head("Klient").attributes("aria-sort")).toBe("ascending");
    expect(head("Ostatnie zamówienie").attributes("aria-sort")).toBeUndefined();

    sortSelect().vm.$emit("update:modelValue", "-paidGross");
    await flushPromises();
    expect(head("Wpłacono").attributes("aria-sort")).toBe("descending");
  });

  it("disables the sorts other than the last order while a search is applied and says why", async () => {
    serve({ items: [customer("c1")], nextCursor: null });
    wrapper = await mountView("/customers?q=nowak");

    expect(wrapper.get("[data-testid=sort-hint]").text()).toBe("Wyszukiwanie działa tylko z sortowaniem po ostatnim zamówieniu.");
    sortTrigger().element.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, ctrlKey: false }));
    await flushPromises();
    const options = [...document.body.querySelectorAll<HTMLElement>("[role=option]")].slice(-4);
    expect(options.map((option) => option.getAttribute("aria-disabled"))).toEqual([null, "true", "true", "true"]);
  });

  it("searches on Enter and says the search needs 3 characters while the text is shorter", async () => {
    serve({ items: [customer("c1")], nextCursor: null });
    wrapper = await mountView();
    const input = wrapper.get("[data-testid=search]");

    await input.setValue("ab");
    expect(wrapper.get("[data-testid=search-hint]").text()).toBe("Wpisz co najmniej 3 znaki, aby wyszukać.");
    await input.trigger("keydown.enter");
    await flushPromises();
    expect(mocks.get).toHaveBeenCalledTimes(1);

    await input.setValue("nowak");
    await input.trigger("keydown.enter");
    await flushPromises();
    expect(queries().at(-1)).toEqual({ q: "nowak" });
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/customers?q=nowak");
  });

  it("says that nobody matches the search and clears it with „Wyczyść filtry”, focusing the search field", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView("/customers?q=zzz");

    expect(wrapper.get("[data-testid=empty]").text()).toContain("Brak wyników dla wybranych filtrów.");
    await wrapper.get("[data-testid=empty-clear-filters]").trigger("click");
    await flushPromises();

    expect(wrapper.router.currentRoute.value.fullPath).toBe("/customers");
    expect(document.activeElement).toBe(wrapper.get("[data-testid=search]").element);
  });

  it("says that there are no customers yet", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=empty]").text()).toContain("Nie ma jeszcze klientów z zamówieniami.");
  });

  it("shows the error with a retry, and the message of a 403 without one", async () => {
    serve(500);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=customers-error]").text()).toContain("Nie udało się pobrać klientów (HTTP 500).");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(true);
    wrapper.unmount();

    serve(403);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=customers-error]").text()).toContain("Nie masz dostępu do klientów.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
  });

  it("pages with the next page and keeps the total of the first one", async () => {
    serve({ "": { items: [customer("c1")], nextCursor: "n1", total: { value: 2, capped: false } }, n1: { items: [customer("c2")], nextCursor: null } });
    wrapper = await mountView();

    await wrapper.get("[data-testid=next-page]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=customer-row] [data-testid=full-name]").attributes("href")).toBe("/customers/c2");
    expect(wrapper.get("[data-testid=range]").text()).toContain("z 2");
  });

  describe("„Eksportuj CSV”", () => {
    it.each([["admin"], ["support"]] as const)("starts for the %s an export with the search of the list, without the sort and the paging", async (role) => {
      serve({ items: [customer("c1")], nextCursor: null });
      wrapper = await mountView("/customers?q=nowak&sort=name&perPage=50", [role]);

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "customers", filters: { q: "nowak" } } });
      expect(wrapper.get("[data-testid=csv-export-status]").text()).toContain("Eksport dodany do kolejki.");
    });
  });
});

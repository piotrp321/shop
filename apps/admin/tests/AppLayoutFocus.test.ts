import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { onMounted, ref } from "vue";
import { createMemoryHistory, createRouter, RouterView } from "vue-router";
import { clearLoginProblem } from "@/auth/loginProblem";
import AppLayout from "@/layout/AppLayout.vue";

const mocks = vi.hoisted(() => ({ signoutRedirect: vi.fn(), get: vi.fn() }));

vi.mock("@/auth/userManager", () => ({ getUserManager: () => ({ signoutRedirect: mocks.signoutRedirect }) }));
vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

// docs/features/admin-design/spec.md, „Dostępność”: the focus never falls to <body> after a change of page; „Standard
// formularza i okien”: an action that moved to another route leaves the focus on the H1 of the new page.

// The data of the promotions page "arrives" when a test says so, not after a time that a loaded host may overrun.
const promotionsLoaded = ref(false);

const page = (title: string, extra = "") => ({ template: `<div><h1 tabindex="-1">${title}</h1>${extra}</div>` });

const form = page("Formularz", `<p id="saved" tabindex="-1">Zapisano.</p>`);

const routes = [
  {
    path: "/",
    component: AppLayout,
    children: [
      { path: "", name: "dashboard", component: page("Pulpit", `<a id="to-products" href="/products">Produkty</a>`) },
      { path: "products", name: "products", component: page("Produkty", `<button id="filter" type="button">Filtr</button>`) },
      { path: "products/:id", name: "product", component: page("Produkt", `<input id="field" />`) },
      // One view for the new record and for the saved one: the instance stays as the route changes.
      { path: "forms/new", name: "form-new", component: form },
      { path: "forms/:id", name: "form", component: form },
      // Targets of the menu that the tests do not visit.
      { path: "products/new", name: "product-new", component: page("Nowy produkt") },
      { path: "categories", name: "categories", component: page("Kategorie") },
      { path: "inventory", name: "inventory", component: page("Stany") },
      { path: "filterable-parameters", name: "filterable-parameters", component: page("Parametry filtrowalne") },
      { path: "warehouses", name: "warehouses", component: page("Magazyny") },
      { path: "stock-transfers", name: "stock-transfers", component: page("Przesunięcia") },
      { path: "discount-codes", name: "discount-codes", component: page("Kody") },
      { path: "delivery", name: "delivery", component: page("Dostawa") },
      { path: "audit-log", name: "audit-log", component: page("Dziennik zmian") },
      { path: "content/banners", name: "content-banners", component: page("Banery") },
      { path: "content/home-sections", name: "content-sections", component: page("Sekcje") },
      { path: "content/pages", name: "content-pages", component: page("Strony") },
      { path: "reports/sales", name: "reports-sales", component: page("Sprzedaż") },
      { path: "settings", name: "shop-settings", component: page("Ustawienia sklepu") },
      { path: "payment-refunds", name: "payment-refunds", component: page("Wpłaty do zwrotu") },
      { path: "invoices", name: "invoices", component: page("Faktury") },
      { path: "exports", name: "exports", component: page("Eksporty") },
      { path: "staff", name: "staff", component: page("Pracownicy") },
      { path: "roles", name: "roles", component: page("Role i uprawnienia") },
      { path: "settings/login", name: "login-settings", component: page("Zasady logowania") },
      { path: "imports", name: "imports", component: page("Importy") },
      // A screen whose H1 has no tabindex of its own.
      { path: "orders", name: "orders", component: { template: "<div><h1>Zamówienia</h1></div>" } },
      { path: "return-requests", name: "return-requests", component: page("Zgłoszenia") },
      { path: "reviews", name: "reviews", component: page("Opinie") },
      { path: "customers", name: "customers", component: { template: "<div><h1>Klienci</h1></div>" } },
      // The H1 shows only after the data has loaded.
      {
        path: "promotions",
        name: "promotions",
        component: {
          setup: () => ({ loaded: promotionsLoaded }),
          template: `<div><input id="field" /><h1 v-if="loaded" tabindex="-1">Promocje</h1></div>`,
        },
      },
      // A view that moves the focus itself as it opens.
      {
        path: "system",
        name: "system",
        component: {
          setup() {
            onMounted(() => document.getElementById("own")?.focus());
          },
          template: `<div><h1 tabindex="-1">Stan systemu</h1><button id="own" type="button">Własny</button></div>`,
        },
      },
    ],
  },
];

describe("AppLayout: the focus after a change of page", () => {
  let wrapper: VueWrapper | undefined;
  let router: ReturnType<typeof createRouter>;

  beforeEach(() => {
    clearLoginProblem();
    promotionsLoaded.value = false;
    mocks.signoutRedirect.mockReset().mockResolvedValue(undefined);
    mocks.get.mockReset().mockResolvedValue({ data: { id: "1", username: "admin", superAdmin: true, roles: [], permissions: [] } });
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  async function mountShell(path = "/") {
    router = createRouter({ history: createMemoryHistory(), routes });
    await router.push(path);
    wrapper = mount(RouterView, { global: { plugins: [createPinia(), router] }, attachTo: document.body });
    await flushPromises();
  }

  const active = () => document.activeElement;
  const h1 = () => document.querySelector("main h1") as HTMLElement;
  const menuButton = () => document.body.querySelector<HTMLButtonElement>("button[aria-label=Menu]") as HTMLButtonElement;

  it("leaves the focus alone when the page is first loaded", async () => {
    await mountShell("/products");

    expect(active()).toBe(document.body);
  });

  it("moves the focus to the H1 of the new page when the link that had it is gone", async () => {
    await mountShell("/");
    const link = document.querySelector<HTMLElement>("#to-products")!;
    link.focus();

    await router.push("/products");
    await flushPromises();

    expect(h1().textContent).toBe("Produkty");
    expect(active()).toBe(h1());
  });

  it("leaves the focus on an element of the page that still exists after the change (the field the staff member is in)", async () => {
    await mountShell("/products/1");
    const field = document.querySelector<HTMLElement>("#field")!;
    field.focus();

    await router.push("/products/2");
    await flushPromises();

    expect(active()).toBe(field);
  });

  it("does not take the focus a form set itself when a created record moves it to its own route (slow guard of the router)", async () => {
    await mountShell("/forms/new");
    router.beforeEach(() => new Promise<void>((resolve) => setTimeout(resolve, 20)));
    // The form shows the result of the save and focuses it, then moves to the route of the created record: the same
    // instance of the view stays, and the focus is set before the navigation ends.
    const message = document.querySelector<HTMLElement>("#saved")!;
    message.focus();

    await router.replace({ name: "form", params: { id: "9" } });
    await flushPromises();

    expect(router.currentRoute.value.name).toBe("form");
    expect(active()).toBe(message);
  });

  it("does not move the focus when only the query or the hash changes (filters, pager, search of a list)", async () => {
    await mountShell("/products");
    const filter = document.querySelector<HTMLElement>("#filter")!;
    filter.focus();

    await router.replace({ path: "/products", query: { page: "2" } });
    await flushPromises();
    await router.replace({ path: "/products", query: { page: "2" }, hash: "#top" });
    await flushPromises();

    expect(active()).toBe(filter);
  });

  it("does not move the focus when the navigation is cancelled by a guard (e.g. „Zostań”)", async () => {
    await mountShell("/products");
    const filter = document.querySelector<HTMLElement>("#filter")!;
    filter.focus();
    const remove = router.beforeEach(() => false);

    await router.push("/");
    await flushPromises();
    remove();

    expect(active()).toBe(filter);
    expect(router.currentRoute.value.name).toBe("products");
  });

  it("does not take the focus from a view that moved it itself", async () => {
    await mountShell("/");

    await router.push("/system");
    await flushPromises();

    expect(active()).toBe(document.getElementById("own"));
  });

  it("keeps the focus in the topbar (the search field) when the page changes from there", async () => {
    await mountShell("/");
    const search = document.querySelector<HTMLInputElement>("header input[type=search]")!;
    search.focus();

    await router.push({ name: "products", query: { q: "buty" } });
    await flushPromises();

    expect(active()).toBe(search);
  });

  it("puts the focus on <main> while the H1 is not there yet, and on the H1 once it appears", async () => {
    await mountShell("/");
    document.querySelector<HTMLElement>("#to-products")!.focus();

    await router.push("/promotions");
    await flushPromises();
    expect(active()).toBe(document.querySelector("main"));

    promotionsLoaded.value = true;
    await vi.waitFor(() => expect(active()).toBe(h1()));
    expect(h1().textContent).toBe("Promocje");
  });

  it("does not take the focus from a field the staff member moved to while the page was loading", async () => {
    await mountShell("/");
    document.querySelector<HTMLElement>("#to-products")!.focus();

    await router.push("/promotions");
    await flushPromises();
    const field = document.querySelector<HTMLElement>("#field")!;
    field.focus();
    promotionsLoaded.value = true;
    await flushPromises();

    expect(h1().textContent).toBe("Promocje");
    expect(active()).toBe(field);
  });

  it("focuses the H1 of a screen that has no tabindex of its own", async () => {
    await mountShell("/");
    document.querySelector<HTMLElement>("#to-products")!.focus();

    await router.push("/orders");
    await flushPromises();

    expect(h1().getAttribute("tabindex")).toBe("-1");
    expect(active()).toBe(h1());
  });

  it("puts the focus on the H1 of the new page, not on „Menu”, when an item chosen in the drawer changed the page", async () => {
    await mountShell("/");
    menuButton().click();
    await flushPromises();

    document.body.querySelector<HTMLAnchorElement>("[role=dialog] a[href='/products']")!.click();
    await flushPromises();
    await new Promise((resolve) => setTimeout(resolve, 50));

    expect(document.body.querySelector("[role=dialog]")).toBeNull();
    expect(router.currentRoute.value.name).toBe("products");
    expect(active()).toBe(h1());
  });

  it("returns the focus to „Menu” when the drawer is left with the item of the page the staff member is on", async () => {
    await mountShell("/products");
    menuButton().click();
    await flushPromises();

    document.body.querySelector<HTMLAnchorElement>("[role=dialog] a[href='/products']")!.click();
    await flushPromises();
    await new Promise((resolve) => setTimeout(resolve, 50));

    expect(active()).toBe(menuButton());
  });
});

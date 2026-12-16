import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { toast } from "vue-sonner";
import { createMemoryHistory, createRouter, RouterView } from "vue-router";
import { clearLoginProblem } from "@/auth/loginProblem";
import AppLayout from "@/layout/AppLayout.vue";
import { useAuthStore } from "@/stores/auth";
import { staffWith } from "./staffAccess";

const mocks = vi.hoisted(() => ({ signoutRedirect: vi.fn(), get: vi.fn() }));

vi.mock("@/auth/userManager", () => ({ getUserManager: () => ({ signoutRedirect: mocks.signoutRedirect }) }));
vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

const MINUTE = 60_000;

async function mountLayout(path = "/", attach = false, pinia = createPinia()) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      {
        path: "/",
        component: AppLayout,
        children: [
          { path: "", name: "dashboard", component: { template: "<div />" } },
          { path: "products", name: "products", component: { template: "<div />" } },
          { path: "products/new", name: "product-new", component: { template: "<div />" } },
          { path: "categories", name: "categories", component: { template: "<div />" } },
          { path: "promotions", name: "promotions", component: { template: "<div />" } },
          { path: "discount-codes", name: "discount-codes", component: { template: "<div />" } },
          { path: "inventory", name: "inventory", component: { template: "<div />" } },
          { path: "filterable-parameters", name: "filterable-parameters", component: { template: "<div />" } },
          { path: "warehouses", name: "warehouses", component: { template: "<div />" } },
          { path: "stock-transfers", name: "stock-transfers", component: { template: "<div />" } },
          { path: "reviews", name: "reviews", component: { template: "<div />" } },
          { path: "system", name: "system", component: { template: "<div />" } },
          { path: "reports/sales", name: "reports-sales", component: { template: "<div />" } },
          { path: "settings", name: "shop-settings", component: { template: "<div />" } },
          { path: "exports", name: "exports", component: { template: "<div />" } },
          { path: "imports", name: "imports", component: { template: "<div />" } },
          { path: "orders", name: "orders", component: { template: "<div />" } },
          { path: "return-requests", name: "return-requests", component: { template: "<div />" } },
          { path: "payment-refunds", name: "payment-refunds", component: { template: "<div />" } },
          { path: "invoices", name: "invoices", component: { template: "<div />" } },
          { path: "customers", name: "customers", component: { template: "<div />" } },
          { path: "delivery", name: "delivery", component: { template: "<div />" } },
          { path: "audit-log", name: "audit-log", component: { template: "<div />" } },
          { path: "content/banners", name: "content-banners", component: { template: "<div />" } },
          { path: "content/home-sections", name: "content-sections", component: { template: "<div />" } },
          { path: "content/pages", name: "content-pages", component: { template: "<div />" } },
          { path: "staff", name: "staff", component: { template: "<div />" } },
          { path: "roles", name: "roles", component: { template: "<div />" } },
          { path: "settings/login", name: "login-settings", component: { template: "<div />" } },
        ],
      },
    ],
  });
  await router.push(path);
  const wrapper = mount(RouterView, {
    global: { plugins: [pinia, router] },
    attachTo: attach ? document.body : undefined,
  });
  return Object.assign(wrapper, { router });
}

describe("AppLayout idle logout", () => {
  beforeEach(() => {
    vi.useFakeTimers();
    clearLoginProblem();
    mocks.signoutRedirect.mockReset().mockResolvedValue(undefined);
    mocks.get.mockReset().mockResolvedValue({ data: { id: "1", username: "admin", superAdmin: true, roles: [], permissions: [] } });
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it("signs out after 15 minutes without activity", async () => {
    const wrapper = await mountLayout();

    await vi.advanceTimersByTimeAsync(15 * MINUTE);

    expect(mocks.signoutRedirect).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it("keeps idle logout armed when the sign-out fails, so it tries again after another idle period", async () => {
    mocks.signoutRedirect.mockRejectedValueOnce(new Error("Keycloak unreachable"));
    const wrapper = await mountLayout();

    await vi.advanceTimersByTimeAsync(15 * MINUTE);
    await flushPromises();
    expect(mocks.signoutRedirect).toHaveBeenCalledTimes(1);

    await vi.advanceTimersByTimeAsync(15 * MINUTE);

    expect(mocks.signoutRedirect).toHaveBeenCalledTimes(2);
    wrapper.unmount();
  });
});


describe("AppLayout shell", () => {
  let wrapper: (VueWrapper & { router: ReturnType<typeof createRouter> }) | undefined;

  beforeEach(() => {
    clearLoginProblem();
    mocks.signoutRedirect.mockReset().mockResolvedValue(undefined);
    mocks.get.mockReset().mockResolvedValue({ data: { id: "1", username: "admin", superAdmin: true, roles: [], permissions: [] } });
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  async function mountShell(path = "/", pinia = createPinia()) {
    wrapper = await mountLayout(path, true, pinia);
    await flushPromises();
    return wrapper;
  }

  function menuButton() {
    return document.body.querySelector<HTMLButtonElement>("button[aria-label=Menu]") as HTMLButtonElement;
  }

  function drawer() {
    return document.body.querySelector<HTMLElement>("[role=dialog]");
  }

  it("collapses the sidebar to icons, remembers it, and opens it over the content while the pointer is over it", async () => {
    localStorage.removeItem("admin.sidebar");
    let layout = await mountShell("/products");
    const catalog = () => layout.get("[data-testid=sidebar]").findAll("button").find((button) => button.text() === "Katalog")!;
    expect(catalog().attributes("aria-expanded")).toBe("true");
    const sidebar = () => layout.get("[data-testid=sidebar]");
    const toggle = () => layout.get("[data-testid=sidebar-toggle]");
    expect(sidebar().attributes("data-state")).toBe("expanded");
    expect(toggle().attributes("aria-pressed")).toBe("false");

    await toggle().trigger("click");

    expect(localStorage.getItem("admin.sidebar")).toBe("collapsed");
    expect(sidebar().attributes("data-state")).toBe("collapsed");
    // Icons only: the names stay for screen readers, the section headings go.
    const dashboard = sidebar().get("a[href='/']");
    expect(dashboard.text()).toBe("Pulpit");
    expect(dashboard.get("span").classes()).toContain("sr-only");
    expect(sidebar().findAll("[data-testid=menu-section]").every((section) => !section.isVisible())).toBe(true);
    // The open group shows no items, so it is not „expanded”, but it keeps its look.
    expect(catalog().attributes("aria-expanded")).toBe("false");
    expect(catalog().attributes("data-open")).toBe("true");

    await sidebar().trigger("mouseenter");
    expect(sidebar().attributes("data-state")).toBe("expanded");
    expect(toggle().attributes("aria-pressed")).toBe("true");
    expect(catalog().attributes("aria-expanded")).toBe("true");
    await sidebar().trigger("mouseleave");
    expect(sidebar().attributes("data-state")).toBe("collapsed");

    layout.unmount();
    layout = await mountShell();
    expect(sidebar().attributes("data-state")).toBe("collapsed");
    await sidebar().trigger("mouseenter");
    await toggle().trigger("click");
    expect(localStorage.getItem("admin.sidebar")).toBe("expanded");
    localStorage.removeItem("admin.sidebar");
  });

  it("has „Przejdź do treści” as the first element in the Tab order, and it moves the focus to <main>", async () => {
    const layout = await mountShell();

    const first = layout.element.querySelector("a[href], button, input, select, textarea, [tabindex='0']");
    expect(first?.textContent?.trim()).toBe("Przejdź do treści");
    const main = layout.get("main");
    expect(main.attributes("tabindex")).toBe("-1");

    await layout.get("a[href='#main']").trigger("click");

    expect(document.activeElement).toBe(main.element);
    expect(layout.router.currentRoute.value.fullPath).toBe("/");
  });

  it("has the menu in the sidebar, the topbar, the main area and a footer with the year and the store link", async () => {
    const layout = await mountShell();

    expect(layout.findAll("nav[aria-label='Menu główne']")).toHaveLength(1);
    expect(layout.find("header").exists()).toBe(true);
    expect(layout.find("main").exists()).toBe(true);
    const footer = layout.get("footer");
    expect(footer.text()).toContain(`© ${new Date().getFullYear()} Worf · Panel administracyjny`);
    expect(footer.get("a").attributes("href")).toBe("http://store.test");
    expect(footer.get("a").text()).toBe("Sklep");
  });

  it("opens the menu as a drawer from the button „Menu”, with the focus inside it", async () => {
    await mountShell();

    menuButton().click();
    await flushPromises();

    const open = drawer();
    expect(open).not.toBeNull();
    expect(open?.querySelector("nav[aria-label='Menu główne']")).not.toBeNull();
    expect(open?.contains(document.activeElement)).toBe(true);
    expect(document.getElementById(open?.getAttribute("aria-labelledby") ?? "")?.textContent).toBe("Menu");
  });

  it("closes the drawer on Escape and gives the focus back to „Menu”", async () => {
    await mountShell();
    menuButton().focus();
    menuButton().click();
    await flushPromises();

    (document.activeElement ?? document.body).dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
    await flushPromises();

    expect(drawer()).toBeNull();
    expect(document.activeElement).toBe(menuButton());
  });

  it("closes the drawer when an item is chosen, and shows the page", async () => {
    const layout = await mountShell();
    menuButton().click();
    await flushPromises();

    drawer()?.querySelector<HTMLAnchorElement>("a[href='/promotions']")?.click();
    await flushPromises();

    expect(drawer()).toBeNull();
    expect(layout.router.currentRoute.value.name).toBe("promotions");
  });

  it("closes the drawer when the staff member chooses the item of the page they are on", async () => {
    await mountShell("/promotions");
    menuButton().click();
    await flushPromises();

    drawer()?.querySelector<HTMLAnchorElement>("a[href='/promotions']")?.click();
    await flushPromises();

    expect(drawer()).toBeNull();
  });

  it("keeps the focus inside the open drawer when Tab goes past its last control", async () => {
    await mountShell();
    menuButton().click();
    await flushPromises();
    const focusable = [...(drawer()?.querySelectorAll<HTMLElement>("a[href], button") ?? [])];
    focusable.at(-1)?.focus();

    document.activeElement?.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", bubbles: true }));
    await flushPromises();

    expect(drawer()?.contains(document.activeElement)).toBe(true);
  });

  it("puts every toast in a polite live region", async () => {
    await mountShell();

    toast.success("Produkt zapisany.");
    await flushPromises();

    const region = document.body.querySelector("section[aria-live=polite]");
    expect(region).not.toBeNull();
    expect(region?.textContent).toContain("Produkt zapisany.");
  });

  it("shows the error of loading the staff member as an alert", async () => {
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 503 } });

    const layout = await mountShell();

    const error = layout.get("[data-testid=staff-error]");
    expect(error.attributes("role")).toBe("alert");
    expect(error.text()).toBe("Nie udało się pobrać danych pracownika.");
  });

  it("does not read /me again when a route guard has loaded the staff member", async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    useAuthStore().staff = staffWith(["admin"], { id: "1", username: "admin" });

    await mountShell("/", pinia);

    expect(mocks.get).not.toHaveBeenCalledWith("/api/v1/admin/me");
  });
});

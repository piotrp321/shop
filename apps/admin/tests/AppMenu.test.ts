import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, describe, expect, it, vi } from "vitest";
import { defineComponent } from "vue";
import { createMemoryHistory, createRouter } from "vue-router";
import AppMenu from "@/layout/AppMenu.vue";
import { type StaffMe, useAuthStore } from "@/stores/auth";

type Role = StaffMe["roles"][number];

const empty = { template: "<div />" };

// The shape of the router of the app: the lists, the new objects and the pages of objects share a path.
function createTestRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/products", name: "products", component: empty },
      { path: "/products/new", name: "product-new", component: empty },
      { path: "/products/:id", name: "product", component: empty },
      { path: "/categories", name: "categories", component: empty },
      { path: "/prices", name: "prices", component: empty },
      {
        path: "/promotions",
        children: [
          { path: "", name: "promotions", component: empty },
          { path: "new", name: "promotion-new", component: empty },
          { path: ":id", name: "promotion", component: empty },
        ],
      },
      {
        path: "/discount-codes",
        children: [
          { path: "", name: "discount-codes", component: empty },
          { path: "new", name: "discount-code-new", component: empty },
          { path: ":id", name: "discount-code", component: empty },
        ],
      },
      { path: "/inventory", name: "inventory", component: empty },
      { path: "/filterable-parameters", name: "filterable-parameters", component: empty },
      { path: "/warehouses", name: "warehouses", component: empty },
      { path: "/stock-transfers", name: "stock-transfers", component: empty },
      { path: "/stock-transfers/new", name: "stock-transfer-new", component: empty },
      { path: "/stock-transfers/:id", name: "stock-transfer", component: empty },
      { path: "/reviews", name: "reviews", component: empty },
      { path: "/system", name: "system", component: empty },
      { path: "/reports/sales", name: "reports-sales", component: empty },
      { path: "/settings", name: "shop-settings", component: empty },
      { path: "/exports", name: "exports", component: empty },
      { path: "/imports", name: "imports", component: empty },
      {
        path: "/staff",
        children: [
          { path: "", name: "staff", component: empty },
          { path: ":staffId", name: "staff-member", component: empty },
        ],
      },
      { path: "/settings/login", name: "login-settings", component: empty },
      {
        path: "/orders",
        children: [
          { path: "", name: "orders", component: empty },
          { path: ":orderId", name: "order-detail", component: empty },
        ],
      },
      {
        path: "/return-requests",
        children: [
          { path: "", name: "return-requests", component: empty },
          { path: ":requestId", name: "return-request", component: empty },
        ],
      },
      { path: "/payment-refunds", name: "payment-refunds", component: empty },
      {
        path: "/invoices",
        children: [
          { path: "", name: "invoices", component: empty },
          { path: ":invoiceId", name: "invoice", component: empty },
        ],
      },
      {
        path: "/customers",
        children: [
          { path: "", name: "customers", component: empty },
          { path: ":customerId", name: "customer", component: empty },
        ],
      },
      {
        path: "/delivery",
        children: [
          { path: "", name: "delivery", component: empty },
          { path: "new", name: "delivery-method-new", component: empty },
          { path: ":id", name: "delivery-method", component: empty },
        ],
      },
      {
        path: "/content",
        children: [
          { path: "banners", name: "content-banners", component: empty },
          { path: "banners/new", name: "content-banner-new", component: empty },
          { path: "banners/:id", name: "content-banner", component: empty },
          { path: "home-sections", name: "content-sections", component: empty },
          { path: "home-sections/new", name: "content-section-new", component: empty },
          { path: "home-sections/:id", name: "content-section", component: empty },
          { path: "pages", name: "content-pages", component: empty },
          { path: "pages/:slug", name: "content-page", component: empty },
        ],
      },
    ],
  });
}

let wrapper: VueWrapper | undefined;

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
});

async function mountMenu(path: string, roles: Role[] | null) {
  const router = createTestRouter();
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  if (roles !== null) {
    useAuthStore().staff = { id: "u1", username: "anna", roles };
  }
  wrapper = mount(AppMenu, { global: { plugins: [pinia, router] }, attachTo: document.body });
  return { wrapper, router };
}

/** Every link of the menu, also those in a collapsed group, as [label, href]. */
function links(menu: VueWrapper) {
  return menu.findAll("a").map((link) => [link.text(), link.attributes("href")]);
}

function groupButtons(menu: VueWrapper) {
  return menu.findAll("button").map((button) => [button.text(), button.attributes("aria-expanded")]);
}

function current(menu: VueWrapper) {
  return menu.findAll("[aria-current]").map((item) => `${item.text()}|${item.attributes("aria-current")}`);
}

const ADMIN_LINKS = [
  ["Pulpit", "/"],
  ["Lista produktów", "/products"],
  ["Dodaj produkt", "/products/new"],
  ["Kategorie", "/categories"],
  ["Parametry filtrowalne", "/filterable-parameters"],
  ["Ceny", "/prices"],
  ["Stany magazynowe", "/inventory"],
  ["Magazyny", "/warehouses"],
  ["Przesunięcia", "/stock-transfers"],
  ["Opinie", "/reviews"],
  ["Lista zamówień", "/orders"],
  ["Zgłoszenia", "/return-requests"],
  ["Zwroty do wykonania", "/orders?refund=pending"],
  ["Zwroty płatności", "/payment-refunds"],
  ["Faktury", "/invoices"],
  ["Klienci", "/customers"],
  ["Dostawa", "/delivery"],
  ["Sprzedaż", "/reports/sales"],
  ["Promocje", "/promotions"],
  ["Kody rabatowe", "/discount-codes"],
  ["Banery", "/content/banners"],
  ["Sekcje strony głównej", "/content/home-sections"],
  ["Strony informacyjne", "/content/pages"],
  ["Eksporty", "/exports"],
  ["Importy", "/imports"],
  ["Stan systemu", "/system"],
  ["Ustawienia sklepu", "/settings"],
  ["Pracownicy", "/staff"],
  ["Ustawienia logowania", "/settings/login"],
];
// What only the administrators see: the system status, the delivery methods, the sales report, the settings of the shop, the staff, the login settings and the imports of prices (the warehouse sees the imports too, for its stock).
const ADMIN_ONLY = ["Stan systemu", "Dostawa", "Sprzedaż", "Ustawienia sklepu", "Pracownicy", "Ustawienia logowania", "Importy"];
const WITHOUT_SYSTEM = ADMIN_LINKS.filter(([label]) => !ADMIN_ONLY.includes(label!));
// What only admin and marketing see: the reviews, the promotions, the discount codes and the contents of the store.
const CONTENT = ["Banery", "Sekcje strony głównej", "Strony informacyjne"];
const WITHOUT_MARKETING = WITHOUT_SYSTEM.filter(([label]) => label !== "Opinie" && label !== "Promocje" && label !== "Kody rabatowe" && !CONTENT.includes(label!));

describe("AppMenu: structure and roles", () => {
  it("is the navigation „Menu główne” with the sections Główne, Sklep, Marketing and System", async () => {
    const { wrapper: menu } = await mountMenu("/", ["admin"]);

    expect(menu.get("nav").attributes("aria-label")).toBe("Menu główne");
    expect(menu.findAll("[data-testid=menu-section]").map((section) => section.text())).toEqual(["Główne", "Sklep", "Marketing", "System"]);
  });

  it("links everything for admin, with the groups Katalog, Produkty, Zamówienia and Raporty", async () => {
    const { wrapper: menu } = await mountMenu("/", ["admin"]);

    expect(links(menu)).toEqual(ADMIN_LINKS);
    expect(groupButtons(menu).map(([label]) => label)).toEqual(["Katalog", "Produkty", "Zamówienia", "Raporty", "Treści"]);
  });

  it.each([["marketing"], ["support"], ["warehouse"]] as [Role][])("does not offer Stan systemu, Pracownicy nor Ustawienia logowania to %s, whose System section has Eksporty only", async (role) => {
    const { wrapper: menu } = await mountMenu("/", [role]);

    for (const label of ["Stan systemu", "Pracownicy", "Ustawienia logowania"]) {
      expect(menu.text()).not.toContain(label);
    }
    expect(links(menu)).toContainEqual(["Eksporty", "/exports"]);
  });

  it("offers Eksporty to nobody while the staff member is unknown or has no role, and then has no System section", async () => {
    for (const roles of [null, []] as (Role[] | null)[]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(menu.text()).not.toContain("Eksporty");
      expect(menu.findAll("[data-testid=menu-section]").map((section) => section.text())).not.toContain("System");
      menu.unmount();
    }
  });

  it("offers Stan systemu to admin even among other roles, and to nobody while the staff member is unknown", async () => {
    const { wrapper: other } = await mountMenu("/", ["marketing", "admin"]);
    expect(links(other)).toContainEqual(["Stan systemu", "/system"]);
    other.unmount();

    const { wrapper: unknown } = await mountMenu("/", null);
    expect(unknown.text()).not.toContain("Stan systemu");
  });

  it("links Dostawa for admin, also among other roles, and for no other role nor while the staff member is unknown", async () => {
    for (const roles of [["admin"], ["support", "admin"]] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(links(menu)).toContainEqual(["Dostawa", "/delivery"]);
      menu.unmount();
    }
    for (const roles of [["marketing"], ["support"], ["warehouse"], ["support", "warehouse"], [], null] as (Role[] | null)[]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(menu.text()).not.toContain("Dostawa");
      menu.unmount();
    }
  });

  it("links Ustawienia sklepu for admin only, marks it current on its page, and hides it while the staff member is unknown", async () => {
    const { wrapper: admin } = await mountMenu("/settings", ["support", "admin"]);
    expect(links(admin)).toContainEqual(["Ustawienia sklepu", "/settings"]);
    expect(current(admin)).toEqual(["Ustawienia sklepu|page"]);
    admin.unmount();
    for (const roles of [["marketing"], ["support"], ["warehouse"], [], null] as (Role[] | null)[]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(menu.text()).not.toContain("Ustawienia sklepu");
      menu.unmount();
    }
  });

  it("links the products, the new product, the imports (of products) and no orders for marketing", async () => {
    const { wrapper: menu } = await mountMenu("/", ["marketing"]);

    expect(links(menu)).toEqual([...WITHOUT_SYSTEM, ["Importy", "/imports"]].filter(([label]) => label !== "Lista zamówień" && label !== "Zgłoszenia" && label !== "Zwroty do wykonania" && label !== "Zwroty płatności" && label !== "Faktury" && label !== "Klienci"));
    expect(groupButtons(menu).map(([label]) => label)).toEqual(["Katalog", "Produkty", "Treści"]);
  });

  it("links the orders and the refunds to do but not the new product for support", async () => {
    const { wrapper: menu } = await mountMenu("/", ["support"]);

    expect(links(menu)).toEqual(WITHOUT_MARKETING.filter(([label]) => label !== "Dodaj produkt"));
  });

  it("links the list of the orders and the imports (of stock) but neither the refunds to do nor the new product for warehouse", async () => {
    const { wrapper: menu } = await mountMenu("/", ["warehouse"]);

    expect(links(menu)).toEqual(ADMIN_LINKS.filter(([label]) => label === "Importy" || WITHOUT_MARKETING.some(([kept]) => kept === label)).filter(([label]) => label !== "Dodaj produkt" && label !== "Zwroty do wykonania" && label !== "Zwroty płatności" && label !== "Faktury" && label !== "Klienci"));
  });

  it("links the refunds to do for a member with the role among others", async () => {
    const { wrapper: menu } = await mountMenu("/", ["marketing", "support"]);

    expect(links(menu)).toContainEqual(["Zwroty do wykonania", "/orders?refund=pending"]);
    expect(links(menu)).toContainEqual(["Dodaj produkt", "/products/new"]);
  });

  it("links the customers for admin and support, also among other roles, and for no other role", async () => {
    for (const roles of [["admin"], ["support"], ["marketing", "support"]] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(links(menu)).toContainEqual(["Klienci", "/customers"]);
      menu.unmount();
    }
    for (const roles of [["marketing"], ["warehouse"], []] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(menu.text()).not.toContain("Klienci");
      menu.unmount();
    }
  });

  it("links the invoices for admin and support, also among other roles, and for no other role", async () => {
    for (const roles of [["admin"], ["support"], ["warehouse", "support"]] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(links(menu)).toContainEqual(["Faktury", "/invoices"]);
      menu.unmount();
    }
    for (const roles of [["marketing"], ["warehouse"], []] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(menu.text()).not.toContain("Faktury");
      menu.unmount();
    }
  });

  it("links Promocje and Kody rabatowe for admin and marketing, also among other roles, and for no other role", async () => {
    for (const roles of [["admin"], ["marketing"], ["support", "marketing"]] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(links(menu)).toContainEqual(["Promocje", "/promotions"]);
      expect(links(menu)).toContainEqual(["Kody rabatowe", "/discount-codes"]);
      menu.unmount();
    }
    for (const roles of [["support"], ["warehouse"], ["support", "warehouse"], []] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(menu.text()).not.toContain("Promocje");
      expect(menu.text()).not.toContain("Kody rabatowe");
      expect(menu.findAll("[data-testid=menu-section]").map((section) => section.text())).not.toContain("Marketing");
      menu.unmount();
    }
  });

  it("links Opinie for admin and marketing, also among other roles, marks it current on its page, and for no other role", async () => {
    for (const roles of [["admin"], ["marketing"], ["warehouse", "marketing"]] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/reviews?status=all", roles);
      expect(links(menu)).toContainEqual(["Opinie", "/reviews"]);
      expect(current(menu)).toEqual(["Opinie|page"]);
      menu.unmount();
    }
    for (const roles of [["support"], ["warehouse"], ["support", "warehouse"], []] as Role[][]) {
      const { wrapper: menu } = await mountMenu("/", roles);
      expect(menu.text()).not.toContain("Opinie");
      menu.unmount();
    }
  });

  it("hides what needs a role until the staff member is known, and keeps what every staff member may read", async () => {
    const { wrapper: menu } = await mountMenu("/", null);

    expect(links(menu)).toEqual([
      ["Pulpit", "/"],
      ["Lista produktów", "/products"],
      ["Kategorie", "/categories"],
      ["Parametry filtrowalne", "/filterable-parameters"],
      ["Ceny", "/prices"],
      ["Stany magazynowe", "/inventory"],
      ["Magazyny", "/warehouses"],
      ["Przesunięcia", "/stock-transfers"],
    ]);
    expect(groupButtons(menu).map(([label]) => label)).toEqual(["Katalog", "Produkty"]);
  });

  it("shows the roles' items once the staff member loads", async () => {
    const { wrapper: menu } = await mountMenu("/", null);

    useAuthStore().staff = { id: "u1", username: "anna", roles: ["support"] };
    await flushPromises();

    expect(links(menu)).toContainEqual(["Zwroty do wykonania", "/orders?refund=pending"]);
  });
});

describe("AppMenu: the current item", () => {
  it.each([
    ["/", "Pulpit"],
    ["/products", "Lista produktów"],
    ["/products/0192f0c4", "Lista produktów"],
    ["/products/new", "Dodaj produkt"],
    ["/categories", "Kategorie"],
    ["/filterable-parameters", "Parametry filtrowalne"],
    ["/prices", "Ceny"],
    ["/inventory", "Stany magazynowe"],
    ["/warehouses", "Magazyny"],
    ["/stock-transfers", "Przesunięcia"],
    ["/stock-transfers/new", "Przesunięcia"],
    ["/stock-transfers/t1", "Przesunięcia"],
    ["/promotions", "Promocje"],
    ["/promotions/new", "Promocje"],
    ["/promotions/0192f0c4", "Promocje"],
    ["/discount-codes", "Kody rabatowe"],
    ["/discount-codes/new", "Kody rabatowe"],
    ["/discount-codes/0192f0c4", "Kody rabatowe"],
    ["/orders", "Lista zamówień"],
    ["/orders?status=paid", "Lista zamówień"],
    ["/orders/0192f0c4", "Lista zamówień"],
    ["/return-requests", "Zgłoszenia"],
    ["/return-requests?status=all", "Zgłoszenia"],
    ["/return-requests/0192f0c4", "Zgłoszenia"],
    ["/orders?refund=pending", "Zwroty do wykonania"],
    ["/orders?refund=overdue", "Zwroty do wykonania"],
    ["/payment-refunds", "Zwroty płatności"],
    ["/payment-refunds?state=completed", "Zwroty płatności"],
    ["/invoices", "Faktury"],
    ["/invoices?kind=correction", "Faktury"],
    ["/invoices/i-1", "Faktury"],
    ["/customers", "Klienci"],
    ["/customers?sort=name", "Klienci"],
    ["/customers/c-1", "Klienci"],
    ["/delivery", "Dostawa"],
    ["/delivery/new", "Dostawa"],
    ["/delivery/0192f0c4", "Dostawa"],
    ["/content/banners", "Banery"],
    ["/content/banners/b-1", "Banery"],
    ["/content/home-sections/new", "Sekcje strony głównej"],
    ["/content/pages/kontakt", "Strony informacyjne"],
    ["/system", "Stan systemu"],
    ["/exports", "Eksporty"],
    ["/staff", "Pracownicy"],
    ["/staff/6f1d0b8e", "Pracownicy"],
    ["/settings/login", "Ustawienia logowania"],
    ["/imports", "Importy"],
  ])("marks only %s as current: %s", async (path, label) => {
    const { wrapper: menu } = await mountMenu(path, ["admin"]);

    expect(current(menu)).toEqual([`${label}|page`]);
  });

  it("does not mark the dashboard as current anywhere but on /", async () => {
    for (const path of ["/products", "/orders", "/prices"]) {
      const { wrapper: menu } = await mountMenu(path, ["admin"]);
      expect(current(menu).filter((item) => item.startsWith("Pulpit"))).toEqual([]);
      menu.unmount();
    }
  });

  it("marks the list of the orders for warehouse, who has no item for the refunds, on /orders?refund=overdue", async () => {
    const { wrapper: menu } = await mountMenu("/orders?refund=overdue", ["warehouse"]);

    expect(current(menu)).toEqual(["Lista zamówień|page"]);
  });

  it("marks the list of the orders for warehouse, who has no item for the refunds, on /orders?refund=pending", async () => {
    const { wrapper: menu } = await mountMenu("/orders?refund=pending", ["warehouse"]);

    expect(current(menu)).toEqual(["Lista zamówień|page"]);
  });

  it("moves the mark when the route changes, also between the list and the refunds of the same path", async () => {
    const { wrapper: menu, router } = await mountMenu("/orders", ["admin"]);

    await router.push("/orders?refund=pending");
    expect(current(menu)).toEqual(["Zwroty do wykonania|page"]);

    await router.push("/orders");
    expect(current(menu)).toEqual(["Lista zamówień|page"]);
  });
});

describe("AppMenu: groups", () => {
  it("has every group collapsed on the dashboard and hides the links of a collapsed group", async () => {
    const { wrapper: menu } = await mountMenu("/", ["admin"]);

    expect(groupButtons(menu)).toEqual([
      ["Katalog", "false"],
      ["Produkty", "false"],
      ["Zamówienia", "false"],
      ["Raporty", "false"],
      ["Treści", "false"],
    ]);
    expect(menu.get("a[href='/prices']").isVisible()).toBe(false);
    expect(menu.get("a[href='/']").isVisible()).toBe(true);
    expect(menu.get("a[href='/promotions']").isVisible()).toBe(true);
  });

  it.each([
    ["/products/0192f0c4", ["true", "true", "false", "false", "false"]],
    ["/products/new", ["true", "true", "false", "false", "false"]],
    ["/prices", ["true", "false", "false", "false", "false"]],
    ["/inventory", ["true", "false", "false", "false", "false"]],
    ["/warehouses", ["true", "false", "false", "false", "false"]],
    ["/stock-transfers/t1", ["true", "false", "false", "false", "false"]],
    ["/orders/0192f0c4", ["false", "false", "true", "false", "false"]],
    ["/orders?refund=pending", ["false", "false", "true", "false", "false"]],
    ["/promotions", ["false", "false", "false", "false", "false"]],
    ["/reports/sales", ["false", "false", "false", "true", "false"]],
    ["/content/pages", ["false", "false", "false", "false", "true"]],
  ])("expands the groups of the current route on entering %s", async (path, expected) => {
    const { wrapper: menu } = await mountMenu(path, ["admin"]);

    expect(groupButtons(menu).map(([, expanded]) => expanded)).toEqual(expected);
  });

  it("shows the current item of an expanded group", async () => {
    const { wrapper: menu } = await mountMenu("/orders?refund=pending", ["admin"]);

    expect(menu.get("a[href='/orders?refund=pending']").isVisible()).toBe(true);
    expect(menu.get("a[href='/orders']").isVisible()).toBe(true);
  });

  it("toggles a group by its button, which controls the region of its items", async () => {
    const { wrapper: menu } = await mountMenu("/", ["admin"]);
    const button = menu.findAll("button").find((candidate) => candidate.text() === "Katalog");
    expect(button).toBeDefined();
    const controlled = menu.get(`#${button?.attributes("aria-controls")}`);
    expect(controlled.isVisible()).toBe(false);

    await button?.trigger("click");
    expect(button?.attributes("aria-expanded")).toBe("true");
    expect(controlled.isVisible()).toBe(true);
    expect(menu.get("a[href='/prices']").isVisible()).toBe(true);

    await button?.trigger("click");
    expect(button?.attributes("aria-expanded")).toBe("false");
    expect(controlled.isVisible()).toBe(false);
  });

  it("opens the group of a route the staff member navigates to", async () => {
    const { wrapper: menu, router } = await mountMenu("/", ["admin"]);

    await router.push("/orders");

    expect(groupButtons(menu).find(([label]) => label === "Zamówienia")?.[1]).toBe("true");
    expect(groupButtons(menu).find(([label]) => label === "Katalog")?.[1]).toBe("false");
  });

  it("does not collapse a group on its own when the staff member opened it and moves on inside it", async () => {
    const { wrapper: menu, router } = await mountMenu("/prices", ["admin"]);

    await router.push("/inventory");

    expect(groupButtons(menu).find(([label]) => label === "Katalog")?.[1]).toBe("true");
  });

  it("keeps the focus on a group button after toggling it", async () => {
    const { wrapper: menu } = await mountMenu("/", ["admin"]);
    const button = menu.get("button");
    (button.element as HTMLButtonElement).focus();

    await button.trigger("click");

    expect(document.activeElement).toBe(button.element);
  });
});

describe("AppMenu: choosing an item", () => {
  it("navigates by the link and tells the parent, which closes the drawer", async () => {
    const { wrapper: menu, router } = await mountMenu("/", ["admin"]);

    await menu.get("a[href='/promotions']").trigger("click");
    await flushPromises();

    expect(router.currentRoute.value.name).toBe("promotions");
    expect(menu.emitted("navigate")).toHaveLength(1);
  });

  it("tells the parent also when the item is the current one, so the drawer closes", async () => {
    const { wrapper: menu } = await mountMenu("/promotions", ["admin"]);

    await menu.get("a[href='/promotions']").trigger("click");

    expect(menu.emitted("navigate")).toHaveLength(1);
  });

  it("opens the list of the orders filtered by the refunds from the menu item", async () => {
    const { wrapper: menu, router } = await mountMenu("/orders", ["admin"]);

    await menu.get("a[href='/orders?refund=pending']").trigger("click");
    await flushPromises();

    expect(router.currentRoute.value.fullPath).toBe("/orders?refund=pending");
  });

  it.each([["/orders?refund=pending"], ["/orders"], ["/promotions"]])(
    "does not navigate again to the current location %s, only the parent is told",
    async (address) => {
      const { wrapper: menu, router } = await mountMenu(address, ["admin"]);
      const before = router.currentRoute.value;
      const push = vi.spyOn(router, "push");

      await menu.get(`a[href='${address}']`).trigger("click");
      await flushPromises();

      expect(router.currentRoute.value, "a forced navigation would give a new route object").toBe(before);
      expect(push).not.toHaveBeenCalledWith(expect.objectContaining({ force: true }));
      expect(menu.emitted("navigate")).toHaveLength(1);
    },
  );

  it.each([
    ["Ctrl", { ctrlKey: true }],
    ["Cmd", { metaKey: true }],
    ["Shift", { shiftKey: true }],
    ["Alt", { altKey: true }],
    ["the middle button", { button: 1 }],
  ])("leaves a click with %s to the browser: no navigation here and the drawer stays open", async (_name, init) => {
    const { wrapper: menu, router } = await mountMenu("/orders", ["admin"]);
    const before = router.currentRoute.value;
    // jsdom cannot follow a link: this stands in for the browser, after the handler of the menu has run.
    const stop = (event: Event) => event.preventDefault();
    document.addEventListener("click", stop);

    try {
      await menu.get("a[href='/promotions']").trigger("click", init);
      await menu.get("a[href='/orders']").trigger("click", init);
      await flushPromises();
    } finally {
      document.removeEventListener("click", stop);
    }

    expect(router.currentRoute.value).toBe(before);
    expect(menu.emitted("navigate")).toBeUndefined();
  });
});

describe("AppMenu: two menus at once (sidebar and drawer)", () => {
  it("gives every group region its own id, and a button controls the region of its own menu", async () => {
    const router = createTestRouter();
    await router.push("/orders");
    const pinia = createPinia();
    setActivePinia(pinia);
    useAuthStore().staff = { id: "u1", username: "anna", roles: ["admin"] };
    // The sidebar and the drawer are in one app, so one counter of the ids serves both.
    wrapper = mount(
      defineComponent({
        components: { AppMenu },
        template: '<div><AppMenu data-testid="sidebar" /><AppMenu data-testid="drawer" /></div>',
      }),
      { global: { plugins: [pinia, router] }, attachTo: document.body },
    );

    const ids = [...document.querySelectorAll("nav ul[id]")].map((list) => list.id);
    expect(ids).toHaveLength(10);
    expect(new Set(ids).size, "the ids are unique across both menus").toBe(10);
    for (const testId of ["sidebar", "drawer"]) {
      const menu = wrapper.get(`[data-testid=${testId}]`);
      const buttons = menu.findAll("button[aria-controls]");
      expect(buttons).toHaveLength(5);
      for (const button of buttons) {
        const region = document.getElementById(button.attributes("aria-controls") ?? "");
        expect(region, "the region exists").not.toBeNull();
        expect(menu.element.contains(region), "the region is in the same menu").toBe(true);
      }
    }
  });
});

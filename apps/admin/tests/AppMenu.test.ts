import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, describe, expect, it, vi } from "vitest";
import { defineComponent } from "vue";
import { createMemoryHistory, createRouter } from "vue-router";
import { reopenCount } from "@/composables/listMemory";
import AppMenu from "@/layout/AppMenu.vue";
import type { Permission } from "@/auth/permissions";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import { staffCan, staffWith } from "./staffAccess";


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
      { path: "/products/:id/edit", name: "product-edit", component: empty },
      { path: "/categories", name: "categories", component: empty },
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
      {
        path: "/roles",
        children: [
          { path: "", name: "roles", component: empty },
          { path: "new", name: "role-new", component: empty },
          { path: ":roleId", name: "role", component: empty },
          { path: ":roleId/edit", name: "role-edit", component: empty },
        ],
      },
      { path: "/settings/login", name: "login-settings", component: empty },
      {
        path: "/orders",
        children: [
          { path: "", name: "orders", component: empty, meta: { list: true } },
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
      { path: "/audit-log", name: "audit-log", component: empty },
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

/** Mounts the menu for staff with these default roles (`staffWith`), for this `/me`, or for an unknown staff member. */
async function mountMenu(path: string, who: readonly string[] | StaffMe | null) {
  const router = createTestRouter();
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  if (who !== null) {
    useAuthStore().staff = Array.isArray(who) ? staffWith(who) : (who as StaffMe);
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

const ALL_LINKS = [
  ["Pulpit", "/"],
  ["Produkty", "/products"],
  ["Kategorie", "/categories"],
  ["Parametry filtrowalne", "/filterable-parameters"],
  ["Opinie", "/reviews"],
  ["Magazyny", "/warehouses"],
  ["Stany magazynowe", "/inventory"],
  ["Przesunięcia", "/stock-transfers"],
  ["Lista zamówień", "/orders"],
  ["Zgłoszenia", "/return-requests"],
  ["Zwroty pieniędzy", "/orders?refund=pending"],
  ["Wpłaty do zwrotu", "/payment-refunds"],
  ["Faktury", "/invoices"],
  ["Klienci", "/customers"],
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
  ["Dziennik zmian", "/audit-log"],
  ["Metody dostawy", "/delivery"],
  ["Pracownicy", "/staff"],
  ["Role i uprawnienia", "/roles"],
  ["Zasady logowania", "/settings/login"],
];

// The permission each entry needs (docs/features/staff-rbac/spec.md, „Panel”); Pulpit is for every staff member.
const ENTRY_PERMISSIONS: [string[], Permission][] = [
  [["Produkty", "Kategorie", "Parametry filtrowalne"], "catalog.products.view"],
  [["Opinie"], "catalog.reviews.moderate"],
  [["Magazyny", "Stany magazynowe", "Przesunięcia"], "inventory.stock.view"],
  [["Lista zamówień"], "orders.view"],
  [["Zgłoszenia"], "returns.view"],
  [["Zwroty pieniędzy", "Wpłaty do zwrotu"], "finance.refunds.manage"],
  [["Faktury"], "finance.invoices.view"],
  [["Klienci"], "customers.view"],
  [["Sprzedaż"], "reports.sales.view"],
  [["Promocje"], "marketing.promotions.manage"],
  [["Kody rabatowe"], "marketing.discount_codes.manage"],
  [["Banery", "Sekcje strony głównej", "Strony informacyjne"], "marketing.content.manage"],
  [["Stan systemu"], "system.status.view"],
  [["Ustawienia sklepu"], "system.shop_settings.manage"],
  [["Dziennik zmian"], "system.audit.view"],
  [["Metody dostawy"], "system.delivery_methods.view"],
  [["Pracownicy", "Role i uprawnienia"], "staff.view"],
  [["Zasady logowania"], "staff.login_policy.manage"],
];

describe("AppMenu: structure and permissions", () => {
  it("is the navigation „Menu główne” with the sections Główne, Sklep, Marketing, System and Pracownicy i uprawnienia", async () => {
    const { wrapper: menu } = await mountMenu("/", ["admin"]);

    expect(menu.get("nav").attributes("aria-label")).toBe("Menu główne");
    expect(menu.findAll("[data-testid=menu-section]").map((section) => section.text())).toEqual(["Główne", "Sklep", "Marketing", "System", "Pracownicy i uprawnienia"]);
  });

  it("links everything for the superadministrator, with the groups Katalog, Magazyn, Zamówienia, Raporty and Treści", async () => {
    const { wrapper: menu } = await mountMenu("/", ["admin"]);

    expect(links(menu)).toEqual(ALL_LINKS);
    expect(groupButtons(menu).map(([label]) => label)).toEqual(["Katalog", "Magazyn", "Zamówienia", "Raporty", "Treści"]);
  });

  // Eksporty and Importy follow the types of CSV files (tested below): a permission may also allow an export.
  const CSV = ["Eksporty", "Importy"];

  it.each(ENTRY_PERMISSIONS)("links %s with the permission %s alone, and not without it", async (labels, permission) => {
    const { wrapper: allowed } = await mountMenu("/", staffCan(permission));
    expect(links(allowed).filter(([label]) => !CSV.includes(label!))).toEqual(ALL_LINKS.filter(([label]) => label === "Pulpit" || labels.includes(label!)));
    allowed.unmount();

    const others = ENTRY_PERMISSIONS.map(([, other]) => other).filter((other) => other !== permission);
    const { wrapper: without } = await mountMenu("/", staffCan(...others));
    for (const label of labels) {
      expect(links(without).map(([text]) => text)).not.toContain(label);
    }
  });

  it.each([
    ["Eksporty", ["orders.export", "catalog.products.export", "catalog.reviews.moderate", "reports.sales.view"]],
    ["Importy", ["catalog.products.import", "pricing.prices.import", "inventory.stock.import"]],
  ] as [string, Permission[]][])("links %s with any permission of a type of file, and not with view permissions only", async (label, permissions) => {
    for (const permission of permissions) {
      const { wrapper: menu } = await mountMenu("/", staffCan(permission));
      expect(links(menu).map(([text]) => text)).toContain(label);
      menu.unmount();
    }
    const { wrapper: menu } = await mountMenu("/", staffCan("orders.view", "catalog.products.view", "customers.view", "inventory.stock.view"));
    expect(links(menu).map(([text]) => text)).not.toContain(label);
  });

  it("links an entry for the permission among others, whatever role it came from", async () => {
    const { wrapper: menu } = await mountMenu("/", staffWith(["warehouse"], { permissions: ["finance.refunds.manage"] }));

    expect(links(menu)).toContainEqual(["Zwroty pieniędzy", "/orders?refund=pending"]);
    expect(links(menu)).toContainEqual(["Stany magazynowe", "/inventory"]);
  });

  it("offers only Pulpit while the staff member is unknown or has no permission, and no section but Główne", async () => {
    for (const who of [null, staffCan()]) {
      const { wrapper: menu } = await mountMenu("/", who);
      expect(links(menu)).toEqual([["Pulpit", "/"]]);
      expect(menu.findAll("[data-testid=menu-section]").map((section) => section.text())).toEqual(["Główne"]);
      menu.unmount();
    }
  });

  it("marks Role i uprawnienia current on the list, the details and the form of a role", async () => {
    for (const path of ["/roles", "/roles/r1", "/roles/new", "/roles/r1/edit"]) {
      const { wrapper: menu } = await mountMenu(path, ["admin"]);
      expect(current(menu)).toEqual(["Role i uprawnienia|page"]);
      menu.unmount();
    }
  });

  it("shows the entries of the permissions once the staff member loads", async () => {
    const { wrapper: menu } = await mountMenu("/", null);

    useAuthStore().staff = staffWith(["support"]);
    await flushPromises();

    expect(links(menu)).toContainEqual(["Zwroty pieniędzy", "/orders?refund=pending"]);
  });
});

describe("AppMenu: the current item", () => {
  it.each([
    ["/", "Pulpit"],
    ["/products", "Produkty"],
    ["/products/0192f0c4", "Produkty"],
    ["/products/new", "Produkty"],
    ["/products/0192f0c4/edit", "Produkty"],
    ["/categories", "Kategorie"],
    ["/filterable-parameters", "Parametry filtrowalne"],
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
    ["/orders?refund=pending", "Zwroty pieniędzy"],
    ["/orders?refund=overdue", "Zwroty pieniędzy"],
    ["/payment-refunds", "Wpłaty do zwrotu"],
    ["/payment-refunds?state=completed", "Wpłaty do zwrotu"],
    ["/invoices", "Faktury"],
    ["/invoices?kind=correction", "Faktury"],
    ["/invoices/i-1", "Faktury"],
    ["/customers", "Klienci"],
    ["/customers?sort=name", "Klienci"],
    ["/customers/c-1", "Klienci"],
    ["/delivery", "Metody dostawy"],
    ["/delivery/new", "Metody dostawy"],
    ["/delivery/0192f0c4", "Metody dostawy"],
    ["/content/banners", "Banery"],
    ["/content/banners/b-1", "Banery"],
    ["/content/home-sections/new", "Sekcje strony głównej"],
    ["/content/pages/kontakt", "Strony informacyjne"],
    ["/system", "Stan systemu"],
    ["/audit-log", "Dziennik zmian"],
    ["/audit-log?resourceType=promotion", "Dziennik zmian"],
    ["/exports", "Eksporty"],
    ["/staff", "Pracownicy"],
    ["/staff/6f1d0b8e", "Pracownicy"],
    ["/settings/login", "Zasady logowania"],
    ["/imports", "Importy"],
  ])("marks only %s as current: %s", async (path, label) => {
    const { wrapper: menu } = await mountMenu(path, ["admin"]);

    expect(current(menu)).toEqual([`${label}|page`]);
  });

  it("does not mark the dashboard as current anywhere but on /", async () => {
    for (const path of ["/products", "/orders", "/inventory"]) {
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
    expect(current(menu)).toEqual(["Zwroty pieniędzy|page"]);

    await router.push("/orders");
    expect(current(menu)).toEqual(["Lista zamówień|page"]);
  });
});

describe("AppMenu: groups", () => {
  it("has every group collapsed on the dashboard and hides the links of a collapsed group", async () => {
    const { wrapper: menu } = await mountMenu("/", ["admin"]);

    expect(groupButtons(menu)).toEqual([
      ["Katalog", "false"],
      ["Magazyn", "false"],
      ["Zamówienia", "false"],
      ["Raporty", "false"],
      ["Treści", "false"],
    ]);
    expect(menu.get("a[href='/inventory']").isVisible()).toBe(false);
    expect(menu.get("a[href='/']").isVisible()).toBe(true);
    expect(menu.get("a[href='/promotions']").isVisible()).toBe(true);
  });

  it.each([
    ["/products/0192f0c4", ["true", "false", "false", "false", "false"]],
    ["/products/new", ["true", "false", "false", "false", "false"]],
    ["/inventory", ["false", "true", "false", "false", "false"]],
    ["/warehouses", ["false", "true", "false", "false", "false"]],
    ["/stock-transfers/t1", ["false", "true", "false", "false", "false"]],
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
    expect(menu.get("a[href='/categories']").isVisible()).toBe(true);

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
    const { wrapper: menu, router } = await mountMenu("/products", ["admin"]);

    await router.push("/categories");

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

  it("F6: the item of the open list at its own address sends the list back to its first page, another item does not", async () => {
    window.scrollTo = vi.fn() as unknown as typeof window.scrollTo;
    const { wrapper: menu } = await mountMenu("/orders", ["admin"]);
    const before = reopenCount("orders");

    await menu.get("a[href='/promotions']").trigger("click");
    expect(reopenCount("orders")).toBe(before);

    await menu.get("a[href='/orders']").trigger("click");
    await flushPromises();
    expect(reopenCount("orders")).toBe(before + 1);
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
    useAuthStore().staff = staffWith(["admin"]);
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

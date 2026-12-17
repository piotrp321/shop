import { createPinia, setActivePinia } from "pinia";
import { describe, expect, it, vi } from "vitest";
import { createMemoryHistory } from "vue-router";
import type { Permission } from "@/auth/permissions";
import { createAppRouter } from "@/router";
import { useAuthStore } from "@/stores/auth";
import { staffCan } from "./staffAccess";

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: vi.fn().mockResolvedValue({ data: { items: [] }, response: { status: 200 } }) }) }));

/**
 * Every screen behind `screenGuard` (src/router/index.ts) and the one permission that opens it: a staff member with
 * only that permission gets in, one with every other permission of the table is sent to the dashboard, marked as
 * denied. A wrong key at a route (a typo, the key of another screen) fails one of the two. The screens of the table
 * are the routes of the router with `screenGuard`; the forms behind `formGuard` have their own tests.
 */
const SCREENS: [path: string, permission: Permission][] = [
  ["/products", "catalog.products.view"],
  ["/categories", "catalog.products.view"],
  ["/filterable-parameters", "catalog.products.view"],
  ["/promotions", "marketing.promotions.manage"],
  ["/discount-codes", "marketing.discount_codes.manage"],
  ["/inventory", "inventory.stock.view"],
  ["/warehouses", "inventory.stock.view"],
  ["/stock-transfers", "inventory.stock.view"],
  ["/system", "system.status.view"],
  ["/reports/sales", "reports.sales.view"],
  ["/exports", "catalog.products.export"],
  ["/imports", "catalog.products.import"],
  ["/orders", "orders.view"],
  ["/return-requests", "returns.view"],
  ["/reviews", "catalog.reviews.moderate"],
  ["/audit-log", "system.audit.view"],
  ["/payment-refunds", "finance.refunds.manage"],
  ["/invoices", "finance.invoices.view"],
  ["/customers", "customers.view"],
  ["/delivery", "system.delivery_methods.view"],
  ["/content/banners", "marketing.content.manage"],
  ["/settings", "system.shop_settings.manage"],
  ["/staff", "staff.view"],
  ["/roles", "staff.view"],
  ["/settings/login", "staff.login_policy.manage"],
];

const ALL = [...new Set(SCREENS.map(([, permission]) => permission))];
/** Permissions of the table that also open another screen: the sales report and the reviews are grids to export, so they open /exports. */
const ALSO_OPENS: Record<string, Permission[]> = { "/exports": ["reports.sales.view", "catalog.reviews.moderate"] };

function setup(permissions: Permission[]) {
  setActivePinia(createPinia());
  useAuthStore().staff = staffCan(...permissions);
  const history = createMemoryHistory();
  const router = createAppRouter({ getUser: vi.fn().mockResolvedValue({ expired: false }), signinRedirect: vi.fn() }, history);
  return { router, history };
}

describe("the screens of the router and the permission that opens each", () => {
  it.each(SCREENS)("opens %s for the permission %s only", async (path, permission) => {
    const { router, history } = setup([permission]);

    await router.push(path);

    expect(router.currentRoute.value.fullPath).toBe(path);
    expect(history.state.denied).toBeUndefined();
  });

  it.each(SCREENS)("sends %s to the dashboard, marked as denied, without %s", async (path, permission) => {
    const { router, history } = setup(ALL.filter((other) => other !== permission && !(ALSO_OPENS[path] ?? []).includes(other)));

    await router.push(path);

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });
});

import type { Permission } from "@/auth/permissions";
import type { StaffMe } from "@/stores/auth";

/**
 * Signed-in staff for tests, by the default role they have (the API's `DefaultStaffRoles`, copied here: the panel only
 * reads `/me`). `admin` is the superadministrator; `support`, `warehouse` and `marketing` are the accounts of the demo
 * that get the roles „Obsługa klienta”, „Magazyn” and „Marketing”.
 */
export type TestRole = "admin" | "support" | "warehouse" | "marketing";

const READ_COMMON: Permission[] = [
  "catalog.products.view",
  "catalog.products.export",
  "pricing.prices.view",
  "pricing.prices.export",
  "inventory.stock.view",
  "inventory.stock.export",
];

export const ROLE_PERMISSIONS: Record<Exclude<TestRole, "admin">, { id: string; name: string; permissions: Permission[] }> = {
  support: {
    id: "0193b5a0-0000-7000-8000-000000000002",
    name: "Obsługa klienta",
    permissions: [
      ...READ_COMMON,
      "orders.view",
      "orders.cancel",
      "orders.return",
      "orders.pending_payments.view",
      "orders.export",
      "orders.edit",
      "returns.view",
      "returns.decide",
      "returns.export",
      "customers.view",
      "customers.export",
      "finance.invoices.view",
      "finance.invoices.manage",
      "finance.refunds.manage",
      "finance.refunds.export",
      "system.delivery_methods.view",
    ],
  },
  warehouse: {
    id: "0193b5a0-0000-7000-8000-000000000003",
    name: "Magazyn",
    permissions: [
      ...READ_COMMON,
      "inventory.stock.change",
      "inventory.stock.import",
      "inventory.warehouses.manage",
      "orders.view",
      "orders.fulfil",
      "orders.restock",
      "returns.view",
      "system.delivery_methods.view",
    ],
  },
  marketing: {
    id: "0193b5a0-0000-7000-8000-000000000004",
    name: "Marketing",
    permissions: [
      ...READ_COMMON,
      "catalog.products.manage",
      "catalog.products.import",
      "catalog.categories.manage",
      "catalog.reviews.moderate",
      "marketing.promotions.manage",
      "marketing.promotions.export",
      "marketing.discount_codes.manage",
      "marketing.discount_codes.export",
      "marketing.content.manage",
    ],
  },
};

/** `/me` of a staff member with these default roles (none: no permissions at all) and, optionally, more permissions. */
export function staffWith(roles: readonly string[], extra: { permissions?: Permission[]; id?: string; username?: string } = {}): StaffMe {
  const superAdmin = roles.includes("admin");
  const granted = roles.filter((role): role is Exclude<TestRole, "admin"> => role in ROLE_PERMISSIONS).map((role) => ROLE_PERMISSIONS[role]);
  const permissions = [...new Set([...granted.flatMap((role) => role.permissions), ...(extra.permissions ?? [])])];
  return {
    id: extra.id ?? "u1",
    username: extra.username ?? "anna",
    superAdmin,
    roles: granted.map(({ id, name }) => ({ id, name })).sort((a, b) => a.name.localeCompare(b.name, "pl")),
    permissions,
  };
}

/** `/me` of a staff member with exactly these permissions and no role. */
export function staffCan(...permissions: Permission[]): StaffMe {
  return staffWith([], { permissions });
}

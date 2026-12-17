import type { StaffMe } from "@/stores/auth";

/**
 * The keys of the catalog of permissions the panel asks about (docs/features/staff-rbac/spec.md, „Katalog”; the catalog
 * itself is the API's `PermissionCatalog`). Only for typing the calls of `can`: what a key allows is decided by the API.
 */
export type Permission =
  | "catalog.products.view"
  | "catalog.products.manage"
  | "catalog.products.export"
  | "catalog.products.import"
  | "catalog.categories.manage"
  | "catalog.reviews.moderate"
  | "pricing.prices.view"
  | "pricing.prices.change"
  | "pricing.prices.export"
  | "pricing.prices.import"
  | "inventory.stock.view"
  | "inventory.stock.change"
  | "inventory.stock.export"
  | "inventory.stock.import"
  | "inventory.warehouses.manage"
  | "orders.view"
  | "orders.fulfil"
  | "orders.cancel"
  | "orders.return"
  | "orders.restock"
  | "orders.pending_payments.view"
  | "orders.export"
  | "orders.edit"
  | "returns.view"
  | "returns.decide"
  | "returns.export"
  | "customers.view"
  | "customers.export"
  | "finance.invoices.view"
  | "finance.invoices.manage"
  | "finance.refunds.manage"
  | "finance.refunds.export"
  | "marketing.promotions.manage"
  | "marketing.promotions.export"
  | "marketing.discount_codes.manage"
  | "marketing.discount_codes.export"
  | "marketing.content.manage"
  | "reports.sales.view"
  | "system.status.view"
  | "system.shop_settings.manage"
  | "system.delivery_methods.view"
  | "system.delivery_methods.manage"
  | "system.transfers.view_all"
  | "system.transfers.manage_all"
  | "system.audit.view"
  | "system.audit.export"
  | "staff.view"
  | "staff.roles.manage"
  | "staff.accounts.manage"
  | "staff.security.manage"
  | "staff.login_policy.manage";

type Staff = Pick<StaffMe, "superAdmin" | "permissions"> | null;

/**
 * Whether the signed-in staff member has the permission, as `/me` reports it (the superadministrator has every one). The
 * panel only hides menu items, routes and actions with it; the API checks the permission on every request.
 */
export function can(staff: Staff, permission: Permission): boolean {
  return staff !== null && (staff.superAdmin || staff.permissions.includes(permission));
}

/** Whether the account has any access to the panel: without it the shell shows only the „no access” state. */
export function hasAccess(staff: Staff): boolean {
  return staff !== null && (staff.superAdmin || staff.permissions.length > 0);
}

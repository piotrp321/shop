import type { StaffMe } from "@/stores/auth";

/**
 * What each role of the panel may see and do (the roles from `/me`). The panel only hides menu items, routes and actions
 * with it; the API checks the permission on every request, and `system` is `null` in `/admin/dashboard` for everyone else.
 */
const ALLOWED = {
  manageCategories: ["admin", "marketing"],
  manageProducts: ["admin", "marketing"],
  managePromotions: ["admin", "marketing"],
  manageDiscountCodes: ["admin", "marketing"],
  manageDelivery: ["admin"],
  manageShopSettings: ["admin"],
  changePrices: ["admin"],
  changeStock: ["admin", "warehouse"],
  viewOrders: ["admin", "support", "warehouse"],
  completeRefunds: ["admin", "support"],
  exportOrders: ["admin", "support"],
  viewCustomers: ["admin", "support"],
  manageInvoices: ["admin", "support"],
  viewSystem: ["admin"],
} as const satisfies Record<string, readonly string[]>;

function allows(staff: StaffMe | null, permission: keyof typeof ALLOWED): boolean {
  const roles: readonly string[] = ALLOWED[permission];
  return staff?.roles.some((role) => roles.includes(role)) ?? false;
}

export const canManageCategories = (staff: StaffMe | null): boolean => allows(staff, "manageCategories");
export const canManageProducts = (staff: StaffMe | null): boolean => allows(staff, "manageProducts");
export const canManagePromotions = (staff: StaffMe | null): boolean => allows(staff, "managePromotions");
export const canManageDiscountCodes = (staff: StaffMe | null): boolean => allows(staff, "manageDiscountCodes");
export const canManageDelivery = (staff: StaffMe | null): boolean => allows(staff, "manageDelivery");
/** „Ustawienia sklepu” (docs/features/invoicing/spec.md, C1). */
export const canManageShopSettings = (staff: StaffMe | null): boolean => allows(staff, "manageShopSettings");
export const canChangePrices = (staff: StaffMe | null): boolean => allows(staff, "changePrices");
export const canChangeStock = (staff: StaffMe | null): boolean => allows(staff, "changeStock");
export const canViewOrders = (staff: StaffMe | null): boolean => allows(staff, "viewOrders");
/** The menu item „Zwroty do wykonania” is theirs. */
export const canCompleteRefunds = (staff: StaffMe | null): boolean => allows(staff, "completeRefunds");
/** „Eksportuj CSV” of the list of orders (docs/features/admin-tools/spec.md, X2). */
export const canExportOrders = (staff: StaffMe | null): boolean => allows(staff, "exportOrders");
/** The menu item, the route and the link „Karta klienta”. */
export const canViewCustomers = (staff: StaffMe | null): boolean => allows(staff, "viewCustomers");
/** The invoices: their list, cards and actions, and the section „Faktury” of an order (docs/features/invoicing/spec.md, F16). */
export const canManageInvoices = (staff: StaffMe | null): boolean => allows(staff, "manageInvoices");
/** „Stan systemu”. */
export const canViewSystem = (staff: StaffMe | null): boolean => allows(staff, "viewSystem");

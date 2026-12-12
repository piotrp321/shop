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
  manageWarehouses: ["admin", "warehouse"],
  viewOrders: ["admin", "support", "warehouse"],
  completeRefunds: ["admin", "support"],
  exportProducts: ["admin", "marketing", "support", "warehouse"],
  exportPrices: ["admin", "marketing", "support", "warehouse"],
  exportStock: ["admin", "marketing", "support", "warehouse"],
  exportOrders: ["admin", "support"],
  exportCustomers: ["admin", "support"],
  exportPaymentRefunds: ["admin", "support"],
  exportReturnRequests: ["admin", "support"],
  exportPromotions: ["admin", "marketing"],
  exportDiscountCodes: ["admin", "marketing"],
  moderateReviews: ["admin", "marketing"],
  manageContent: ["admin", "marketing"],
  exportDeliveryMethods: ["admin"],
  exportWarehouses: ["admin", "marketing", "support", "warehouse"],
  exportSalesReport: ["admin"],
  viewAllExports: ["admin"],
  importPrices: ["admin"],
  importProducts: ["admin", "marketing"],
  importStock: ["admin", "warehouse"],
  viewAllImports: ["admin"],
  viewCustomers: ["admin", "support"],
  manageInvoices: ["admin", "support"],
  viewSystem: ["admin"],
  viewSales: ["admin"],
  manageStaffSecurity: ["admin"],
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
/** „Dodaj magazyn” and „Edytuj” of the warehouses (docs/features/warehouses/spec.md, P1); every staff member reads the list. */
export const canManageWarehouses = (staff: StaffMe | null): boolean => allows(staff, "manageWarehouses");
export const canViewOrders = (staff: StaffMe | null): boolean => allows(staff, "viewOrders");
/** The menu item „Zwroty do wykonania” is theirs. */
export const canCompleteRefunds = (staff: StaffMe | null): boolean => allows(staff, "completeRefunds");
/** „Eksportuj CSV” of a list (docs/features/csv-transfer/spec.md, U2): products, prices and stock for every role. */
export const canExportProducts = (staff: StaffMe | null): boolean => allows(staff, "exportProducts");
export const canExportPrices = (staff: StaffMe | null): boolean => allows(staff, "exportPrices");
export const canExportStock = (staff: StaffMe | null): boolean => allows(staff, "exportStock");
/** The orders hold personal data: admin and support only. */
export const canExportOrders = (staff: StaffMe | null): boolean => allows(staff, "exportOrders");
export const canExportCustomers = (staff: StaffMe | null): boolean => allows(staff, "exportCustomers");
export const canExportPaymentRefunds = (staff: StaffMe | null): boolean => allows(staff, "exportPaymentRefunds");
export const canExportReturnRequests = (staff: StaffMe | null): boolean => allows(staff, "exportReturnRequests");
export const canExportPromotions = (staff: StaffMe | null): boolean => allows(staff, "exportPromotions");
/** „Opinie” (docs/features/reviews/spec.md, D5): the list, its decisions and its CSV export. */
export const canModerateReviews = (staff: StaffMe | null): boolean => allows(staff, "moderateReviews");
/** „Treści” (docs/features/content/spec.md): banners, sections of the home page and information pages. */
export const canManageContent = (staff: StaffMe | null): boolean => allows(staff, "manageContent");
export const canExportDiscountCodes = (staff: StaffMe | null): boolean => allows(staff, "exportDiscountCodes");
export const canExportDeliveryMethods = (staff: StaffMe | null): boolean => allows(staff, "exportDeliveryMethods");
export const canExportWarehouses = (staff: StaffMe | null): boolean => allows(staff, "exportWarehouses");
/** The filter „Autor” of „Eksporty”: the administrator sees the jobs of everyone, the others only their own. */
export const canViewAllExports = (staff: StaffMe | null): boolean => allows(staff, "viewAllExports");
/** „Nowy import” of prices (docs/features/csv-transfer/spec.md, U2): only the administrator changes prices. */
export const canImportPrices = (staff: StaffMe | null): boolean => allows(staff, "importPrices");
/** „Nowy import” of products: the roles that change products. */
export const canImportProducts = (staff: StaffMe | null): boolean => allows(staff, "importProducts");
/** „Nowy import” of stock (U2): the roles that correct it. */
export const canImportStock = (staff: StaffMe | null): boolean => allows(staff, "importStock");
/** The filter „Autor” of „Importy”: the administrator sees the jobs of everyone, the others only their own. */
export const canViewAllImports = (staff: StaffMe | null): boolean => allows(staff, "viewAllImports");
/** The menu item, the route and the link „Karta klienta”. */
export const canViewCustomers = (staff: StaffMe | null): boolean => allows(staff, "viewCustomers");
/** The invoices: their list, cards and actions, and the section „Faktury” of an order (docs/features/invoicing/spec.md, F16). */
export const canManageInvoices = (staff: StaffMe | null): boolean => allows(staff, "manageInvoices");
/** „Stan systemu”. */
export const canViewSystem = (staff: StaffMe | null): boolean => allows(staff, "viewSystem");
/** „Pracownicy” and „Ustawienia logowania”: the staff accounts, their TOTP and the global requirement of TOTP (docs/features/admin-totp/spec.md, T9). */
export const canManageStaffSecurity = (staff: StaffMe | null): boolean => allows(staff, "manageStaffSecurity");
/** „Raporty → Sprzedaż” and its CSV export (docs/features/sales-reports/spec.md). */
export const canViewSales = (staff: StaffMe | null): boolean => allows(staff, "viewSales");
export const canExportSalesReport = (staff: StaffMe | null): boolean => allows(staff, "exportSalesReport");

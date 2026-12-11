import { describe, expect, it } from "vitest";
import * as permissions from "@/auth/permissions";
import type { StaffMe } from "@/stores/auth";

const staff = (roles: StaffMe["roles"]): StaffMe => ({ id: "u1", username: "anna", roles });

// Who may do what (docs/features/admin-*/spec.md); every role that is not listed may not.
const ALLOWED: Record<keyof typeof permissions, StaffMe["roles"]> = {
  canManageCategories: ["admin", "marketing"],
  canManageProducts: ["admin", "marketing"],
  canManagePromotions: ["admin", "marketing"],
  canManageDiscountCodes: ["admin", "marketing"],
  canManageDelivery: ["admin"],
  canManageShopSettings: ["admin"],
  canChangePrices: ["admin"],
  canChangeStock: ["admin", "warehouse"],
  canManageWarehouses: ["admin", "warehouse"],
  canViewOrders: ["admin", "support", "warehouse"],
  canCompleteRefunds: ["admin", "support"],
  canExportProducts: ["admin", "marketing", "support", "warehouse"],
  canExportPrices: ["admin", "marketing", "support", "warehouse"],
  canExportStock: ["admin", "marketing", "support", "warehouse"],
  canExportOrders: ["admin", "support"],
  canExportCustomers: ["admin", "support"],
  canExportPaymentRefunds: ["admin", "support"],
  canExportReturnRequests: ["admin", "support"],
  canExportPromotions: ["admin", "marketing"],
  canExportDiscountCodes: ["admin", "marketing"],
  canModerateReviews: ["admin", "marketing"],
  canManageContent: ["admin", "marketing"],
  canExportDeliveryMethods: ["admin"],
  canExportWarehouses: ["admin", "marketing", "support", "warehouse"],
  canViewAllExports: ["admin"],
  canImportPrices: ["admin"],
  canImportProducts: ["admin", "marketing"],
  canImportStock: ["admin", "warehouse"],
  canViewAllImports: ["admin"],
  canViewCustomers: ["admin", "support"],
  canManageInvoices: ["admin", "support"],
  canViewSystem: ["admin"],
  canManageStaffSecurity: ["admin"],
  canViewSales: ["admin"],
  canExportSalesReport: ["admin"],
};
const ROLES: StaffMe["roles"] = ["admin", "marketing", "support", "warehouse"];

describe.each(Object.entries(ALLOWED))("%s", (name, allowed) => {
  const can = permissions[name as keyof typeof permissions];

  it.each(ROLES)("answers for the role %s alone and among other roles", (role) => {
    expect(can(staff([role]))).toBe(allowed.includes(role));
    expect(can(staff([...ROLES.filter((other) => !allowed.includes(other)), role]))).toBe(allowed.includes(role));
  });

  it("is false without roles and while the staff member is unknown", () => {
    expect(can(staff([]))).toBe(false);
    expect(can(null)).toBe(false);
  });
});

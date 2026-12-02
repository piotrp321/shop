import type { StaffMe } from "@/stores/auth";

/**
 * Whether the staff member may read and change discount codes (admin or marketing, the roles from `/me`). It only hides
 * the menu item, the routes and the actions; the API checks the permission on every request.
 */
export function canManageDiscountCodes(staff: StaffMe | null): boolean {
  return staff?.roles.some((role) => role === "admin" || role === "marketing") ?? false;
}

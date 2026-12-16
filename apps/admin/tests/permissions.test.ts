import { describe, expect, it } from "vitest";
import { can, hasAccess } from "@/auth/permissions";
import { staffCan, staffWith } from "./staffAccess";

describe("can", () => {
  it("answers from the permissions of /me, whatever role they came from", () => {
    const staff = staffCan("orders.view", "orders.export");

    expect(can(staff, "orders.view")).toBe(true);
    expect(can(staff, "orders.export")).toBe(true);
    expect(can(staff, "orders.cancel")).toBe(false);
  });

  it("gives the superadministrator every permission, also without any in /me", () => {
    const superAdmin = staffWith(["admin"]);

    expect(superAdmin.permissions).toEqual([]);
    expect(can(superAdmin, "staff.roles.manage")).toBe(true);
    expect(can(superAdmin, "system.status.view")).toBe(true);
  });

  it("does not read role names: a role called like a permission grants nothing", () => {
    const staff = { ...staffCan(), roles: [{ id: "r1", name: "staff.roles.manage" }] };

    expect(can(staff, "staff.roles.manage")).toBe(false);
  });

  it("is false while the staff member is unknown", () => {
    expect(can(null, "orders.view")).toBe(false);
  });
});

describe("hasAccess", () => {
  it("is true with any permission and for the superadministrator", () => {
    expect(hasAccess(staffCan("customers.view"))).toBe(true);
    expect(hasAccess(staffWith(["admin"]))).toBe(true);
  });

  it("is false with roles that grant nothing and while the staff member is unknown", () => {
    const emptyRole = { ...staffCan(), roles: [{ id: "r1", name: "Pusta" }] };
    expect(hasAccess(emptyRole)).toBe(false);
    expect(hasAccess(null)).toBe(false);
  });
});

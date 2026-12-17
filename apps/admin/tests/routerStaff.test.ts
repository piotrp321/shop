import { createPinia, setActivePinia } from "pinia";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory } from "vue-router";
import type { Permission } from "@/auth/permissions";
import { createAppRouter } from "@/router";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import { staffCan, staffWith } from "./staffAccess";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

function setup(staff: StaffMe) {
  setActivePinia(createPinia());
  useAuthStore().staff = staff;
  const userManager = {
    getUser: vi.fn().mockResolvedValue({ expired: false }),
    signinRedirect: vi.fn().mockResolvedValue(undefined),
  };
  const history = createMemoryHistory();
  return { router: createAppRouter(userManager, history), history };
}

const ROLE = "0193b5a0-0000-7000-8000-000000000002";

// docs/features/staff-rbac/spec.md, „Panel”: the screens of the section „Pracownicy i uprawnienia” and their permission.
const SCREENS: [string, string, Permission][] = [
  ["/staff", "staff", "staff.view"],
  ["/staff/6f1d0b8e-6b0e-4c1a-9a43-2f0c4b0e8d11", "staff-member", "staff.view"],
  ["/roles", "roles", "staff.view"],
  [`/roles/${ROLE}`, "role", "staff.view"],
  ["/settings/login", "login-settings", "staff.login_policy.manage"],
];

// The form of a role: who may only read the roles goes back to their list.
const FORMS: [string, string][] = [
  ["/roles/new", "role-new"],
  [`/roles/${ROLE}/edit`, "role-edit"],
];

describe("staff, roles and login settings route guards", () => {
  beforeEach(() => {
    mocks.get.mockReset();
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 503 } });
  });

  it.each(SCREENS)("opens %s for the superadministrator and with %s", async (path, name, permission) => {
    for (const staff of [staffWith(["admin"]), staffCan(permission)]) {
      const { router, history } = setup(staff);

      await router.push(path);

      expect(router.currentRoute.value.name).toBe(name);
      expect(history.state.denied).toBeUndefined();
    }
  });

  it.each(SCREENS)("sends %s without %s to the dashboard, marked as denied, whatever the roles", async (path, _name, permission) => {
    const otherStaffPermissions = (["staff.view", "staff.security.manage", "staff.login_policy.manage", "staff.roles.manage"] as Permission[]).filter((key) => key !== permission);
    for (const staff of [staffWith(["support", "warehouse", "marketing"]), staffCan(), staffCan(...otherStaffPermissions)]) {
      const { router, history } = setup(staff);

      await router.push(path);

      expect(router.currentRoute.value.name).toBe("dashboard");
      expect(history.state.denied).toBe(true);
    }
  });

  it("opens the form of a new account with staff.accounts.manage and sends who may only read the staff to their list", async () => {
    const { router: manager } = setup(staffCan("staff.view", "staff.accounts.manage"));
    await manager.push("/staff/new");
    expect(manager.currentRoute.value.name).toBe("staff-new");

    const { router: reader } = setup(staffCan("staff.view", "staff.roles.manage"));
    await reader.push("/staff/new");
    expect(reader.currentRoute.value.name).toBe("staff");
  });

  it.each(FORMS)("opens %s with staff.roles.manage and sends who may only read the roles to their list", async (path, name) => {
    const { router: manager } = setup(staffCan("staff.view", "staff.roles.manage"));
    await manager.push(path);
    expect(manager.currentRoute.value.name).toBe(name);

    const { router: reader } = setup(staffCan("staff.view"));
    await reader.push(path);
    expect(reader.currentRoute.value.name).toBe("roles");
  });
});

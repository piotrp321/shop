import { createPinia, setActivePinia } from "pinia";
import { describe, expect, it, vi } from "vitest";
import { createMemoryHistory } from "vue-router";
import { staffCan, staffWith } from "./staffAccess";
import { createAppRouter } from "@/router";
import type { StaffMe } from "@/stores/auth";
import { useAuthStore } from "@/stores/auth";

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: vi.fn() }) }));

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

describe("audit log route guard", () => {
  it.each([[staffWith(["admin"])], [staffCan("system.audit.view")]])("lets a staff member with system.audit.view open /audit-log", async (staff) => {
    const { router, history } = setup(staff);

    await router.push("/audit-log?resourceType=promotion");

    expect(router.currentRoute.value.name).toBe("audit-log");
    expect(router.currentRoute.value.query.resourceType).toBe("promotion");
    expect(history.state.denied).toBeUndefined();
  });

  it.each([[staffWith(["support"])], [staffCan("system.audit.export")]])("sends a staff member without system.audit.view to the dashboard, marked as denied", async (staff) => {
    const { router, history } = setup(staff);

    await router.push("/audit-log");

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });
});

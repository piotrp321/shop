import { createPinia, setActivePinia } from "pinia";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory } from "vue-router";
import { createAppRouter } from "@/router";
import { type StaffMe, useAuthStore } from "@/stores/auth";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

function setup(roles: StaffMe["roles"]) {
  setActivePinia(createPinia());
  useAuthStore().staff = { id: "u1", username: "anna", roles };
  const userManager = {
    getUser: vi.fn().mockResolvedValue({ expired: false }),
    signinRedirect: vi.fn().mockResolvedValue(undefined),
  };
  const history = createMemoryHistory();
  return { router: createAppRouter(userManager, history), history };
}

// docs/features/admin-totp/spec.md, T9: the staff and the login settings are the admin's only.
const ROUTES: [string, string][] = [
  ["/staff", "staff"],
  ["/staff/6f1d0b8e-6b0e-4c1a-9a43-2f0c4b0e8d11", "staff-member"],
  ["/settings/login", "login-settings"],
];

describe("staff and settings route guard", () => {
  beforeEach(() => {
    mocks.get.mockReset();
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 503 } });
  });

  it.each(ROUTES)("lets admin open %s", async (path, name) => {
    const { router, history } = setup(["admin"]);

    await router.push(path);

    expect(router.currentRoute.value.name).toBe(name);
    expect(history.state.denied).toBeUndefined();
  });

  it.each(ROUTES.flatMap(([path]) => [["support", "warehouse", "marketing"], []].map((roles) => [path, roles] as [string, StaffMe["roles"]])))(
    "sends %s with the roles %j to the dashboard, marked as denied",
    async (path, roles) => {
      const { router, history } = setup(roles);

      await router.push(path);

      expect(router.currentRoute.value.name).toBe("dashboard");
      expect(history.state.denied).toBe(true);
    },
  );
});

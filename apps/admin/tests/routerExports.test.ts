import { createPinia, setActivePinia } from "pinia";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory } from "vue-router";
import { createAppRouter } from "@/router";
import { type StaffMe, useAuthStore } from "@/stores/auth";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

function setup(roles: StaffMe["roles"] | null) {
  setActivePinia(createPinia());
  if (roles !== null) {
    useAuthStore().staff = { id: "u1", username: "anna", roles };
  }
  const userManager = {
    getUser: vi.fn().mockResolvedValue({ expired: false }),
    signinRedirect: vi.fn().mockResolvedValue(undefined),
  };
  const history = createMemoryHistory();
  return { router: createAppRouter(userManager, history), history };
}

describe("exports route guard", () => {
  // No return value: vitest would call the returned mock as a cleanup hook after each test.
  beforeEach(() => {
    mocks.get.mockReset();
    // The view reads its list; the guard is what is tested.
    mocks.get.mockResolvedValue({ data: { items: [], nextCursor: null }, response: { status: 200 } });
  });

  it.each([[["admin"]], [["marketing"]], [["support"]], [["warehouse"]]] as [StaffMe["roles"]][])("lets %j open /exports", async (roles) => {
    const { router, history } = setup(roles);

    await router.push("/exports");

    expect(router.currentRoute.value.name).toBe("exports");
    expect(history.state.denied).toBeUndefined();
  });

  it("sends a staff member without a role to the dashboard, marked as denied", async () => {
    const { router, history } = setup([]);

    await router.push("/exports");

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });

  it("lets the route through when /me cannot be read: the API checks the access", async () => {
    const { router } = setup(null);
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 500 } });

    await router.push("/exports");

    expect(router.currentRoute.value.name).toBe("exports");
  });
});

describe("imports route guard", () => {
  beforeEach(() => {
    mocks.get.mockReset();
    mocks.get.mockResolvedValue({ data: { items: [], nextCursor: null }, response: { status: 200 } });
  });

  it("lets the administrator and the warehouse open /imports and sends a role that may import nothing to the dashboard", async () => {
    const admin = setup(["admin"]);
    await admin.router.push("/imports");
    expect(admin.router.currentRoute.value.name).toBe("imports");

    const warehouse = setup(["warehouse"]);
    await warehouse.router.push("/imports");
    expect(warehouse.router.currentRoute.value.name).toBe("imports");

    const support = setup(["support"]);
    await support.router.push("/imports");
    expect(support.router.currentRoute.value.name).toBe("dashboard");
    expect(support.history.state.denied).toBe(true);
  });
});

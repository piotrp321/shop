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

describe("reviews route guard", () => {
  beforeEach(() => {
    mocks.get.mockReset();
  });

  it.each([[["admin"]], [["marketing"]], [["warehouse", "marketing"]]] as [StaffMe["roles"]][])("lets %j open /reviews", async (roles) => {
    const { router, history } = setup(roles);

    await router.push("/reviews?status=all");

    expect(router.currentRoute.value.name).toBe("reviews");
    expect(router.currentRoute.value.query.status).toBe("all");
    expect(history.state.denied).toBeUndefined();
  });

  it.each([[["support"]], [["warehouse"]], [[]]] as [StaffMe["roles"]][])("sends %j to the dashboard, marked as denied", async (roles) => {
    const { router, history } = setup(roles);

    await router.push("/reviews");

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });

  it("reads the roles from the API when the staff member is not loaded yet", async () => {
    const { router, history } = setup(null);
    mocks.get.mockResolvedValue({ data: { id: "u1", username: "anna", roles: ["warehouse"] }, response: { status: 200 } });

    await router.push("/reviews");

    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/me");
    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });

  it("lets the route through when /me cannot be read: the API refuses the others and the view says so", async () => {
    const { router, history } = setup(null);
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 500 } });

    await router.push("/reviews");

    expect(router.currentRoute.value.name).toBe("reviews");
    expect(history.state.denied).toBeUndefined();
  });
});

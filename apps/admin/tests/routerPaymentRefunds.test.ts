import { createPinia, setActivePinia } from "pinia";
import { staffWith } from "./staffAccess";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory } from "vue-router";
import { createAppRouter } from "@/router";
import { useAuthStore } from "@/stores/auth";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

function setup(roles: string[] | null) {
  setActivePinia(createPinia());
  if (roles !== null) {
    useAuthStore().staff = staffWith(roles);
  }
  const userManager = {
    getUser: vi.fn().mockResolvedValue({ expired: false }),
    signinRedirect: vi.fn().mockResolvedValue(undefined),
  };
  const history = createMemoryHistory();
  return { router: createAppRouter(userManager, history), history };
}

describe("payment refunds route guard", () => {
  beforeEach(() => {
    mocks.get.mockReset();
  });

  it.each([[["admin"]], [["support"]], [["marketing", "support"]]] as [string[]][])("lets %j open /payment-refunds", async (roles) => {
    const { router, history } = setup(roles);

    await router.push("/payment-refunds?state=completed");

    expect(router.currentRoute.value.name).toBe("payment-refunds");
    expect(router.currentRoute.value.query.state).toBe("completed");
    expect(history.state.denied).toBeUndefined();
  });

  it.each([[["marketing"]], [["warehouse"]], [[]]] as [string[]][])("sends %j to the dashboard, marked as denied", async (roles) => {
    const { router, history } = setup(roles);

    await router.push("/payment-refunds");

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });

  it("reads the roles from the API when the staff member is not loaded yet", async () => {
    const { router, history } = setup(null);
    mocks.get.mockResolvedValue({ data: staffWith(["warehouse"]), response: { status: 200 } });

    await router.push("/payment-refunds");

    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/me");
    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });

  it("lets the route through when /me cannot be read: the API refuses the others and the view says so", async () => {
    const { router, history } = setup(null);
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 500 } });

    await router.push("/payment-refunds");

    expect(router.currentRoute.value.name).toBe("payment-refunds");
    expect(history.state.denied).toBeUndefined();
  });
});

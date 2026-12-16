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

describe("invoice routes guard", () => {
  beforeEach(() => {
    mocks.get.mockReset();
  });

  it.each(["admin", "support"] as const)("lets %s open the list and the card of a document", async (role) => {
    const { router, history } = setup([role]);

    await router.push("/invoices");
    expect(router.currentRoute.value.name).toBe("invoices");

    await router.push("/invoices/i-1");
    expect(router.currentRoute.value.name).toBe("invoice");
    expect(router.currentRoute.value.params.invoiceId).toBe("i-1");
    expect(history.state.denied).toBeUndefined();
  });

  it.each([[["warehouse"]], [["marketing"]], [[]]] as [string[]][])("sends %j from /invoices to the dashboard, marked as denied", async (roles) => {
    const { router, history } = setup(roles);

    await router.push("/invoices");

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(router.currentRoute.value.path).toBe("/");
    expect(history.state.denied).toBe(true);
  });

  it("sends warehouse from /invoices/:id to the dashboard, marked as denied", async () => {
    const { router, history } = setup(["warehouse"]);

    await router.push("/invoices/i-1");

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });

  it("reads the roles from the API when the staff member is not loaded yet", async () => {
    const { router, history } = setup(null);
    mocks.get.mockResolvedValue({ data: staffWith(["warehouse"]), response: { status: 200 } });

    await router.push("/invoices");

    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/me");
    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });

  it("lets the route through when /me cannot be read: the API checks the access and the view shows the 403", async () => {
    const { router, history } = setup(null);
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 500 } });

    await router.push("/invoices/i-1");

    expect(router.currentRoute.value.name).toBe("invoice");
    expect(history.state.denied).toBeUndefined();
  });
});

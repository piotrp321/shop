import { createPinia, setActivePinia } from "pinia";
import { staffCan, staffWith } from "./staffAccess";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory } from "vue-router";
import { createAppRouter } from "@/router";
import { useAuthStore } from "@/stores/auth";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

const PATHS = ["/delivery", "/delivery/new", "/delivery/0192f0c4"];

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
  return { router: createAppRouter(userManager, history), history, userManager };
}

describe("delivery route guard", () => {
  beforeEach(() => {
    mocks.get.mockReset();
  });

  it.each(PATHS)("lets admin open %s", async (path) => {
    const { router, history } = setup(["admin"]);

    await router.push(path);

    expect(router.currentRoute.value.path).toBe(path);
    expect(history.state.denied).toBeUndefined();
  });

  it("names the routes of the list, of the new method and of a method", async () => {
    const { router } = setup(["admin"]);

    await router.push("/delivery");
    expect(router.currentRoute.value.name).toBe("delivery");
    await router.push("/delivery/new");
    expect(router.currentRoute.value.name).toBe("delivery-method-new");
    await router.push("/delivery/0192f0c4");
    expect(router.currentRoute.value.name).toBe("delivery-method");
    expect(router.currentRoute.value.params.id).toBe("0192f0c4");
  });

  it.each(PATHS.flatMap((path) => [[["marketing"], path], [[], path]] as [string[], string][]))(
    "sends %j from %s to the dashboard, marked as denied",
    async (roles, path) => {
      const { router, history } = setup(roles);

      await router.push(path);

      expect(router.currentRoute.value.name).toBe("dashboard");
      expect(history.state.denied).toBe(true);
    },
  );

  it.each(["support", "warehouse"])("lets %s see the list but sends them from the form of a method back to the list", async (role) => {
    const { router } = setup([role]);

    await router.push("/delivery");
    expect(router.currentRoute.value.name).toBe("delivery");
    await router.push("/delivery/new");
    expect(router.currentRoute.value.name).toBe("delivery");
    await router.push("/delivery/0192f0c4");
    expect(router.currentRoute.value.name).toBe("delivery");
  });

  it("opens the form of a method to the permission to manage the methods", async () => {
    setActivePinia(createPinia());
    useAuthStore().staff = staffCan("system.delivery_methods.view", "system.delivery_methods.manage");
    const router = createAppRouter({ getUser: vi.fn().mockResolvedValue({ expired: false }), signinRedirect: vi.fn() }, createMemoryHistory());

    await router.push("/delivery/new");

    expect(router.currentRoute.value.name).toBe("delivery-method-new");
  });

  it("reads the roles from the API when the staff member is not loaded yet", async () => {
    const { router, history } = setup(null);
    mocks.get.mockResolvedValue({ data: staffWith(["marketing"]), response: { status: 200 } });

    await router.push("/delivery");

    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/me");
    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });

  it("lets the route through when /me cannot be read: the API refuses the others and the view says so", async () => {
    const { router, history } = setup(null);
    mocks.get.mockResolvedValue({ data: undefined, response: { status: 500 } });

    await router.push("/delivery");

    expect(router.currentRoute.value.name).toBe("delivery");
    expect(history.state.denied).toBeUndefined();
  });

  it("protects the routes like every other: without a session the user is sent to sign in", async () => {
    const { router, userManager } = setup(["admin"]);
    userManager.getUser.mockResolvedValue(null);

    await router.push("/delivery");

    expect(userManager.signinRedirect).toHaveBeenCalledWith({ state: { returnTo: "/delivery" } });
    expect(router.currentRoute.value.name).not.toBe("delivery");
  });
});

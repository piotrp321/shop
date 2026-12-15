import { createPinia, setActivePinia } from "pinia";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { clearLoginProblem, loginProblem } from "@/auth/loginProblem";
import { FORBIDDEN_RELOAD_INTERVAL_MS, useAuthStore } from "@/stores/auth";
import { staffCan, staffWith } from "./staffAccess";

const mocks = vi.hoisted(() => ({
  get: vi.fn(),
  signoutRedirect: vi.fn(),
}));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));
vi.mock("@/auth/userManager", () => ({ getUserManager: () => ({ signoutRedirect: mocks.signoutRedirect }) }));

const staff = staffWith(["support"], { username: "support" });

describe("auth store", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    clearLoginProblem();
    mocks.get.mockReset();
    mocks.signoutRedirect.mockReset().mockResolvedValue(undefined);
  });

  it("starts without a staff member", () => {
    expect(useAuthStore().staff).toBeNull();
  });

  it("loads the staff member and the roles from GET /api/v1/admin/me", async () => {
    mocks.get.mockResolvedValue({ data: staff, response: { status: 200 } });
    const store = useAuthStore();

    await store.load();

    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/me");
    expect(store.staff).toEqual(staff);
    expect(store.error).toBeNull();
  });

  it("keeps no staff member and sets an error when the API fails", async () => {
    mocks.get.mockResolvedValue({ error: { status: 503 }, response: { status: 503 } });
    const store = useAuthStore();

    await store.load();

    expect(store.staff).toBeNull();
    expect(store.error).not.toBeNull();
  });

  it("sets an error when the request itself fails", async () => {
    mocks.get.mockRejectedValue(new TypeError("Failed to fetch"));
    const store = useAuthStore();

    await store.load();

    expect(store.staff).toBeNull();
    expect(store.error).not.toBeNull();
  });

  it("logs out through signoutRedirect", async () => {
    const store = useAuthStore();

    await store.logout();

    expect(mocks.signoutRedirect).toHaveBeenCalledTimes(1);
  });

  it("is signing out from the moment the redirect starts, and not any more when it fails", async () => {
    const store = useAuthStore();
    expect(store.signingOut).toBe(false);
    let fail!: (reason: Error) => void;
    mocks.signoutRedirect.mockReturnValue(new Promise((_resolve, reject) => (fail = reject)));

    const loggingOut = store.logout();
    expect(store.signingOut).toBe(true);

    fail(new Error("Keycloak unreachable"));
    await loggingOut;
    expect(store.signingOut).toBe(false);
  });

  it("reports a problem and does not throw when the sign-out redirect fails", async () => {
    mocks.signoutRedirect.mockRejectedValue(new Error("Keycloak unreachable"));
    const store = useAuthStore();

    await expect(store.logout()).resolves.toBeUndefined();

    expect(store.logoutFailed).toBe(true);
    expect(loginProblem.value).toContain("wylogować");
  });

  it("clears the logout failure flag on a later successful logout", async () => {
    mocks.signoutRedirect.mockRejectedValueOnce(new Error("x"));
    const store = useAuthStore();
    await store.logout();

    await store.logout();

    expect(store.logoutFailed).toBe(false);
  });

  it("reads /me again after a refused request, at most once at a time and once per interval", async () => {
    vi.useFakeTimers();
    try {
      const store = useAuthStore();
      store.staff = staffCan("orders.view");
      let answer: (value: unknown) => void = () => {};
      mocks.get.mockImplementation(() => new Promise((resolve) => (answer = resolve)));

      const first = store.refreshAfterForbidden();
      void store.refreshAfterForbidden();
      answer({ data: staffCan("orders.view", "orders.cancel"), response: { status: 200 } });
      await first;

      expect(mocks.get).toHaveBeenCalledOnce();
      expect(store.staff?.permissions).toEqual(["orders.view", "orders.cancel"]);

      await store.refreshAfterForbidden();
      expect(mocks.get).toHaveBeenCalledOnce();

      vi.advanceTimersByTime(FORBIDDEN_RELOAD_INTERVAL_MS);
      mocks.get.mockResolvedValue({ data: staffCan(), response: { status: 200 } });
      await store.refreshAfterForbidden();
      expect(mocks.get).toHaveBeenCalledTimes(2);
      expect(store.staff?.permissions).toEqual([]);
    } finally {
      vi.useRealTimers();
    }
  });

  it("does not read /me after a refused request before the staff member is known", async () => {
    await useAuthStore().refreshAfterForbidden();

    expect(mocks.get).not.toHaveBeenCalled();
  });
});

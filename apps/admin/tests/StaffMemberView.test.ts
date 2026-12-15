import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import { OPERATION_UNAVAILABLE, OPERATION_UNKNOWN } from "@/staff/messages";
import { MODIFIED_MESSAGE } from "@/staff/useStaffAccessForm";
import type { PermissionGroup, RoleView, StaffAccess } from "@/roles/types";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import StaffMemberView from "@/views/StaffMemberView.vue";
import { staffCan, staffWith } from "./staffAccess";
import { answer, dialogButton, type StaffAccount, staffAccount } from "./staffSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), delete: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, PUT: mocks.put, DELETE: mocks.delete, POST: mocks.post }) }));

const OTHER = staffAccount();
const SELF_ID = "0a7c4e21-6b0e-4c1a-9a43-2f0c4b0e8d22";

const SUPPORT = { id: "0193b5a0-0000-7000-8000-000000000002", name: "Obsługa klienta" };
const WAREHOUSE = { id: "0193b5a0-0000-7000-8000-000000000003", name: "Magazyn" };

const CATALOG: PermissionGroup[] = [
  {
    key: "orders",
    label: "Zamówienia",
    permissions: [
      { key: "orders.view", label: "Podgląd zamówień", description: "Lista i karty zamówień.", requires: [] },
      { key: "orders.cancel", label: "Anulowanie zamówień", description: "Anulowanie przed wysyłką.", requires: ["orders.view"] },
    ],
  },
];

function role(ref: { id: string; name: string }, permissions: string[]): RoleView {
  const at = "2026-12-15T10:00:00+00:00";
  return { ...ref, description: "", permissions, memberCount: 1, version: 1, createdAt: at, updatedAt: at, canManage: true };
}

const ROLES = [role(WAREHOUSE, ["orders.view", "orders.cancel"]), role(SUPPORT, ["orders.view"])];

function access(overrides: Partial<StaffAccess> = {}): StaffAccess {
  return {
    superAdmin: false,
    roles: [SUPPORT],
    permissions: [],
    effective: [{ key: "orders.view", sources: [{ type: "role", roleId: SUPPORT.id, roleName: SUPPORT.name }] }],
    version: 3,
    canManage: true,
    ...overrides,
  };
}

/** Answers every read of the card: the account, its access, the catalog, the roles and the history. */
function serve(account: StaffAccount | number, accessAnswer: StaffAccess | number) {
  mocks.get.mockImplementation(async (path: string) => {
    switch (path) {
      case "/api/v1/admin/staff/{id}":
        return answer(account);
      case "/api/v1/admin/staff/{id}/access":
        return answer(accessAnswer);
      case "/api/v1/admin/permissions":
        return answer({ groups: CATALOG });
      case "/api/v1/admin/roles":
        return answer({ items: ROLES });
      default:
        return answer({ items: [], nextCursor: null });
    }
  });
}

async function mountView(account: StaffAccount | number = OTHER, accessAnswer: StaffAccess | number = access(), me: StaffMe = staffWith(["admin"], { id: SELF_ID, username: "admin" })) {
  serve(account, accessAnswer);
  const pinia = createPinia();
  setActivePinia(pinia);
  const auth = useAuthStore();
  auth.staff = me;
  const logout = vi.spyOn(auth, "logout").mockResolvedValue(undefined);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/staff", name: "staff", component: empty },
      { path: "/staff/:staffId", name: "staff-member", component: StaffMemberView },
      { path: "/roles/:roleId", name: "role", component: empty },
    ],
  });
  await router.push(`/staff/${typeof account === "number" ? OTHER.id : account.id}`);
  const wrapper = mount(StaffMemberView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { logout });
}

const page = () => new DOMWrapper(document.body);
const dialog = () => document.querySelector<HTMLElement>("[role=alertdialog]");

describe("StaffMemberView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  const text = (id: string) => wrapper!.get(`[data-testid=${id}]`).text().replace(/\s+/g, " ");
  const totpState = () => wrapper!.findAll("[data-testid=totp-state] > *").map((badge) => badge.text());

  beforeEach(() => {
    for (const mock of Object.values(mocks)) {
      mock.mockReset();
    }
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    successToast.mockRestore();
    document.body.innerHTML = "";
  });

  it("shows the account and its TOTP as the API sent them", async () => {
    wrapper = await mountView(staffAccount({ roles: [SUPPORT, WAREHOUSE], enabled: false, testAccount: true, totpExempt: true, totpConfigured: false }));

    expect(wrapper.get("h1").text()).toBe("anna.nowak");
    expect(text("account-name")).toBe("Anna Nowak");
    expect(text("account-email")).toBe("anna.nowak@example.com");
    expect(text("account-enabled")).toBe("Nie");
    expect(text("account-roles")).toBe("Obsługa klienta, Magazyn");
    expect(text("badge-test")).toBe("Konto testowe");
    expect(text("badge-disabled")).toBe("Nieaktywne");
    expect(totpState()).toEqual(["TOTP nieskonfigurowane", "Zwolniony z TOTP"]);
    expect(wrapper.find("[data-testid=revoke-exemption]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=grant-exemption]").exists()).toBe(false);
    // Nothing to reset without a TOTP credential.
    expect(wrapper.find("[data-testid=reset-totp]").exists()).toBe(false);
  });

  it("grants the exemption after the confirmation, shows the account from the answer and keeps the session", async () => {
    wrapper = await mountView();
    mocks.put.mockResolvedValue(answer(staffAccount({ totpExempt: true })));

    await wrapper.get("[data-testid=grant-exemption]").trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).toContain("Zwolnić anna.nowak z TOTP?");
    expect(mocks.put).not.toHaveBeenCalled();
    dialogButton("Zwolnij z TOTP").click();
    await flushPromises();

    expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/staff/{id}/totp-exemption", { params: { path: { id: OTHER.id } } });
    expect(dialog()).toBeNull();
    expect(totpState()).toEqual(["TOTP skonfigurowane", "Zwolniony z TOTP"]);
    expect(successToast).toHaveBeenCalledWith("Pracownik jest zwolniony z TOTP.");
    expect(wrapper.logout).not.toHaveBeenCalled();
  });

  it("resets the TOTP of another account without ending the own session", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(answer(staffAccount({ totpConfigured: false })));

    await wrapper.get("[data-testid=reset-totp]").trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).not.toContain("To Twoje konto");
    dialogButton("Resetuj TOTP").click();
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/staff/{id}/totp-reset", { params: { path: { id: OTHER.id } } });
    expect(wrapper.find("[data-testid=reset-totp]").exists()).toBe(false);
    expect(wrapper.logout).not.toHaveBeenCalled();
  });

  it.each([
    ["revoke-exemption", "Przywróć obowiązek TOTP", "delete"],
    ["reset-totp", "Resetuj TOTP", "post"],
  ] as const)("on the own account, %s warns that the session ends and then logs out", async (testid, label, method) => {
    wrapper = await mountView(staffAccount({ id: SELF_ID, username: "admin", totpExempt: true }));
    mocks[method].mockResolvedValue(answer(staffAccount({ id: SELF_ID, username: "admin" })));

    await wrapper.get(`[data-testid=${testid}]`).trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).toContain("To Twoje konto: bieżąca sesja też się zakończy");
    dialogButton(label).click();
    await flushPromises();

    expect(wrapper.logout).toHaveBeenCalledOnce();
  });

  it("does not log out after the own exemption is granted: the sessions go on", async () => {
    wrapper = await mountView(staffAccount({ id: SELF_ID, username: "admin" }));
    mocks.put.mockResolvedValue(answer(staffAccount({ id: SELF_ID, username: "admin", totpExempt: true })));

    await wrapper.get("[data-testid=grant-exemption]").trigger("click");
    await flushPromises();
    expect(dialog()!.textContent).not.toContain("To Twoje konto");
    dialogButton("Zwolnij z TOTP").click();
    await flushPromises();

    expect(wrapper.logout).not.toHaveBeenCalled();
  });

  it.each([
    ["a 503", () => mocks.delete.mockResolvedValue(answer(503)), OPERATION_UNAVAILABLE],
    ["no answer", () => mocks.delete.mockRejectedValue(new TypeError("Failed to fetch")), OPERATION_UNKNOWN],
  ])("keeps the dialog open with the message after %s and loads the account again", async (_case, fail, message) => {
    wrapper = await mountView(staffAccount({ totpExempt: true }));
    fail();
    mocks.get.mockClear();

    await wrapper.get("[data-testid=revoke-exemption]").trigger("click");
    await flushPromises();
    dialogButton("Przywróć obowiązek TOTP").click();
    await flushPromises();

    expect(page().get("[role=alertdialog] [role=alert]").text()).toBe(message);
    expect(mocks.get.mock.calls.map(([path]) => path)).toEqual(["/api/v1/admin/staff/{id}"]);
    expect(wrapper.logout).not.toHaveBeenCalled();
    expect(successToast).not.toHaveBeenCalled();
  });

  it("says that the account is not found on a 404, with a link to the list", async () => {
    wrapper = await mountView(404);

    expect(wrapper.get("h1").text()).toBe("Nie znaleziono pracownika");
    expect(wrapper.get("[data-testid=to-list]").attributes("href")).toBe("/staff");
  });

  it("offers no retry on a 403", async () => {
    wrapper = await mountView(403);

    expect(text("staff-member-error")).toBe("Nie masz dostępu do pracowników i ustawień logowania.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
  });

  it("hides the TOTP operations from a staff member who may not manage the security of this account", async () => {
    wrapper = await mountView(staffAccount({ canManageSecurity: false, totpConfigured: true }));
    expect(wrapper.find("[data-testid=grant-exemption]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=reset-totp]").exists()).toBe(false);
    wrapper.unmount();

    wrapper = await mountView(staffAccount({ totpConfigured: true }), access(), staffCan("staff.view"));
    expect(wrapper.find("[data-testid=grant-exemption]").exists()).toBe(false);
  });
});

describe("StaffMemberView: access", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    for (const mock of Object.values(mocks)) {
      mock.mockReset();
    }
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  const roleBox = (name: string) => wrapper!.get(`[data-testid="access-role-${name}"]`);

  it("shows the roles, the individual permissions and where each effective permission comes from", async () => {
    wrapper = await mountView(OTHER, access({ permissions: ["orders.view"], effective: [{ key: "orders.view", sources: [{ type: "role", roleId: SUPPORT.id, roleName: SUPPORT.name }, { type: "direct", roleId: null, roleName: null }] }] }));

    expect(roleBox("Obsługa klienta").attributes("aria-checked")).toBe("true");
    expect(roleBox("Magazyn").attributes("aria-checked")).toBe("false");
    expect(wrapper.get("[data-testid=permission-source]").text()).toBe("Z: rola Obsługa klienta, indywidualne");
    expect(wrapper.get('[data-testid=permission-tree] [data-permission="orders.view"]').attributes("aria-checked")).toBe("true");
  });

  it("saves the roles and the individual permissions with the version it shows, and shows the access the API returns", async () => {
    // The group with a granted permission starts expanded, so its other permission is in the tree.
    wrapper = await mountView(OTHER, access({ permissions: ["orders.view"] }));
    const saved = access({ roles: [WAREHOUSE, SUPPORT], version: 4, effective: [] });
    mocks.put.mockResolvedValue(answer(saved));

    await roleBox("Magazyn").trigger("click");
    await wrapper.get('[data-testid=permission-tree] [data-permission="orders.cancel"]').trigger("click");
    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/staff/{id}/access", {
      params: { path: { id: OTHER.id } },
      body: { roleIds: [SUPPORT.id, WAREHOUSE.id].sort(), permissions: ["orders.view", "orders.cancel"], expectedVersion: 3 },
    });
    expect(wrapper.find("[data-testid=save]").exists()).toBe(false);
  });

  it("keeps the changes and says so when the access was changed in the meantime (409)", async () => {
    wrapper = await mountView();
    mocks.put.mockResolvedValue(answer(409, 409, { status: 409, title: "Conflict" }));

    await roleBox("Magazyn").trigger("click");
    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(wrapper.get("[data-testid=access-form-error]").text()).toBe(MODIFIED_MESSAGE);
    expect(roleBox("Magazyn").attributes("aria-checked")).toBe("true");
  });

  it("shows the superadministrator read-only, without roles to change", async () => {
    wrapper = await mountView(staffAccount({ superAdmin: true, roles: [] }), access({ superAdmin: true, roles: [], canManage: false }));

    expect(wrapper.find("[data-testid=access-superadmin]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=access-roles]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=permission-tree]").exists()).toBe(false);
  });

  it("shows an account the staff member may not change read-only", async () => {
    wrapper = await mountView(OTHER, access({ canManage: false }));

    expect(wrapper.find("[data-testid=access-read-only]").exists()).toBe(true);
    expect(roleBox("Magazyn").attributes("disabled")).toBeDefined();
    expect(wrapper.find("[data-testid=permission-tree]").exists()).toBe(false);
  });
});

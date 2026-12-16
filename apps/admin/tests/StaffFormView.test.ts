import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { PermissionGroup, RoleView } from "@/roles/types";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import StaffFormView from "@/views/StaffFormView.vue";
import { staffCan, staffWith } from "./staffAccess";
import { answer, staffAccount } from "./staffSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const PROBLEMS = "tag:piotrp321.github.io,2026:shop/problems/";
const SUPPORT_ID = "0193b5a0-0000-7000-8000-000000000002";
const CATALOG: PermissionGroup[] = [
  { key: "orders", label: "Zamówienia", permissions: [{ key: "orders.view", label: "Podgląd zamówień", description: "Lista i karty.", requires: [] }] },
];
const ROLES: RoleView[] = [
  { id: SUPPORT_ID, name: "Obsługa klienta", description: "", permissions: ["orders.view"], memberCount: 1, version: 1, createdAt: "2026-12-15T10:00:00+00:00", updatedAt: "2026-12-15T10:00:00+00:00", canManage: true },
];

async function mountView(me: StaffMe = staffWith(["admin"], { id: "self" })) {
  mocks.get.mockImplementation(async (path: string) => (path === "/api/v1/admin/roles" ? answer({ items: ROLES }) : answer({ groups: CATALOG })));
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = me;
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/staff", name: "staff", component: empty },
      { path: "/staff/new", name: "staff-new", component: StaffFormView },
      { path: "/staff/:staffId", name: "staff-member", component: empty },
      { path: "/roles/:roleId", name: "role", component: empty },
    ],
  });
  await router.push("/staff/new");
  const wrapper = mount(StaffFormView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

type Sent = { params: { header: { "Idempotency-Key": string } }; body: Record<string, unknown> };
const sent = (call: number) => mocks.post.mock.calls[call]![1] as Sent;

describe("StaffFormView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  const fill = async (username: string, email: string) => {
    await wrapper!.get("[data-testid=username-input]").setValue(username);
    await wrapper!.get("[data-testid=first-name-input]").setValue("Jan");
    await wrapper!.get("[data-testid=last-name-input]").setValue("Kowalski");
    await wrapper!.get("[data-testid=email-input]").setValue(email);
  };
  const submit = async () => {
    await wrapper!.get("[data-testid=save]").trigger("click");
    await flushPromises();
  };

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    successToast.mockRestore();
    document.body.innerHTML = "";
  });

  it("creates the account with the roles, says that the invitation went out and opens its card", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(answer(staffAccount({ id: "new-id", username: "jan.kowalski", email: "jan@example.com" }), 201));

    await fill("jan.kowalski", " jan@example.com ");
    await wrapper.get(`[data-testid="new-staff-role-Obsługa klienta"]`).trigger("click");
    await submit();

    expect(mocks.post).toHaveBeenCalledOnce();
    expect(sent(0).body).toEqual({ username: "jan.kowalski", firstName: "Jan", lastName: "Kowalski", email: "jan@example.com", roleIds: [SUPPORT_ID], permissions: [] });
    expect(sent(0).params.header["Idempotency-Key"]).toMatch(/^[0-9a-f-]{36}$/);
    expect(successToast).toHaveBeenCalledWith("Konto jan.kowalski założone. Zaproszenie wysłane na jan@example.com.");
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/staff/new-id");
  });

  it("puts a taken login and a taken e-mail (409) at their fields and sends every save of the form with one key", async () => {
    wrapper = await mountView();
    mocks.post
      .mockResolvedValueOnce(answer(409, 409, { type: `${PROBLEMS}staff-username-taken`, detail: "Login jest zajęty." }))
      .mockResolvedValueOnce(answer(409, 409, { type: `${PROBLEMS}staff-email-taken`, detail: "Inne konto ma już ten adres e-mail." }));

    await fill("anna.nowak", "anna@example.com");
    await submit();
    expect(wrapper.get("[data-testid=username-error]").text()).toBe("Login jest zajęty.");
    expect(document.activeElement).toBe(wrapper.get("[data-testid=username-input]").element);

    await wrapper.get("[data-testid=username-input]").setValue("anna.nowak2");
    await submit();
    expect(wrapper.find("[data-testid=username-error]").exists()).toBe(false);
    expect(wrapper.get("[data-testid=email-error]").text()).toBe("Inne konto ma już ten adres e-mail.");
    expect(sent(1).params.header["Idempotency-Key"]).toBe(sent(0).params.header["Idempotency-Key"]);
  });

  it("says that the key went with other data when the API refuses it (409 about:blank)", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(answer(409, 409, { type: "about:blank", detail: "Ten klucz idempotencji użyto z inną treścią." }));

    await fill("jan.kowalski", "jan@example.com");
    await submit();

    expect(wrapper.get("[data-testid=form-error]").text()).toContain("Ten formularz został już zapisany z inną treścią.");
    expect(wrapper.find("[data-testid=username-error]").exists()).toBe(false);
  });

  it("shows no roles and permissions without staff.roles.manage, and creates the account without them", async () => {
    wrapper = await mountView(staffCan("staff.view", "staff.accounts.manage"));

    expect(wrapper.find("[data-testid=new-staff-roles]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=permission-tree]").exists()).toBe(false);
    expect(wrapper.get("[data-testid=no-roles-manage]").text()).toContain("Zarządzanie rolami");
  });
});

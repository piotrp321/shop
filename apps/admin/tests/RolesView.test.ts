import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter, RouterView } from "vue-router";
import { toast } from "vue-sonner";
import type { RoleView } from "@/roles/types";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import RolesView from "@/views/RolesView.vue";
import { staffCan, staffWith } from "./staffAccess";
import { answer } from "./staffSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn(), delete: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, DELETE: mocks.delete }) }));

const CATALOG = [{ key: "orders", label: "Zamówienia", permissions: [{ key: "orders.view", label: "Podgląd zamówień", description: "", requires: [] }] }];

function role(id: string, name: string, memberCount: number, overrides: Partial<RoleView> = {}): RoleView {
  const at = "2026-12-15T10:00:00+00:00";
  return { id, name, description: "", permissions: ["orders.view"], memberCount, version: 4, createdAt: at, updatedAt: at, canManage: true, ...overrides };
}

let roles: RoleView[] = [];
let wrapper: VueWrapper | undefined;

async function mountList(me: StaffMe = staffWith(["admin"])) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = me;
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/roles", name: "roles", component: RolesView },
      { path: "/roles/new", name: "role-new", component: empty },
      { path: "/roles/:roleId", name: "role", component: empty },
      { path: "/roles/:roleId/edit", name: "role-edit", component: empty },
    ],
  });
  await router.push("/roles");
  wrapper = mount({ components: { RouterView }, template: "<RouterView />" }, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return wrapper;
}

const cards = () => wrapper!.findAll("[data-testid=role-card]");

async function openDelete(index: number) {
  await cards()[index]!.get("[data-testid=role-menu]").trigger("keydown", { key: "Enter" });
  await flushPromises();
  const item = document.body.querySelector<HTMLElement>("[data-testid=role-delete]");
  expect(item).not.toBeNull();
  item!.click();
  await flushPromises();
  return document.body.querySelector<HTMLElement>("[role=alertdialog]")!;
}

describe("RolesView", () => {
  beforeEach(() => {
    mocks.get.mockReset().mockImplementation(async (path: string) => (path === "/api/v1/admin/permissions" ? answer({ groups: CATALOG }) : answer({ items: roles })));
    mocks.delete.mockReset();
    vi.spyOn(toast, "success").mockImplementation(() => 1);
    roles = [role("r1", "Magazyn", 3), role("r2", "Pusta", 0)];
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
  });

  it("shows a card per role with its name and member count", async () => {
    await mountList();

    expect(cards().map((card) => card.get("[data-testid=role-name]").text())).toEqual(["Magazyn", "Pusta"]);
    expect(cards()[0]!.get("[data-testid=role-members]").text()).toContain("3 członków");
  });

  it("says how many staff members lose the role before deleting it with its version", async () => {
    await mountList();
    const dialog = await openDelete(0);

    expect(dialog.textContent).toContain("Usunąć rolę Magazyn?");
    expect(dialog.textContent).toContain("Rolę i jej uprawnienia straci 3 pracowników. Tego nie da się cofnąć.");

    mocks.delete.mockResolvedValue({ data: undefined, response: { status: 204, ok: true } });
    roles = [roles[1]!];
    [...dialog.querySelectorAll("button")].find((button) => button.textContent?.includes("Usuń rolę"))!.click();
    await flushPromises();

    expect(mocks.delete).toHaveBeenCalledWith("/api/v1/admin/roles/{id}", { params: { path: { id: "r1" }, query: { expectedVersion: 4 } } });
    expect(cards()).toHaveLength(1);
  });

  it("says that nobody loses permissions when the role has no members", async () => {
    await mountList();
    const dialog = await openDelete(1);

    expect(dialog.textContent).toContain("Rola nie ma członków, więc nikt nie straci uprawnień.");
  });

  it("offers neither adding nor deleting without staff.roles.manage", async () => {
    await mountList(staffCan("staff.view"));

    expect(wrapper!.find("[data-testid=role-add]").exists()).toBe(false);
    await cards()[0]!.get("[data-testid=role-menu]").trigger("keydown", { key: "Enter" });
    await flushPromises();
    expect(document.body.querySelector("[data-testid=role-delete]")).toBeNull();
  });
});

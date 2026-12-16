import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter, RouterView } from "vue-router";
import { toast } from "vue-sonner";
import type { CatalogGroup } from "@/roles/permissionTree";
import type { RoleView } from "@/roles/types";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import RoleFormView from "@/views/RoleFormView.vue";
import { staffCan, staffWith } from "./staffAccess";
import { answer } from "./staffSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, PUT: mocks.put }) }));

const ID = "0193b5a0-0000-7000-8000-000000000009";
const CATALOG: CatalogGroup[] = [
  {
    key: "orders",
    label: "Zamówienia",
    permissions: [
      { key: "orders.view", label: "Podgląd zamówień", description: "", requires: [] },
      { key: "orders.cancel", label: "Anulowanie zamówień", description: "", requires: ["orders.view"] },
    ],
  },
];

function role(overrides: Partial<RoleView> = {}): RoleView {
  const at = "2026-12-15T10:00:00+00:00";
  return { id: ID, name: "Reklamacje", description: "Zgłoszenia", permissions: ["orders.view"], memberCount: 2, version: 5, createdAt: at, updatedAt: at, canManage: true, ...overrides };
}

function serve(existing: RoleView | null = role()) {
  mocks.get.mockImplementation(async (path: string) => (path === "/api/v1/admin/permissions" ? answer({ groups: CATALOG }) : answer(existing ?? 404)));
}

let wrapper: VueWrapper | undefined;

async function mountForm(path: string, me: StaffMe = staffWith(["admin"])) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = me;
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/roles", name: "roles", component: empty },
      { path: "/roles/new", name: "role-new", component: RoleFormView },
      { path: "/roles/:roleId", name: "role", component: empty },
      { path: "/roles/:roleId/edit", name: "role-edit", component: RoleFormView },
    ],
  });
  await router.push(path);
  wrapper = mount({ components: { RouterView }, template: "<RouterView />" }, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return { wrapper, router };
}

const permission = (key: string) => wrapper!.get(`[data-permission="${key}"]`);

describe("RoleFormView", () => {
  beforeEach(() => {
    for (const mock of Object.values(mocks)) {
      mock.mockReset();
    }
    vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
  });

  it("creates a role with the name, the description and the closed set of permissions, then opens it", async () => {
    serve(null);
    const { router } = await mountForm("/roles/new");
    mocks.post.mockResolvedValue(answer(role({ id: "new-role" }), 201));

    await wrapper!.get("[data-testid=name-input]").setValue("Reklamacje");
    await wrapper!.get("[data-testid=description-input]").setValue("Zgłoszenia");
    await wrapper!.get('[data-group="orders"] [data-caret]').trigger("click");
    await permission("orders.cancel").trigger("click");
    await wrapper!.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/roles", { body: { name: "Reklamacje", description: "Zgłoszenia", permissions: ["orders.view", "orders.cancel"] } });
    expect(router.currentRoute.value).toMatchObject({ name: "role", params: { roleId: "new-role" } });
  });

  it("changes a role with the version it shows", async () => {
    serve();
    await mountForm(`/roles/${ID}/edit`);
    mocks.put.mockResolvedValue(answer(role({ permissions: ["orders.view", "orders.cancel"], version: 6 })));

    expect((wrapper!.get("[data-testid=name-input]").element as HTMLInputElement).value).toBe("Reklamacje");
    await permission("orders.cancel").trigger("click");
    await wrapper!.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/roles/{id}", {
      params: { path: { id: ID } },
      body: { name: "Reklamacje", description: "Zgłoszenia", permissions: ["orders.view", "orders.cancel"], expectedVersion: 5 },
    });
  });

  it("shows a taken name at the name field, with the focus on it", async () => {
    serve(null);
    await mountForm("/roles/new");
    mocks.post.mockResolvedValue(
      answer(409, undefined, { type: "tag:piotrp321.github.io,2026:shop/problems/role-name-taken", title: "Conflict", status: 409, detail: "Rola o tej nazwie już istnieje." }),
    );

    await wrapper!.get("[data-testid=name-input]").setValue("Magazyn");
    await wrapper!.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(wrapper!.get("[data-testid=name-error]").text()).toContain("Rola o tej nazwie już istnieje.");
    expect(document.activeElement).toBe(wrapper!.get("[data-testid=name-input]").element);
  });

  it("disables in the tree the permissions the staff member does not have", async () => {
    serve();
    await mountForm(`/roles/${ID}/edit`, staffCan("staff.view", "staff.roles.manage", "orders.view"));

    expect(permission("orders.view").attributes("aria-disabled")).toBeUndefined();
    expect(permission("orders.cancel").attributes("aria-disabled")).toBe("true");
  });

  it("shows a role the staff member may not change read-only, without saving", async () => {
    serve(role({ canManage: false }));
    await mountForm(`/roles/${ID}/edit`);

    expect(wrapper!.find("[data-testid=role-read-only]").exists()).toBe(true);
    expect((wrapper!.get("[data-testid=name-input]").element as HTMLInputElement).matches(":disabled")).toBe(true);
    expect(wrapper!.find("[data-testid=save]").exists()).toBe(false);
    expect(permission("orders.view").attributes("aria-disabled")).toBe("true");
  });
});

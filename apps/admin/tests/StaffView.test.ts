import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import { KEYCLOAK_UNAVAILABLE } from "@/staff/messages";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import StaffView from "@/views/StaffView.vue";
import { staffCan, staffWith } from "./staffAccess";
import { answer, dialogButton, screen, staffAccount } from "./staffSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

type Query = { q?: string; page?: number; perPage?: number; roleId?: string; status?: string; totp?: string; sort?: string };

const ROLE_ID = "0193b5a0-0000-7000-8000-000000000002";
const ROLES = [{ id: ROLE_ID, name: "Obsługa klienta", description: "", permissions: [], memberCount: 1, version: 1, createdAt: "", updatedAt: "", canManage: true }];

/** The queries of the list (the roles of the filter are read too, without a query). */
function queries(): Query[] {
  return mocks.get.mock.calls.filter(([path]) => path === "/api/v1/admin/staff").map(([, options]) => (options as { params: { query: Query } }).params.query);
}

/** Answers the list by the page of the request: 11 accounts in all, 10 per page. */
function serveTwoPages() {
  mocks.get.mockImplementation(async (path: string, options: { params: { query: Query } }) => {
    if (path === "/api/v1/admin/roles") {
      return answer({ items: ROLES });
    }
    const page = options.params.query.page ?? 1;
    const items =
      page === 1
        ? [staffAccount({ id: "a", username: "admin", superAdmin: true, roles: [] }), ...Array.from({ length: 9 }, (_, i) => staffAccount({ id: `b${i}`, username: `staff-${i}` }))]
        : [staffAccount({ id: "c", username: "panel-test-support", totpExempt: true, testAccount: true, totpConfigured: false })];
    return answer({ items, total: 11, page, perPage: 10 });
  });
}

async function mountView(path = "/staff", me: StaffMe = staffWith(["admin"], { id: "self" })) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = me;
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/staff", name: "staff", component: StaffView },
      { path: "/staff/new", name: "staff-new", component: empty },
      { path: "/staff/:staffId", name: "staff-member", component: empty },
    ],
  });
  await router.push(path);
  const wrapper = mount(StaffView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("StaffView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  const rows = () => wrapper!.findAll("[data-testid=staff-row]");

  let successToast: MockInstance<typeof toast.success>;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    screen(true);
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    successToast.mockRestore();
    document.body.innerHTML = "";
  });

  it("lists the accounts with the name linking to the card, the login, the roles with „+N”, the TOTP and the status", async () => {
    serveTwoPages();
    wrapper = await mountView("/staff?perPage=10");

    expect(queries()[0]).toEqual({ perPage: 10 });
    const first = rows()[0]!;
    expect(first.get("[data-testid=full-name]").attributes("href")).toBe("/staff/a");
    expect(first.get("[data-testid=full-name]").text()).toBe("Anna Nowak");
    expect(first.get("[data-testid=username]").text()).toBe("admin");
    expect(first.get("[data-testid=roles]").text()).toBe("Superadministrator");
    expect(first.get("[data-testid=badge-totp]").text()).toBe("TOTP skonfigurowane");
    expect(first.get("[data-testid=status]").text()).toBe("Aktywne");
    expect(first.find("[data-testid=badge-exempt]").exists()).toBe(false);
    expect(first.find("[data-testid=avatar-default]").exists()).toBe(true);
  });

  it("shows the first role and „+N” for the others", async () => {
    mocks.get.mockImplementation(async (path: string) =>
      path === "/api/v1/admin/roles"
        ? answer({ items: ROLES })
        : answer({ items: [staffAccount({ roles: [{ id: "r1", name: "Magazyn" }, { id: "r2", name: "Marketing" }, { id: "r3", name: "Obsługa klienta" }] })], total: 1, page: 1, perPage: 25 }),
    );
    wrapper = await mountView();

    const badges = rows()[0]!.findAll("[data-testid=roles] > *");
    expect(badges.map((badge) => badge.text())).toEqual(["Magazyn", "+2"]);
    expect(badges[1]!.attributes("aria-label")).toBe("i jeszcze: Marketing, Obsługa klienta");
  });

  it("sends the filters and the order from the address, and leaves the defaults out", async () => {
    serveTwoPages();
    wrapper = await mountView(`/staff?roleId=${ROLE_ID}&status=inactive&totp=exempt&sort=-username&bogus=1`);

    expect(queries()[0]).toEqual({ roleId: ROLE_ID, status: "inactive", totp: "exempt", sort: "-username" });
    expect(wrapper.get("[data-testid=role-filter]").text()).toContain("Obsługa klienta");
    wrapper.unmount();
    mocks.get.mockClear();

    // Values the API does not take are not sent: the list opens without them.
    wrapper = await mountView("/staff?roleId=nie-uuid&status=all&totp=x&sort=email");
    expect(queries()[0]).toEqual({});
  });

  it("sorts by the last name with the header of „Pracownik”: A–Ż, then Ż–A", async () => {
    serveTwoPages();
    wrapper = await mountView();
    const header = () => wrapper!.get("th[aria-sort]");

    expect(header().attributes("aria-sort")).toBe("ascending");
    await wrapper.get("[data-testid=sort-account]").trigger("click");
    await flushPromises();

    expect(queries().at(-1)).toEqual({ sort: "-lastName" });
    expect(header().attributes("aria-sort")).toBe("descending");
  });

  it("offers „Dodaj pracownika” and the account actions only with staff.accounts.manage and canManageAccount", async () => {
    serveTwoPages();
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=add-staff]").attributes("href")).toBe("/staff/new");
    const actions = () => rows()[1]!.findAll("a, button").map((element) => element.attributes("aria-label")).filter(Boolean);
    expect(actions()).toEqual(["Podgląd: Anna Nowak", "Edytuj: Anna Nowak", "Dezaktywuj: Anna Nowak"]);
    expect(rows()[1]!.get("[data-testid=action-edit]").attributes("href")).toBe("/staff/b0?edit=account");
    wrapper.unmount();

    wrapper = await mountView("/staff", staffCan("staff.view"));
    expect(wrapper.find("[data-testid=add-staff]").exists()).toBe(false);
    expect(actions()).toEqual(["Podgląd: Anna Nowak"]);
  });

  it("deactivates from the list after the confirmation and loads the page again", async () => {
    serveTwoPages();
    mocks.post.mockResolvedValue(answer(staffAccount({ id: "b0", enabled: false })));
    wrapper = await mountView("/staff?perPage=10");
    const before = queries().length;

    await rows()[1]!.get("[data-testid=action-deactivate]").trigger("click");
    await flushPromises();
    expect(document.querySelector("[role=alertdialog]")!.textContent).toContain("Dezaktywować konto staff-0?");
    dialogButton("Dezaktywuj").click();
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/staff/{id}/deactivate", { params: { path: { id: "b0" } } });
    expect(document.querySelector("[role=alertdialog]")).toBeNull();
    expect(queries().length).toBe(before + 1);
    expect(successToast).toHaveBeenCalledWith("Konto jest nieaktywne, a sesje pracownika zakończone.");
  });

  it("pages by the page number of the API and keeps the total of the first page", async () => {
    serveTwoPages();
    wrapper = await mountView("/staff?perPage=10");

    expect(wrapper.get("[data-testid=range]").text()).toBe("Pokazano 1–10 z 11");
    await wrapper.get("[data-testid=next-page]").trigger("click");
    await flushPromises();

    expect(queries()).toEqual([{ perPage: 10 }, { page: 2, perPage: 10 }]);
    const third = rows()[0]!;
    expect(third.get("[data-testid=badge-totp]").text()).toBe("TOTP nieskonfigurowane");
    expect(third.get("[data-testid=badge-exempt]").text()).toBe("Zwolniony z TOTP");
    expect(third.get("[data-testid=badge-test]").text()).toBe("Konto testowe");
    expect(wrapper.get("[data-testid=range]").text()).toBe("Pokazano 11–11 z 11");
  });

  it("searches the trimmed term with Enter, and does not send a term with a control character", async () => {
    serveTwoPages();
    wrapper = await mountView();
    const field = wrapper.get("input[type=search]");

    await field.setValue("  nowak ");
    await field.trigger("keydown", { key: "Enter" });
    await flushPromises();
    await field.setValue("no\u0007wak");
    await field.trigger("keydown", { key: "Enter" });
    await flushPromises();

    expect(queries()).toEqual([{}, { q: "nowak" }]);
    expect(wrapper.router.currentRoute.value.query).toEqual({ q: "nowak" });
  });

  it("says that Keycloak does not answer on a 503, with a retry", async () => {
    mocks.get.mockImplementation(async (path: string) => (path === "/api/v1/admin/roles" ? answer({ items: ROLES }) : answer(503)));
    wrapper = await mountView();

    const error = wrapper.get("[data-testid=staff-error]");
    expect(error.text()).toContain(KEYCLOAK_UNAVAILABLE);
    expect(error.text()).toContain("Spróbuj ponownie");
  });

  it("shows the empty state with no accounts", async () => {
    mocks.get.mockImplementation(async (path: string) => (path === "/api/v1/admin/roles" ? answer({ items: ROLES }) : answer({ items: [], total: 0, page: 1, perPage: 25 })));
    wrapper = await mountView();

    expect(wrapper.text()).toContain("Nie ma kont pracowników.");
  });

  it("shows the accounts as cards on a narrow screen", async () => {
    screen(false);
    serveTwoPages();
    wrapper = await mountView();

    expect(rows()).toHaveLength(10);
    expect(rows()[0]!.get("[data-testid=email]").text()).toBe("anna.nowak@example.com");
    expect(wrapper.find("table").exists()).toBe(false);
  });
});

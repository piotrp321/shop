import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { KEYCLOAK_UNAVAILABLE } from "@/staff/messages";
import StaffView from "@/views/StaffView.vue";
import { answer, screen, staffAccount } from "./staffSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

type Query = { q?: string; page?: number; perPage?: number };

function queries(): Query[] {
  return mocks.get.mock.calls.map(([, options]) => (options as { params: { query: Query } }).params.query);
}

/** Answers the list by the page of the request: 11 accounts in all, 10 per page. */
function serveTwoPages() {
  mocks.get.mockImplementation(async (_path: string, options: { params: { query: Query } }) => {
    const page = options.params.query.page ?? 1;
    const items =
      page === 1
        ? [staffAccount({ id: "a", username: "admin", superAdmin: true, roles: [] }), ...Array.from({ length: 9 }, (_, i) => staffAccount({ id: `b${i}`, username: `staff-${i}` }))]
        : [staffAccount({ id: "c", username: "panel-test-support", totpExempt: true, testAccount: true, totpConfigured: false })];
    return answer({ items, total: 11, page, perPage: 10 });
  });
}

async function mountView(path = "/staff") {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/staff", name: "staff", component: StaffView },
      { path: "/staff/:staffId", name: "staff-member", component: empty },
    ],
  });
  await router.push(path);
  const wrapper = mount(StaffView, { attachTo: document.body, global: { plugins: [router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("StaffView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  const rows = () => wrapper!.findAll("[data-testid=staff-row]");

  beforeEach(() => {
    mocks.get.mockReset();
    screen(true);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  it("lists the accounts with the login linking to the card, the roles, the TOTP and the marks of the account", async () => {
    serveTwoPages();
    wrapper = await mountView("/staff?perPage=10");

    expect(queries()[0]).toEqual({ perPage: 10 });
    const first = rows()[0]!;
    expect(first.get("[data-testid=username]").attributes("href")).toBe("/staff/a");
    expect(first.get("[data-testid=full-name]").text()).toBe("Anna Nowak");
    expect(first.get("[data-testid=roles]").text()).toBe("Superadministrator");
    expect(first.get("[data-testid=badge-totp]").text()).toBe("TOTP skonfigurowane");
    expect(first.find("[data-testid=badge-exempt]").exists()).toBe(false);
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
    mocks.get.mockResolvedValue(answer(503));
    wrapper = await mountView();

    const error = wrapper.get("[data-testid=staff-error]");
    expect(error.text()).toContain(KEYCLOAK_UNAVAILABLE);
    expect(error.text()).toContain("Spróbuj ponownie");
  });

  it("shows the empty state with no accounts", async () => {
    mocks.get.mockResolvedValue(answer({ items: [], total: 0, page: 1, perPage: 25 }));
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

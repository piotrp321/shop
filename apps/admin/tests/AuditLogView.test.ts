import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { staffWith } from "./staffAccess";
import type { components } from "@/api/schema";
import { auditFieldRows, auditValueText } from "@/audit/useAuditLog";
import { useAuthStore } from "@/stores/auth";
import AuditLogView from "@/views/AuditLogView.vue";

type Entry = components["schemas"]["AuditEntryResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const LIST = "/api/v1/admin/audit-entries";
const DETAIL = "/api/v1/admin/audit-entries/{id}";

function entry(id: string, overrides: Partial<Entry> = {}): Entry {
  return {
    id,
    occurredAt: "2026-12-10T12:10:00+00:00",
    actorType: "staff",
    actorId: "staff-1",
    actorName: "Anna Admin",
    actorSuperAdmin: false,
    permission: "marketing.promotions.manage",
    route: "admin_promotion_update",
    clientIp: "203.0.113.5",
    correlationId: "0193b5a0-0000-7000-8000-0000000000aa",
    resourceType: "promotion",
    resourceId: "promo-1",
    resourceLabel: "Black Friday",
    action: "updated",
    before: { name: "Stara", active: false },
    after: { name: "Nowa", active: true },
    summary: null,
    ...overrides,
  };
}

/** The answer of the list by cursor (`after`, "" for the first page) and of the details by id. */
function serve(pages: Record<string, { items: Entry[]; next?: string | null; total?: { value: number; capped: boolean } } | number>, details: Record<string, Entry | number> = {}) {
  mocks.get.mockImplementation(async (path: string, options: { params: { query?: { after?: string }; path?: { id: string } } }) => {
    if (path === DETAIL) {
      const found = details[options.params.path!.id];
      return typeof found === "object" ? { data: found, response: { status: 200 } } : { data: undefined, error: {}, response: { status: found ?? 404 } };
    }
    const page = pages[options.params.query?.after ?? ""];
    if (page === undefined || typeof page === "number") {
      return { data: undefined, error: {}, response: { status: page ?? 500 } };
    }
    return { data: { items: page.items, nextCursor: page.next ?? null, total: page.total ?? null }, response: { status: 200 } };
  });
}

const listQueries = () => mocks.get.mock.calls.filter((call) => call[0] === LIST).map((call) => (call[1] as { params: { query: unknown } }).params.query);
const page = () => new DOMWrapper(document.body);

async function mountView(path = "/audit-log", roles: string[] = ["admin"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
      { path: "/audit-log", name: "audit-log", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const wrapper = mount(AuditLogView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("AuditLogView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.post.mockResolvedValue({ data: { id: "e-1", status: "pending" }, response: { status: 202 } });
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  it("lists the changes with the time in Polish time, the actor, the resource with its label and type, and the action in Polish", async () => {
    serve({ "": { items: [entry("e1"), entry("e2", { actorType: "system", actorId: null, actorName: "System", resourceLabel: null, resourceType: "unknown_kind", action: "odd_action" })], total: { value: 2, capped: false } } });
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Dziennik zmian");
    expect(listQueries()).toEqual([{}]);
    const [first, second] = wrapper.findAll("[data-testid=audit-row]");
    expect(first!.get("[data-testid=audit-time]").text()).toMatch(/^10\.12\.2026.*13:10/);
    expect(first!.get("[data-testid=audit-actor]").text()).toBe("Anna Admin");
    expect(first!.get("[data-testid=audit-resource]").text()).toBe("Black Friday");
    expect(first!.get("[data-testid=audit-resource-type]").text()).toBe("Promocja");
    expect(first!.get("[data-testid=audit-action]").text()).toBe("Zmieniono");
    // The system is no actor to filter by; a type and an action the panel does not know are shown as they came.
    expect(second!.get("[data-testid=audit-actor]").element.tagName).toBe("SPAN");
    expect(second!.get("[data-testid=audit-resource]").text()).toBe("promo-1");
    expect(second!.get("[data-testid=audit-resource-type]").text()).toBe("unknown_kind");
    expect(second!.get("[data-testid=audit-action]").text()).toBe("odd_action");
    expect(wrapper.get("[data-testid=range]").text()).toContain("z 2");
  });

  it("says „ponad” when the API stopped counting", async () => {
    serve({ "": { items: [entry("e1")], total: { value: 10_000, capped: true } } });
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=range]").text()).toContain("z ponad");
  });

  it("has the states: a skeleton while loading, the empty list and the error with a retry", async () => {
    let release: (value: unknown) => void = () => undefined;
    mocks.get.mockReturnValue(new Promise((resolve) => (release = resolve)));
    wrapper = await mountView();
    expect(wrapper.find("[data-testid=audit-row]").exists()).toBe(false);
    expect(wrapper.find("[data-slot=skeleton]").exists()).toBe(true);
    release({ data: { items: [], nextCursor: null, total: null }, response: { status: 200 } });
    await flushPromises();
    expect(wrapper.get("[data-testid=empty]").text()).toContain("Nie ma jeszcze zapisanych zmian.");
    wrapper.unmount();

    serve({ "": 500 });
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=audit-error]").text()).toContain("Nie udało się pobrać dziennika zmian (HTTP 500).");
    serve({ "": { items: [entry("e1")] } });
    await wrapper.get("[data-testid=retry]").trigger("click");
    await flushPromises();
    expect(wrapper.findAll("[data-testid=audit-row]")).toHaveLength(1);
  });

  it("sends the filters of the address to the API, and the id of a resource only with its type", async () => {
    serve({ "": { items: [entry("e1")] } });
    wrapper = await mountView("/audit-log?actorId=staff-1&resourceType=promotion&resourceId=promo-1&action=deleted&from=2026-12-01&to=2026-12-02&perPage=50");

    expect(listQueries()).toEqual([{ actorId: "staff-1", resourceType: "promotion", resourceId: "promo-1", action: "deleted", from: "2026-12-01", to: "2026-12-02", perPage: 50 }]);
    expect(wrapper.get("[data-testid=type-filter]").text()).toBe("Typ zasobu: Promocja");
    expect(wrapper.get("[data-testid=action-filter]").text()).toBe("Czynność: Usunięto");
    wrapper.unmount();

    mocks.get.mockClear();
    wrapper = await mountView("/audit-log?resourceId=promo-1");
    expect(listQueries()).toEqual([{}]);
  });

  it("filters by the actor and the resource of a row, shows the filter as a chip and drops it again", async () => {
    serve({ "": { items: [entry("e1")] } });
    wrapper = await mountView();

    await wrapper.get("[data-testid=audit-actor]").trigger("click");
    await flushPromises();
    expect(wrapper.router.currentRoute.value.query).toEqual({ actorId: "staff-1" });
    expect(listQueries().at(-1)).toEqual({ actorId: "staff-1" });
    expect(wrapper.get("[data-testid=actor-chip]").text()).toBe("Aktor: Anna Admin");

    await wrapper.get("[data-testid=audit-resource]").trigger("click");
    await flushPromises();
    expect(wrapper.router.currentRoute.value.query).toEqual({ actorId: "staff-1", resourceType: "promotion", resourceId: "promo-1" });
    expect(listQueries().at(-1)).toEqual({ actorId: "staff-1", resourceType: "promotion", resourceId: "promo-1" });
    expect(wrapper.get("[data-testid=resource-chip]").text()).toBe("Zasób: Promocja promo-1");

    await wrapper.get("[data-testid=actor-chip]").trigger("click");
    await flushPromises();
    expect(wrapper.find("[data-testid=actor-chip]").exists()).toBe(false);
    expect(listQueries().at(-1)).toEqual({ resourceType: "promotion", resourceId: "promo-1" });
  });

  it("filters by a resource id typed for the chosen type, also of a resource that no longer exists", async () => {
    serve({ "": { items: [entry("e1")] } });
    wrapper = await mountView("/audit-log?resourceType=promotion");
    const field = wrapper.get<HTMLInputElement>("[data-testid=resource-id-filter]");
    expect(field.element.disabled).toBe(false);

    await field.setValue("  usunieta-9 ");
    await field.trigger("keydown", { key: "Enter" });
    await flushPromises();
    expect(listQueries().at(-1)).toEqual({ resourceType: "promotion", resourceId: "usunieta-9" });

    await field.setValue("");
    await field.trigger("blur");
    await flushPromises();
    expect(listQueries().at(-1)).toEqual({ resourceType: "promotion" });
  });

  it("finds an actor among the staff accounts or takes the typed text as the id of an account that is gone", async () => {
    vi.useFakeTimers();
    try {
      serve({ "": { items: [entry("e1")] } });
      const list = mocks.get.getMockImplementation()!;
      mocks.get.mockImplementation(async (path: string, options: { params: { query?: { q?: string } } }) =>
        path === "/api/v1/admin/staff"
          ? { data: { items: [{ id: "staff-7", username: "ewa", firstName: "Ewa", lastName: "Nowak" }], total: 1 }, response: { status: 200 } }
          : list(path, options as never),
      );
      wrapper = await mountView();

      const input = wrapper.get<HTMLInputElement>("[data-testid=actor-filter]");
      await input.setValue("ewa");
      await vi.advanceTimersByTimeAsync(400);
      await flushPromises();
      expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/staff", { params: { query: { q: "ewa", perPage: 10 } } });
      const options = page().findAll("[data-testid=actor-option]");
      expect(options.map((option) => option.text())).toEqual(["Ewa Nowak (ewa)", "Identyfikator: ewa"]);

      await options[0]!.trigger("click");
      await flushPromises();
      expect(listQueries().at(-1)).toEqual({ actorId: "staff-7" });
      expect(wrapper.get("[data-testid=actor-chip]").text()).toBe("Aktor: Ewa Nowak");

      await wrapper.get("[data-testid=actor-filter]").setValue("konto-usuniete");
      await vi.advanceTimersByTimeAsync(400);
      await flushPromises();
      expect(page().findAll("[data-testid=actor-option]").map((option) => option.text())).toEqual(["Ewa Nowak (ewa)", "Identyfikator: konto-usuniete"]);
      await page().findAll("[data-testid=actor-option]").at(-1)!.trigger("click");
      await flushPromises();
      expect(listQueries().at(-1)).toEqual({ actorId: "konto-usuniete" });
    } finally {
      vi.useRealTimers();
    }
  });

  it("filters by a typed actor id without searching the staff when the permission to view them is missing", async () => {
    vi.useFakeTimers();
    try {
      serve({ "": { items: [entry("e1")] } });
      wrapper = await mountView("/audit-log", ["marketing"]);

      await wrapper.get("[data-testid=actor-filter]").setValue("konto-9");
      await vi.advanceTimersByTimeAsync(400);
      await flushPromises();
      expect(mocks.get.mock.calls.some((call) => call[0] === "/api/v1/admin/staff")).toBe(false);
      const options = page().findAll("[data-testid=actor-option]");
      expect(options.map((option) => option.text())).toEqual(["Identyfikator: konto-9"]);

      await options[0]!.trigger("click");
      await flushPromises();
      expect(listQueries().at(-1)).toEqual({ actorId: "konto-9" });
      expect(wrapper.get("[data-testid=actor-chip]").text()).toBe("Aktor: konto-9");
    } finally {
      vi.useRealTimers();
    }
  });

  it("names the actor of the chip only for the id it was chosen with", async () => {
    serve({ "": { items: [entry("e1")] } });
    wrapper = await mountView();

    await wrapper.get("[data-testid=audit-actor]").trigger("click");
    await flushPromises();
    expect(wrapper.get("[data-testid=actor-chip]").text()).toBe("Aktor: Anna Admin");

    // Another id from the address (Back, a link): the name read for staff-1 is not shown for it.
    await wrapper.router.push("/audit-log?actorId=staff-2");
    await flushPromises();
    expect(listQueries().at(-1)).toEqual({ actorId: "staff-2" });
    expect(wrapper.get("[data-testid=actor-chip]").text()).toBe("Aktor: staff-2");

    await wrapper.router.push("/audit-log?actorId=staff-1");
    await flushPromises();
    expect(wrapper.get("[data-testid=actor-chip]").text()).toBe("Aktor: Anna Admin");
  });

  it("opens the details of an entry with the metadata and the table field, before, after, personal data as „zmieniono”", async () => {
    const full = entry("e1", {
      before: { name: "Stara", email: { changed: true } },
      after: { name: "Nowa", email: { changed: true }, tags: ["a", "b"] },
      summary: { pieces: 3 },
    });
    serve({ "": { items: [entry("e1")] } }, { e1: full });
    wrapper = await mountView();

    await wrapper.get("[data-testid=audit-view]").trigger("click");
    await flushPromises();

    const dialog = page().get("[data-testid=audit-dialog]");
    expect(dialog.get("[data-testid=audit-meta]").text()).toContain("203.0.113.5");
    expect(dialog.get("[data-testid=audit-meta]").text()).toContain("marketing.promotions.manage");
    expect(dialog.get("[data-testid=audit-meta]").text()).toContain("admin_promotion_update");
    expect(dialog.get("[data-testid=audit-meta]").text()).toContain("0193b5a0-0000-7000-8000-0000000000aa");
    const rows = dialog.findAll("[data-testid=audit-field]").map((row) => [row.get("th").text(), row.get("[data-testid=field-before]").text(), row.get("[data-testid=field-after]").text()]);
    expect(rows).toEqual([
      ["name", "Stara", "Nowa"],
      ["email", "zmieniono", "zmieniono"],
      ["tags", "—", '["a","b"]'],
    ]);
    expect(dialog.get("[data-testid=audit-summary]").text()).toContain("pieces");
  });

  it("filters by the actor from the details and closes the window", async () => {
    serve({ "": { items: [entry("e1")] } }, { e1: entry("e1") });
    wrapper = await mountView();

    await wrapper.get("[data-testid=audit-view]").trigger("click");
    await flushPromises();
    await page().get("[data-testid=detail-actor]").trigger("click");
    await flushPromises();

    expect(listQueries().at(-1)).toEqual({ actorId: "staff-1" });
    expect(page().find("[data-testid=audit-dialog]").exists()).toBe(false);
  });

  it("says in the window that the details could not be read", async () => {
    serve({ "": { items: [entry("e1")] } }, { e1: 404 });
    wrapper = await mountView();

    await wrapper.get("[data-testid=audit-view]").trigger("click");
    await flushPromises();

    expect(page().get("[data-testid=audit-detail-error]").text()).toContain("Nie znaleźliśmy tego wpisu");
  });

  describe("„Eksportuj CSV”", () => {
    it("starts an export of the type audit with the filters of the list, without the paging", async () => {
      serve({ "": { items: [entry("e1")] } });
      wrapper = await mountView("/audit-log?actorId=staff-1&resourceType=promotion&resourceId=promo-1&from=2026-12-01&perPage=50");

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", {
        body: { type: "audit", filters: { actorId: "staff-1", resourceType: "promotion", resourceId: "promo-1", from: "2026-12-01" } },
      });
    });

    it("has no button for a staff member without the permission to export", async () => {
      serve({ "": { items: [entry("e1")] } });
      wrapper = await mountView("/audit-log", ["support"]);

      expect(wrapper.find("[data-testid=csv-export]").exists()).toBe(false);
    });
  });
});

describe("the fields of an entry", () => {
  it("joins the fields of before and after and shows a value as text", () => {
    expect(auditFieldRows({ a: 1 }, { b: null })).toEqual([
      { field: "a", before: "1", after: null },
      { field: "b", before: null, after: "—" },
    ]);
    expect(auditValueText({ changed: true })).toBe("zmieniono");
    expect(auditValueText({ changed: false, x: 1 })).toBe('{"changed":false,"x":1}');
    expect(auditValueText(true)).toBe("true");
  });
});

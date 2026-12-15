import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { canExport, canExportAny, exportFilters } from "@/csv/csvExport";
import type { StaffMe } from "@/stores/auth";

const mocks = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ POST: mocks.post }) }));

const CREATE = "/api/v1/admin/exports";

let wrapper: VueWrapper | undefined;

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = "";
});

// No return value: vitest would call the returned mock as a cleanup hook after each test.
beforeEach(() => {
  mocks.post.mockReset();
});

async function mountButton(filters: Record<string, string> = { q: "buty", sort: "-updatedAt" }) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "products", component: empty },
      { path: "/exports", name: "exports", component: empty },
    ],
  });
  await router.push("/");
  wrapper = mount(CsvExportButton, { props: { type: "products", filters: () => filters }, attachTo: document.body, global: { plugins: [router] } });
  return wrapper;
}

const button = () => wrapper!.get("[data-testid=csv-export]");
const status = () => wrapper!.get("[data-testid=csv-export-status]");
const failure = (status: number, body: unknown = {}) => ({ data: undefined, error: body, response: { status } });

describe("CsvExportButton", () => {
  it("starts an export of the type with the filters of the list and says so with a link to „Eksporty”", async () => {
    let answer: (value: unknown) => void = () => {};
    mocks.post.mockImplementation(() => new Promise((resolve) => (answer = resolve)));
    await mountButton();
    expect(status().attributes("role")).toBe("status");
    expect(status().text()).toBe("");

    await button().trigger("click");
    expect(button().attributes("aria-disabled")).toBe("true");
    await button().trigger("click");
    expect(mocks.post).toHaveBeenCalledTimes(1);
    expect(mocks.post).toHaveBeenCalledWith(CREATE, { body: { type: "products", filters: { q: "buty", sort: "-updatedAt" } } });

    answer({ data: { id: "e-1", status: "pending" }, response: { status: 202 } });
    await flushPromises();

    expect(button().attributes("aria-disabled")).toBeUndefined();
    expect(status().text()).toContain("Eksport dodany do kolejki.");
    const link = status().get("[data-testid=csv-export-link]");
    expect(link.text()).toBe("Przejdź do eksportów");
    expect(link.attributes("href")).toBe("/exports");
  });

  it.each([
    [422, { violations: [{ propertyPath: "filters.q", title: "Wpisz co najmniej 2 znaki." }, { propertyPath: "filters.sort", title: "Inny." }] }, "Wpisz co najmniej 2 znaki."],
    [403, {}, "Nie masz uprawnień do eksportu tej listy."],
    [404, {}, "Wybrana kategoria już nie istnieje. Wybierz inną."],
    [409, {}, "Pliki eksportów zajmują całe miejsce. Usuń stare eksporty."],
    [429, {}, "Masz już 3 eksporty w toku. Poczekaj na ich zakończenie."],
    [503, {}, OVERLOAD_MESSAGE],
    [500, {}, "Nie udało się dodać eksportu (HTTP 500)."],
  ])("says in Polish what HTTP %i means, without the link", async (code, body, message) => {
    mocks.post.mockResolvedValue(failure(code, body));
    await mountButton();

    await button().trigger("click");
    await flushPromises();

    expect(status().text()).toBe(message);
    expect(status().find("[data-testid=csv-export-link]").exists()).toBe(false);
    expect(button().attributes("aria-disabled")).toBeUndefined();
  });

  it("says that the API could not be reached when the request fails", async () => {
    mocks.post.mockRejectedValue(new TypeError("Failed to fetch"));
    await mountButton();

    await button().trigger("click");
    await flushPromises();

    expect(status().text()).toBe("Nie udało się dodać eksportu. Sprawdź połączenie z API.");
  });
});

describe("exportFilters", () => {
  it("keeps the texts and numbers of the query and drops the empty ones", () => {
    expect(exportFilters({ q: "buty", category: null, status: undefined, images: "", level: 5 })).toEqual({ q: "buty", level: "5" });
  });
});

describe("canExport", () => {
  const staff = (roles: string[]): StaffMe => (staffWith(roles));

  it("gives the orders to admin and support only, the other grids to every role", () => {
    expect(canExport(staff(["warehouse"]), "orders")).toBe(false);
    expect(canExport(staff(["support"]), "orders")).toBe(true);
    expect(canExport(staff(["marketing"]), "prices")).toBe(true);
  });

  it("opens „Eksporty” to every role and to nobody without one", () => {
    expect(canExportAny(staff(["warehouse"]))).toBe(true);
    expect(canExportAny(staff([]))).toBe(false);
    expect(canExportAny(null)).toBe(false);
  });
});

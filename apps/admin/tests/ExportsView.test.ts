import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import ListSelect from "@/components/list/ListSelect.vue";
import { POLL_INTERVAL_MS } from "@/csv/useExportList";
import { formatDate, formatDateTime, formatTime } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";
import ExportsView from "@/views/ExportsView.vue";

type Job = components["schemas"]["ExportResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), del: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, DELETE: mocks.del }) }));

const LIST = "/api/v1/admin/exports";

function job(id: string, overrides: Partial<Job> = {}): Job {
  return {
    id,
    type: "products",
    status: "completed",
    staffName: "Anna Nowak",
    filters: { status: "published" },
    filterLabels: ["Status: Opublikowany"],
    createdAt: "2026-12-07T14:30:00+00:00",
    startedAt: "2026-12-07T14:30:01+00:00",
    finishedAt: "2026-12-07T14:31:00+00:00",
    rows: 12_345,
    size: 2_621_440,
    error: null,
    expiresAt: "2027-12-07T14:30:00+00:00",
    canManage: true,
    fileName: "produkty-2026-12-07-1530.csv",
    ...overrides,
  };
}

/** Each GET of the list answers the next page of `answers` (the last one repeats). */
function serve(...answers: (Job[] | number)[]) {
  let call = 0;
  mocks.get.mockImplementation(async () => {
    const answer = answers[Math.min(call++, answers.length - 1)]!;
    if (typeof answer === "number") {
      return { data: undefined, error: {}, response: { status: answer } };
    }
    return { data: { items: answer, nextCursor: null }, response: { status: 200 } };
  });
}

const queries = () => mocks.get.mock.calls.map((call) => (call[1] as { params: { query: unknown } }).params.query);
const page = () => new DOMWrapper(document.body);

async function mountView(roles: string[] = ["marketing"], path = "/exports") {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const wrapper = mount(ExportsView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("ExportsView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.del.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
    vi.useRealTimers();
  });

  /** Chooses a value in the select of a filter by the test id of the field. */
  const pick = (testid: string, value: string) =>
    wrapper!
      .findAllComponents(ListSelect)
      .find((select) => select.props("testid") === testid)!
      .getComponent({ name: "Select" })
      .vm.$emit("update:modelValue", value);
  const flat = (value: string) => value.replace(/\s+/g, " ").trim();
  const confirmButton = (name: string) => [...document.body.querySelectorAll<HTMLButtonElement>("[role=alertdialog] button")].find((button) => flat(button.textContent ?? "") === name)!;

  it("has the H1 „Eksporty”, its crumbs and reads the first page without parameters", async () => {
    serve([job("e-1")]);
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Eksporty");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Eksporty$/);
    expect(mocks.get).toHaveBeenCalledWith(LIST, expect.anything());
    expect(queries()).toEqual([{}]);
  });

  it("shows the type, the author, the date, the filters, the status, the rows and the size of each job", async () => {
    serve([
      job("e-1"),
      job("e-2", { type: "orders", status: "failed", filterLabels: [], error: "Eksport przerwany.", rows: 0, size: 512 }),
      job("e-3", { type: "stock", status: "pending", filterLabels: ["Szukaj: 2026-12-11", "Kod: SKU-2026-01-02", "Od: 2026-12-11", "Do: 2026-12-17", "Złożone od: 2026-12-01", "Złożone do: 2026-12-05"] }),
    ]);
    wrapper = await mountView();

    const rows = wrapper.findAll("[data-testid=export-row]");
    expect(rows.map((row) => row.get("[data-testid=export-type]").text())).toEqual(["Produkty", "Zamówienia", "Stany magazynowe"]);
    expect(rows[0]!.get("[data-testid=export-author]").text()).toBe("Anna Nowak");
    expect(rows[0]!.get("[data-testid=export-created]").text()).toBe(`${formatDate("2026-12-07T14:30:00+00:00")}${formatTime("2026-12-07T14:30:00+00:00")}`);
    expect(rows[0]!.get("[data-testid=export-file-name]").text()).toBe("produkty-2026-12-07-1530.csv");
    expect(rows.map((row) => row.get("[data-testid=export-filters]").text())).toEqual(["Status: Opublikowany", "Bez filtrów", "Szukaj: 2026-12-11, Kod: SKU-2026-01-02, Od: 11.12.2026, Do: 17.12.2026, Złożone od: 01.12.2026, Złożone do: 05.12.2026"]);
    expect(rows.map((row) => row.get("[data-testid=export-status]").text())).toEqual(["Gotowy", "Błąd", "W kolejce"]);
    expect(rows[1]!.get("[data-testid=export-error]").text()).toBe("Eksport przerwany.");
    expect(flat(rows[0]!.get("[data-testid=export-rows]").text().replaceAll(" ", " "))).toBe("12 345");
    expect(rows[0]!.get("[data-testid=export-size]").text()).toBe("2,5 MB");
    expect(rows[1]!.get("[data-testid=export-size]").text()).toBe("0,5 kB");
    expect(rows[2]!.get("[data-testid=export-rows]").text()).toBe("—");
  });

  it("offers download, repeat and delete for a completed job, cancel for a running one, repeat and delete for a failed one", async () => {
    serve([job("e-1"), job("e-2", { status: "running" }), job("e-3", { status: "failed" })]);
    wrapper = await mountView();
    vi.useFakeTimers();

    const actions = (row: number) => wrapper!.findAll("[data-testid=export-row]")[row]!.findAll("button").map((button) => button.attributes("data-testid"));
    expect(actions(0)).toEqual(["export-download", "export-repeat", "export-delete"]);
    expect(actions(1)).toEqual(["export-cancel"]);
    expect(actions(2)).toEqual(["export-repeat", "export-delete"]);
  });

  it("offers no cancel and no delete for a job the staff member may not manage", async () => {
    serve([job("e-1", { canManage: false }), job("e-2", { status: "running", canManage: false }), job("e-3", { status: "failed", canManage: false })]);
    wrapper = await mountView();
    vi.useFakeTimers();

    const actions = (row: number) => wrapper!.findAll("[data-testid=export-row]")[row]!.findAll("button").map((button) => button.attributes("data-testid"));
    expect(actions(0)).toEqual(["export-download", "export-repeat"]);
    expect(actions(1)).toEqual([]);
    expect(actions(2)).toEqual(["export-repeat"]);
  });

  it("says when there are no exports yet, and shows the error of the list with a retry", async () => {
    serve([]);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=empty]").text()).toContain("Eksport uruchomisz przyciskiem „Eksportuj CSV” na liście, którą chcesz zapisać.");
    wrapper.unmount();

    serve(500, [job("e-1")]);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=exports-error]").text()).toContain("Nie udało się pobrać eksportów (HTTP 500).");
    await wrapper.get("[data-testid=retry]").trigger("click");
    await flushPromises();
    expect(wrapper.findAll("[data-testid=export-row]")).toHaveLength(1);
  });

  it("shows a skeleton before the first answer", async () => {
    mocks.get.mockReturnValue(new Promise(() => {}));
    wrapper = await mountView();

    expect(wrapper.find("[data-testid=list-loading]").exists()).toBe(true);
  });

  describe("polling", () => {
    it("reads the page again every few seconds while a job is pending or running, and stops when all are finished", async () => {
      vi.useFakeTimers();
      serve([job("e-1", { status: "pending" })], [job("e-1", { status: "running", rows: 500 })], [job("e-1", { status: "completed" })]);
      wrapper = await mountView();
      expect(mocks.get).toHaveBeenCalledTimes(1);

      await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
      expect(mocks.get).toHaveBeenCalledTimes(2);
      expect(wrapper.get("[data-testid=export-status]").text()).toBe("W toku");

      await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
      expect(mocks.get).toHaveBeenCalledTimes(3);
      expect(wrapper.get("[data-testid=export-status]").text()).toBe("Gotowy");

      await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 3);
      expect(mocks.get).toHaveBeenCalledTimes(3);
    });

    it("does not poll a page of finished jobs, stops on an error and when the view is gone", async () => {
      vi.useFakeTimers();
      serve([job("e-1")]);
      wrapper = await mountView();
      await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 2);
      expect(mocks.get).toHaveBeenCalledTimes(1);
      wrapper.unmount();

      mocks.get.mockReset();
      serve([job("e-1", { status: "running" })], 500);
      wrapper = await mountView();
      await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
      expect(mocks.get).toHaveBeenCalledTimes(2);
      await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 3);
      expect(mocks.get).toHaveBeenCalledTimes(2);
      wrapper.unmount();

      mocks.get.mockReset();
      serve([job("e-1", { status: "running" })]);
      wrapper = await mountView();
      wrapper.unmount();
      wrapper = undefined;
      await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 3);
      expect(mocks.get).toHaveBeenCalledTimes(1);
    });
  });

  describe("author filter", () => {
    it("is the administrator's: „Moje” reads only their own jobs and is kept in the address", async () => {
      serve([job("e-1")]);
      wrapper = await mountView(["admin"]);

      expect(wrapper.get("[data-testid=export-author-filter]").text()).toBe("Autor: Wszyscy");
      pick("export-author-filter", "mine");
      await flushPromises();

      expect(wrapper.router.currentRoute.value.query.author).toBe("mine");
      expect(queries().at(-1)).toEqual({ author: "mine" });
    });

    it.each([["marketing"], ["support"], ["warehouse"]] as const)("is not there for %s", async (role) => {
      serve([job("e-1")]);
      wrapper = await mountView([role]);

      expect(wrapper.find("[data-testid=export-author-filter]").exists()).toBe(false);
    });
  });

  describe("type and status filters", () => {
    it("are read from the address, sent to the API, and an unknown value is dropped", async () => {
      serve([job("e-1")]);
      wrapper = await mountView(["admin"], "/exports?type=orders&status=failed");
      expect(queries()).toEqual([{ type: "orders", status: "failed" }]);
      expect(wrapper.get("[data-testid=export-type-filter]").text()).toBe("Zamówienia");
      expect(wrapper.get("[data-testid=export-status-filter]").text()).toBe("Błąd");

      pick("export-status-filter", "completed");
      await flushPromises();
      expect(queries().at(-1)).toEqual({ type: "orders", status: "completed" });
      pick("export-type-filter", "__all__");
      await flushPromises();
      expect(queries().at(-1)).toEqual({ status: "completed" });
      expect(wrapper.router.currentRoute.value.query).toEqual({ status: "completed" });

      wrapper.unmount();
      mocks.get.mockClear();
      serve([]);
      wrapper = await mountView(["admin"], "/exports?type=nope&status=nope");
      expect(queries()).toEqual([{}]);
    });

    it("say there are no results for the filters instead of the onboarding text", async () => {
      serve([]);
      wrapper = await mountView(["admin"], "/exports?status=failed");
      expect(wrapper.get("[data-testid=empty]").text()).toContain("Brak wyników dla wybranych filtrów.");
    });
  });

  describe("actions", () => {
    it("downloads the file of a completed job from the signed address", async () => {
      serve([job("e-1")]);
      const followed: string[] = [];
      vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) {
        followed.push(this.href);
      });
      mocks.post.mockResolvedValue({ data: { url: "https://files.example/e-1.csv?sig=x" }, response: { status: 200 } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=export-download]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports/{id}/download", { params: { path: { id: "e-1" } } });
      expect(followed).toEqual(["https://files.example/e-1.csv?sig=x"]);
    });

    describe("history of the downloads (S5)", () => {
      const DETAILS = "/api/v1/admin/exports/{id}";
      function serveDetails(answer: { downloads: components["schemas"]["TransferDownloadResponse"][] } | number) {
        const list = mocks.get.getMockImplementation()!;
        mocks.get.mockImplementation(async (path: string, options: unknown) => {
          if (path !== DETAILS) {
            return list(path, options);
          }
          if (typeof answer === "number") {
            return { data: undefined, error: {}, response: { status: answer } };
          }
          return { data: { export: job("e-1"), downloads: answer.downloads }, response: { status: 200 } };
        });
      }

      it("shows the administrator who downloaded the file and when", async () => {
        serve([job("e-1"), job("e-2", { status: "running" })]);
        serveDetails({ downloads: [{ staffName: "Ewa Kowalska", at: "2026-12-07T14:40:00+00:00", clientIp: "203.0.113.7" }, { staffName: "Jan Nowak", at: "2026-12-07T15:00:00+00:00", clientIp: null }] });
        wrapper = await mountView(["admin"]);

        const actions = (row: number) => wrapper!.findAll("[data-testid=export-row]")[row]!.findAll("button").map((button) => button.attributes("data-testid"));
        expect(actions(0)).toEqual(["export-download", "export-audit", "export-repeat", "export-delete"]);
        expect(actions(1)).toEqual(["export-cancel"]);
        await wrapper.get("[data-testid=export-audit]").trigger("click");
        await flushPromises();

        expect(mocks.get).toHaveBeenCalledWith(DETAILS, { params: { path: { id: "e-1" } } });
        const entries = page().findAll("[data-testid=export-audit-entry]").map((entry) => entry.findAll("span").map((part) => flat(part.text())));
        expect(entries).toEqual([
          ["Ewa Kowalska", `${formatDateTime("2026-12-07T14:40:00+00:00")}, 203.0.113.7`],
          ["Jan Nowak", formatDateTime("2026-12-07T15:00:00+00:00")],
        ]);
        expect(page().get("[data-testid=export-audit-dialog]").text()).toContain("produkty-2026-12-07-1530.csv");
      });

      it("says when nobody downloaded the file yet", async () => {
        serve([job("e-1")]);
        serveDetails({ downloads: [] });
        wrapper = await mountView(["admin"]);

        await wrapper.get("[data-testid=export-audit]").trigger("click");
        await flushPromises();

        expect(page().get("[data-testid=export-audit-empty]").text()).toBe("Nikt jeszcze nie pobrał tego pliku.");
      });

      it("reads the list again when the job is gone, with the focus on the notice", async () => {
        serve([job("e-1")], []);
        serveDetails(404);
        wrapper = await mountView(["admin"]);

        await wrapper.get("[data-testid=export-audit]").trigger("click");
        await flushPromises();

        const notice = wrapper.get("[data-testid=exports-notice]");
        expect(notice.text()).toBe("Tego eksportu już nie ma – lista została odświeżona.");
        expect(document.activeElement).toBe(notice.element);
        expect(page().find("[data-testid=export-audit-dialog]").exists()).toBe(false);
      });

      it.each([["marketing"], ["support"], ["warehouse"]] as const)("is not offered to %s", async (role) => {
        serve([job("e-1")]);
        wrapper = await mountView([role]);

        expect(wrapper.find("[data-testid=export-audit]").exists()).toBe(false);
      });
    });

    it("reads the list again and says so when the file is not ready (409)", async () => {
      serve([job("e-1")], [job("e-1", { status: "failed" })]);
      mocks.post.mockResolvedValue({ data: undefined, error: {}, response: { status: 409 } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=export-download]").trigger("click");
      await flushPromises();

      expect(mocks.get).toHaveBeenCalledTimes(2);
      const notice = wrapper.get("[data-testid=exports-notice]");
      expect(notice.text()).toBe("Plik tego eksportu nie jest gotowy – lista została odświeżona.");
      expect(document.activeElement).toBe(notice.element);
    });

    it("repeats a job with its type and filters and reads the list again", async () => {
      serve([job("e-1", { type: "orders", filters: { q: "nowak", sort: "placedAt" } })]);
      mocks.post.mockResolvedValue({ data: job("e-2", { status: "pending" }), response: { status: 202 } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=export-repeat]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith(LIST, { body: { type: "orders", filters: { q: "nowak", sort: "placedAt" } } });
      expect(successToast).toHaveBeenCalledWith("Eksport dodany do kolejki.");
      expect(mocks.get).toHaveBeenCalledTimes(2);
    });

    it("says why a repeat was refused", async () => {
      serve([job("e-1")]);
      mocks.post.mockResolvedValue({ data: undefined, error: {}, response: { status: 429 } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=export-repeat]").trigger("click");
      await flushPromises();

      expect(wrapper.get("[data-testid=exports-notice]").text()).toBe("Masz już 3 eksporty w toku. Poczekaj na ich zakończenie.");
    });

    it("cancels a running job after the confirmation and reads the list again", async () => {
      vi.useFakeTimers();
      serve([job("e-1", { status: "running" })], [job("e-1", { status: "cancelled" })]);
      mocks.post.mockResolvedValue({ data: job("e-1", { status: "cancelled" }), response: { status: 200 } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=export-cancel]").trigger("click");
      await flushPromises();
      expect(flat(page().get("[role=alertdialog]").text())).toContain("Anulować eksport „Produkty”?");
      confirmButton("Anuluj eksport").click();
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports/{id}/cancel", { params: { path: { id: "e-1" } } });
      expect(successToast).toHaveBeenCalledWith("Eksport anulowany.");
      expect(wrapper.get("[data-testid=export-status]").text()).toBe("Anulowany");
      expect(document.body.querySelector("[role=alertdialog]")).toBeNull();
    });

    it("says in the window that the job finished before the cancellation (409), with the list read again", async () => {
      vi.useFakeTimers();
      serve([job("e-1", { status: "running" })], [job("e-1")]);
      mocks.post.mockResolvedValue({ data: undefined, error: {}, response: { status: 409 } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=export-cancel]").trigger("click");
      await flushPromises();
      confirmButton("Anuluj eksport").click();
      await flushPromises();

      expect(page().get("[data-testid=confirm-error]").text()).toBe("Ten eksport już się zakończył – lista została odświeżona.");
      expect(wrapper.get("[data-testid=export-status]").text()).toBe("Gotowy");
    });

    it("deletes a finished job after the destructive confirmation", async () => {
      serve([job("e-1")], []);
      mocks.del.mockResolvedValue({ data: undefined, response: { status: 204, ok: true } });
      wrapper = await mountView();

      await wrapper.get("[data-testid=export-delete]").trigger("click");
      await flushPromises();
      expect(flat(page().get("[role=alertdialog]").text())).toContain("Usunąć eksport „Produkty”?");
      confirmButton("Usuń eksport").click();
      await flushPromises();

      expect(mocks.del).toHaveBeenCalledWith("/api/v1/admin/exports/{id}", { params: { path: { id: "e-1" } } });
      expect(successToast).toHaveBeenCalledWith("Eksport usunięty.");
      expect(wrapper.find("[data-testid=export-row]").exists()).toBe(false);
    });
  });
});

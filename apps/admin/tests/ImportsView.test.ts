import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import ListSelect from "@/components/list/ListSelect.vue";
import type { ImportJob } from "@/csv/csvImport";
import { POLL_INTERVAL_MS } from "@/csv/useExportList";
import { formatDateTime } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";
import ImportsView from "@/views/ImportsView.vue";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), del: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, DELETE: mocks.del }), putSignedPart: vi.fn() }));

function job(id: string, overrides: Partial<ImportJob> = {}): ImportJob {
  return {
    id,
    type: "prices",
    status: "awaiting_approval",
    staffName: "Anna Nowak",
    fileName: "ceny.csv",
    size: 2048,
    createdAt: "2026-12-07T14:30:00+00:00",
    finishedAt: null,
    error: null,
    progress: 100,
    rows: 1250,
    invalidRows: 3,
    created: 0,
    changed: 1000,
    unchanged: 247,
    appliedRows: 0,
    failedRows: 0,
    hasReport: true,
    approvedByName: null,
    approvedAt: null,
    expiresAt: "2027-12-07T14:30:00+00:00",
    canManage: true,
    ...overrides,
  };
}

function serve(...answers: (ImportJob[] | number)[]) {
  let call = 0;
  mocks.get.mockImplementation(async () => {
    const answer = answers[Math.min(call++, answers.length - 1)]!;
    if (typeof answer === "number") {
      return { data: undefined, error: {}, response: { status: answer } };
    }
    return { data: { items: answer, nextCursor: null }, response: { status: 200 } };
  });
}

const page = () => new DOMWrapper(document.body);
const flat = (value: string) => value.replace(/\s+/g, " ").trim();
const confirmButton = (name: string) => [...document.body.querySelectorAll<HTMLButtonElement>("[role=alertdialog] button")].find((button) => flat(button.textContent ?? "") === name)!;

async function mountView(roles: string[] = ["admin"], path = "/imports") {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/imports", name: "imports", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const wrapper = mount(ImportsView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("ImportsView", () => {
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

  it("shows the type, the status with the progress or the error, and all, valid and invalid rows of each job", async () => {
    serve([job("i-1"), job("i-2", { status: "validating", progress: 40 }), job("i-3", { status: "failed", error: "Nie udało się odczytać pliku." })]);
    wrapper = await mountView();
    vi.useFakeTimers();

    expect(wrapper.get("h1").text()).toBe("Importy");
    const rows = wrapper.findAll("[data-testid=import-row]");
    expect(rows.map((row) => row.get("[data-testid=import-row-type]").text())).toEqual(["Ceny", "Ceny", "Ceny"]);
    expect(rows.map((row) => row.get("[data-testid=import-status]").text())).toEqual(["Do zatwierdzenia", "Walidacja", "Nieudany"]);
    expect(rows[1]!.get("[data-testid=import-progress]").text()).toBe("40%");
    expect(rows[2]!.get("[data-testid=import-error]").text()).toBe("Nie udało się odczytać pliku.");
    const counts = (row: number) => ["rows", "valid", "invalid"].map((key) => rows[row]!.get(`[data-testid=import-${key}]`).text().replace(/\s/g, " "));
    expect(counts(0)).toEqual(["1 250", "1 247", "3"]);
    expect(counts(1)).toEqual(["—", "—", "—"]);
  });

  it("shows the file name and, for a finished job, what the run saved apart from the validation", async () => {
    serve([
      job("i-1", { status: "completed_with_errors", appliedRows: 1200, failedRows: 47, approvedByName: "Jan Kowalski", finishedAt: "2026-12-07T14:45:00+00:00" }),
      job("i-2", { status: "completed", appliedRows: 1247, approvedByName: null }),
      job("i-3"),
    ]);
    wrapper = await mountView();
    vi.useFakeTimers();

    const rows = wrapper.findAll("[data-testid=import-row]");
    expect(rows[0]!.get("[data-testid=import-file-name]").text()).toBe("ceny.csv");
    expect(flat(rows[0]!.get("[data-testid=import-result]").text())).toBe("Zapisano 1 200 · błędne 47");
    expect(rows[0]!.get("[data-testid=import-approval]").text()).toBe(`zatwierdził Jan Kowalski · zakończono ${formatDateTime("2026-12-07T14:45:00+00:00")}`);
    expect(flat(rows[1]!.get("[data-testid=import-result]").text())).toBe("Zapisano 1 247");
    expect(rows[1]!.find("[data-testid=import-approval]").exists()).toBe(false);
    expect(rows[2]!.find("[data-testid=import-result]").exists()).toBe(false);
    // The validation counts stay as they were.
    expect(rows[0]!.get("[data-testid=import-invalid]").text()).toBe("3");
  });

  describe("type and status filters", () => {
    const calls = () => mocks.get.mock.calls.map((call) => (call[1] as { params: { query: unknown } }).params.query);
    const pick = (testid: string, value: string) =>
      wrapper!
        .findAllComponents(ListSelect)
        .find((select) => select.props("testid") === testid)!
        .getComponent({ name: "Select" })
        .vm.$emit("update:modelValue", value);

    it("are read from the address, sent to the API, and an unknown value is dropped", async () => {
      serve([job("i-1")]);
      wrapper = await mountView(["admin"], "/imports?type=stock&status=completed_with_errors");
      expect(calls()).toEqual([{ type: "stock", status: "completed_with_errors" }]);
      expect(wrapper.get("[data-testid=import-type-filter]").text()).toBe("Stany magazynowe");
      expect(wrapper.get("[data-testid=import-status-filter]").text()).toBe("Zakończony z błędami");

      pick("import-status-filter", "__all__");
      await flushPromises();
      expect(calls().at(-1)).toEqual({ type: "stock" });
      expect(wrapper.router.currentRoute.value.query).toEqual({ type: "stock" });

      wrapper.unmount();
      mocks.get.mockClear();
      serve([]);
      wrapper = await mountView(["admin"], "/imports?type=customers&status=nope");
      expect(calls()).toEqual([{}]);
    });

    it("say there are no results for the filters instead of the onboarding text", async () => {
      serve([]);
      wrapper = await mountView(["admin"], "/imports?status=failed");
      expect(wrapper.get("[data-testid=empty]").text()).toContain("Brak wyników dla wybranych filtrów.");
    });
  });

  it("offers approve, report and cancel awaiting the approval, cancel while working, report and delete when finished", async () => {
    serve([job("i-1"), job("i-2", { status: "running", hasReport: false }), job("i-3", { status: "completed_with_errors" }), job("i-4", { status: "completed", hasReport: false })]);
    wrapper = await mountView();
    vi.useFakeTimers();

    const actions = (row: number) => wrapper!.findAll("[data-testid=import-row]")[row]!.findAll("button").map((button) => button.attributes("data-testid"));
    expect(actions(0)).toEqual(["import-approve", "import-report", "import-audit", "import-cancel"]);
    expect(actions(1)).toEqual(["import-audit", "import-cancel"]);
    expect(actions(2)).toEqual(["import-report", "import-audit", "import-delete"]);
    expect(actions(3)).toEqual(["import-audit", "import-delete"]);
  });

  it("offers only the report and the history for a job the staff member may not manage", async () => {
    serve([job("i-1", { canManage: false }), job("i-2", { status: "running", hasReport: false, canManage: false }), job("i-3", { status: "completed_with_errors", canManage: false })]);
    wrapper = await mountView();
    vi.useFakeTimers();

    const actions = (row: number) => wrapper!.findAll("[data-testid=import-row]")[row]!.findAll("button").map((button) => button.attributes("data-testid"));
    expect(actions(0)).toEqual(["import-report", "import-audit"]);
    expect(actions(1)).toEqual(["import-audit"]);
    expect(actions(2)).toEqual(["import-report", "import-audit"]);
  });

  it("shows the administrator the operations on the files of a job, and no one else the action", async () => {
    serve([job("i-1", { status: "completed_with_errors" })]);
    wrapper = await mountView();
    mocks.get.mockResolvedValueOnce({
      data: {
        import: job("i-1"),
        audit: [
          { kind: "upload", staffName: "Anna Nowak", at: "2026-12-07T14:30:00+00:00", clientIp: "203.0.113.7" },
          { kind: "errors", staffName: "Ewa Kowal", at: "2026-12-07T15:00:00+00:00", clientIp: null },
        ],
      },
      response: { status: 200 },
    });

    await wrapper.get("[data-testid=import-audit]").trigger("click");
    await flushPromises();
    expect(mocks.get).toHaveBeenLastCalledWith("/api/v1/admin/imports/{id}", { params: { path: { id: "i-1" } } });
    const entries = page().findAll("[data-testid=import-audit-entry]").map((entry) => entry.findAll("span").map((span) => flat(span.text())));
    expect(entries).toEqual([
      ["Wysłanie pliku rozpoczęte", "Anna Nowak 07.12.2026, 15:30:00, 203.0.113.7"],
      ["Pobranie raportu błędów", "Ewa Kowal 07.12.2026, 16:00:00"],
    ]);
    wrapper.unmount();

    serve([job("i-1", { status: "completed_with_errors" })]);
    wrapper = await mountView(["marketing"]);
    expect(wrapper.find("[data-testid=import-audit]").exists()).toBe(false);
  });

  it("reads the page again while a job is validated or run, and stops when none is", async () => {
    vi.useFakeTimers();
    serve([job("i-1", { status: "running" })], [job("i-1", { status: "completed" })]);
    wrapper = await mountView();
    expect(mocks.get).toHaveBeenCalledTimes(1);

    await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
    expect(mocks.get).toHaveBeenCalledTimes(2);
    await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 3);
    expect(mocks.get).toHaveBeenCalledTimes(2);
  });

  it("offers „Nowy import” to the administrator and the warehouse and the author filter to the administrator only", async () => {
    serve([]);
    wrapper = await mountView(["admin"]);
    expect(wrapper.find("[data-testid=import-new]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=import-author-filter]").exists()).toBe(true);
    wrapper.unmount();

    wrapper = await mountView(["warehouse"]);
    expect(wrapper.find("[data-testid=import-new]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=import-author-filter]").exists()).toBe(false);
  });

  it("shows the summary of the validation before the approval and approves after it", async () => {
    serve([job("i-1")], [job("i-1", { status: "running" })]);
    mocks.post.mockResolvedValue({ data: job("i-1", { status: "running" }), response: { status: 200 } });
    wrapper = await mountView();
    vi.useFakeTimers();

    await wrapper.get("[data-testid=import-approve]").trigger("click");
    await flushPromises();
    const text = flat(page().get("[role=alertdialog]").text()).replace(/\s/g, " ");
    expect(text).toContain("Zatwierdzić import „Ceny”?");
    expect(text).toContain("Wiersze: 1 250, poprawne: 1 247, błędne: 3.");
    expect(text).toContain("Zmienione: 1 000, bez zmian: 247.");
    expect(text).toContain("Błędne wiersze zostaną pominięte");

    confirmButton("Zatwierdź import").click();
    await flushPromises();
    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/imports/{id}/approve", { params: { path: { id: "i-1" } } });
    expect(successToast).toHaveBeenCalledWith("Import zatwierdzony. Dane zmieniają się w tle.");
    expect(document.body.querySelector("[role=alertdialog]")).toBeNull();
  });

  it("says that a file without valid rows changes nothing", async () => {
    serve([job("i-1", { rows: 2, invalidRows: 2, changed: 0, unchanged: 0 })]);
    wrapper = await mountView();
    vi.useFakeTimers();

    await wrapper.get("[data-testid=import-approve]").trigger("click");
    await flushPromises();
    expect(flat(page().get("[role=alertdialog]").text())).toContain("Plik nie ma poprawnych wierszy, więc import niczego nie zmieni.");
  });

  it("says in the window that the job no longer awaits the approval (409), with the list read again", async () => {
    serve([job("i-1")], [job("i-1", { status: "cancelled" })]);
    mocks.post.mockResolvedValue({ data: undefined, error: {}, response: { status: 409 } });
    wrapper = await mountView();
    vi.useFakeTimers();

    await wrapper.get("[data-testid=import-approve]").trigger("click");
    await flushPromises();
    confirmButton("Zatwierdź import").click();
    await flushPromises();

    expect(page().get("[role=alertdialog] [role=alert]").text()).toBe("Ten import nie czeka już na zatwierdzenie – lista została odświeżona.");
    expect(mocks.get).toHaveBeenCalledTimes(2);
  });

  it("downloads the report of errors from the signed address", async () => {
    serve([job("i-1", { status: "completed_with_errors" })]);
    mocks.post.mockResolvedValue({ data: { url: "https://files.example/report" }, response: { status: 200 } });
    const opened: string[] = [];
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) {
      opened.push(this.href);
    });
    wrapper = await mountView();

    await wrapper.get("[data-testid=import-report]").trigger("click");
    await flushPromises();
    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/imports/{id}/errors/download", { params: { path: { id: "i-1" } } });
    expect(opened).toEqual(["https://files.example/report"]);
  });
});

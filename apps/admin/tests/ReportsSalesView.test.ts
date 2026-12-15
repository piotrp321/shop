import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { useAuthStore } from "@/stores/auth";
import ReportsSalesView from "@/views/ReportsSalesView.vue";

type Report = components["schemas"]["SalesReportResponse"];
type Totals = Report["current"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const totals = (gross: number, overrides: Partial<Totals> = {}): Totals => ({
  orderCount: 4,
  quantity: 6,
  net: 1_000,
  gross,
  averageOrderGross: 1_230,
  refundNet: 100,
  refundGross: 123,
  netAfterRefunds: 900,
  grossAfterRefunds: gross - 123,
  ...overrides,
});

const values = (gross: number) => ({ gross, net: gross, orderCount: 1, quantity: 2 });

const item = (id: string, name: string | null, gross: number) => ({ id, name, quantity: 3, net: gross, gross });

function report(overrides: Partial<Report> = {}): Report {
  return {
    from: "2026-11-12",
    to: "2026-12-11",
    previousFrom: "2026-10-13",
    previousTo: "2026-11-11",
    granularity: "day",
    currency: "PLN",
    current: totals(4_920),
    previous: totals(2_460),
    change: { orderCount: 0, quantity: null, net: 1250, gross: 10000, averageOrderGross: -500, refundNet: null, refundGross: 2500, netAfterRefunds: null, grossAfterRefunds: null },
    series: [
      { start: "2026-11-11T23:00:00+00:00", previousStart: "2026-10-12T22:00:00+00:00", current: values(1_000), previous: values(500) },
      { start: "2026-11-12T23:00:00+00:00", previousStart: "2026-10-13T22:00:00+00:00", current: values(3_920), previous: null },
    ],
    ranking: {
      productsByGross: [item("p-1", "Kubek", 3_000), item("p-2", null, 1_000)],
      productsByQuantity: [item("p-2", null, 1_000)],
      categoriesByGross: [item("c-1", "Kuchnia", 4_000)],
      categoriesByQuantity: [item("c-1", "Kuchnia", 4_000)],
    },
    ...overrides,
  };
}

const ok = (data: Report) => ({ data, error: undefined, response: new Response(null, { status: 200 }) });

let wrapper: VueWrapper | undefined;

beforeEach(() => {
  vi.useFakeTimers({ toFake: ["Date"] });
  // 11 December, 0:30 in Poland: still 10 December in UTC.
  vi.setSystemTime(new Date("2026-12-10T23:30:00Z"));
  mocks.get.mockReset();
  mocks.post.mockReset();
});

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = "";
  vi.useRealTimers();
});

async function mountView(path = "/reports/sales", roles: ("admin" | "marketing")[] = ["admin"]) {
  setActivePinia(createPinia());
  useAuthStore().staff = staffWith(roles);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/reports/sales", name: "reports-sales", component: empty },
      { path: "/products/:id", name: "product", component: empty },
      { path: "/exports", name: "exports", component: empty },
    ],
  });
  await router.push(path);
  wrapper = mount(ReportsSalesView, { global: { plugins: [router] }, attachTo: document.body });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

const requested = () => mocks.get.mock.calls.map((call) => (call[1] as { params: { query: { from: string; to: string } } }).params.query);
const tile = (view: VueWrapper, metric: string) => view.get(`[data-metric=${metric}]`);
// Intl separates the amount and the currency with a no-break space.
const plain = (text: string) => text.replaceAll("\u00a0", " ");

describe("ReportsSalesView", () => {
  it("asks for the last 30 days of the Polish calendar and shows the metrics with their change", async () => {
    mocks.get.mockResolvedValue(ok(report()));
    const view = await mountView();

    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/reports/sales", { params: { query: { from: "2026-11-12", to: "2026-12-11" } } });
    expect(view.findAll("h1").map((heading) => heading.text())).toEqual(["Sprzedaż"]);
    expect(view.get("[data-testid=report-status]").text()).toBe("12.11.2026 – 11.12.2026 wobec 13.10.2026 – 11.11.2026");
    expect(view.findAll("[data-testid=kpi-tile]")).toHaveLength(9);

    const gross = tile(view, "gross");
    expect(plain(gross.get("[data-testid=kpi-value]").text())).toBe("49,20 zł");
    expect(gross.get("[data-testid=kpi-trend]").text()).toBe("+100% vs poprzedni okres");
    expect(gross.get("[data-testid=kpi-trend]").classes()).toContain("text-status-success");
    expect(plain(gross.get("[data-testid=kpi-footer]").text())).toContain("24,60 zł");
    expect(tile(view, "averageOrderGross").get("[data-testid=kpi-trend]").classes()).toContain("text-status-danger");
    expect(tile(view, "orderCount").get("[data-testid=kpi-trend]").classes()).toContain("text-muted-foreground");
    expect(tile(view, "quantity").get("[data-testid=kpi-trend]").text()).toBe("brak danych do porównania");
    // More refunds are bad news.
    expect(tile(view, "refundGross").get("[data-testid=kpi-trend]").text()).toBe("+25% vs poprzedni okres");
    expect(tile(view, "refundGross").get("[data-testid=kpi-trend]").classes()).toContain("text-status-danger");
  });

  it("puts a preset in the address and loads its days", async () => {
    mocks.get.mockResolvedValue(ok(report()));
    const view = await mountView("/reports/sales?range=previous-month");
    expect(requested()).toEqual([{ from: "2026-11-01", to: "2026-11-30" }]);

    await view.router.replace({ query: { range: "yesterday" } });
    await flushPromises();

    expect(requested().at(-1)).toEqual({ from: "2026-12-10", to: "2026-12-10" });
  });

  it("checks an own range before it goes to the address", async () => {
    mocks.get.mockResolvedValue(ok(report()));
    const view = await mountView("/reports/sales?from=2026-01-01&to=2026-01-31");
    expect(requested()).toEqual([{ from: "2026-01-01", to: "2026-01-31" }]);

    await view.get("[data-testid=custom-from]").setValue("2026-02-10");
    await view.get("[data-testid=custom-to]").setValue("2026-02-01");
    await view.get("[data-testid=custom-range]").trigger("submit");
    expect(view.get("[data-testid=custom-error]").text()).toBe("Data „Od” nie może być późniejsza niż „Do”.");
    expect(view.get("[data-testid=custom-to]").attributes("aria-invalid")).toBe("true");
    expect(mocks.get).toHaveBeenCalledTimes(1);

    await view.get("[data-testid=custom-from]").setValue("2026-02-01");
    await view.get("[data-testid=custom-to]").setValue("2026-02-10");
    await view.get("[data-testid=custom-range]").trigger("submit");
    await flushPromises();

    expect(view.router.currentRoute.value.query).toEqual({ from: "2026-02-01", to: "2026-02-10" });
    expect(requested().at(-1)).toEqual({ from: "2026-02-01", to: "2026-02-10" });
  });

  it("shows the messages of a refused range and no report", async () => {
    mocks.get.mockResolvedValue({
      data: undefined,
      error: { violations: [{ propertyPath: "to", title: "Zakres raportu może mieć najwyżej 3660 dni." }] },
      response: new Response(null, { status: 400 }),
    });
    const view = await mountView("/reports/sales?from=2000-01-01&to=2031-01-01");

    expect(view.get("[data-testid=report-error]").text()).toContain("Zakres raportu może mieć najwyżej 3660 dni.");
    expect(view.find("[data-testid=sales-metrics]").exists()).toBe(false);
  });

  it("says that the report failed and loads it again on request", async () => {
    mocks.get.mockRejectedValueOnce(new TypeError("Failed to fetch")).mockResolvedValue(ok(report()));
    const view = await mountView();
    expect(view.get("[data-testid=report-error]").text()).toContain("Sprawdź połączenie z API.");

    await view.get("[data-testid=report-retry]").trigger("click");
    await flushPromises();

    expect(view.find("[data-testid=report-error]").exists()).toBe(false);
    expect(view.find("[data-testid=sales-metrics]").exists()).toBe(true);
  });

  it("shows skeletons until the first report and drops the answer for a range left behind", async () => {
    let answerOld: (value: unknown) => void = () => undefined;
    mocks.get.mockReturnValueOnce(new Promise((resolve) => (answerOld = resolve))).mockResolvedValue(ok(report({ current: totals(7_000) })));
    const view = await mountView();
    expect(view.find("[data-testid=report-loading]").exists()).toBe(true);
    expect(view.get("[data-testid=report-status]").text()).toBe("Wczytuję raport…");

    await view.router.replace({ query: { range: "7d" } });
    await flushPromises();
    answerOld(ok(report({ current: totals(1) })));
    await flushPromises();

    expect(plain(tile(view, "gross").get("[data-testid=kpi-value]").text())).toBe("70,00 zł");
  });

  it("ranks by the gross, then by the pieces; a product links to its form, a removed one is named so", async () => {
    mocks.get.mockResolvedValue(ok(report()));
    const view = await mountView();
    const products = view.get("[data-testid=ranking-product]");

    const rows = products.findAll("[data-testid=ranking-row]");
    expect(rows.map((row) => plain(row.text()))).toEqual(["1Kubek330,00 zł", "2Produkt usunięty z katalogu310,00 zł"]);
    expect(rows[0]?.get("a").attributes("href")).toBe("/products/p-1");
    expect(rows[1]?.find("a").exists()).toBe(false);

    const byPieces = products.get("[data-testid=ranking-product-order]").findAll("button")[1];
    await byPieces?.trigger("click");

    expect(byPieces?.attributes("aria-pressed")).toBe("true");
    expect(products.findAll("[data-testid=ranking-row]")).toHaveLength(1);
  });

  it("says when a period sold nothing", async () => {
    const quiet = report({
      series: [{ start: "2026-11-11T23:00:00+00:00", previousStart: "2026-10-12T22:00:00+00:00", current: values(0), previous: values(0) }],
      ranking: { productsByGross: [], productsByQuantity: [], categoriesByGross: [], categoriesByQuantity: [] },
    });
    mocks.get.mockResolvedValue(ok(quiet));
    const view = await mountView();

    expect(view.find("[data-testid=chart-empty]").exists()).toBe(true);
    expect(view.findAll("[data-testid=ranking-empty]")).toHaveLength(2);
  });

  it("draws both periods, breaks the line where the period before has no bucket and shows a bucket from the keyboard", async () => {
    mocks.get.mockResolvedValue(ok(report()));
    const view = await mountView();

    expect(view.get("[data-testid=chart-current]").attributes("d")).toMatch(/^M0\.0,[\d.]+L1000\.0,[\d.]+$/);
    expect(view.get("[data-testid=chart-previous]").attributes("d")).toMatch(/^M0\.0,[\d.]+$/);
    const table = view.get("[data-testid=chart-table]");
    expect(table.findAll("tbody tr").map((row) => row.findAll("td").map((cell) => plain(cell.text())))).toEqual([
      ["10,00 zł", "wt., 13.10.2026", "5,00 zł"],
      ["39,20 zł", "śr., 14.10.2026", "—"],
    ]);

    const chart = view.get("[data-testid=sales-chart]");
    await chart.trigger("focus");
    await chart.trigger("keydown", { key: "Home" });
    expect(plain(view.get("[data-testid=chart-tooltip]").text())).toContain("10,00 zł");

    await view.get("[data-testid=chart-metric]").findAll("button")[2]?.trigger("click");
    expect(view.get("[data-testid=chart-tooltip]").text()).toContain("1");
    expect(table.get("caption").text()).toContain("Zamówienia");
  });

  it("keeps the bucket that only the longer period before has", async () => {
    const longer = report({
      from: "2031-10-27",
      to: "2031-10-27",
      granularity: "hour",
      series: [
        { start: "2031-10-26T23:00:00+00:00", previousStart: "2031-10-25T22:00:00+00:00", current: values(1_000), previous: values(500) },
        { start: null, previousStart: "2031-10-26T22:00:00+00:00", current: null, previous: values(700) },
      ],
    });
    mocks.get.mockResolvedValue(ok(longer));
    const view = await mountView();

    expect(view.get("[data-testid=chart-current]").attributes("d")).toMatch(/^M0\.0,[\d.]+$/);
    expect(view.get("[data-testid=chart-previous]").attributes("d")).toMatch(/^M0\.0,[\d.]+L1000\.0,[\d.]+$/);
    const rows = view.get("[data-testid=chart-table]").findAll("tbody tr");
    expect(rows.map((row) => row.findAll("th, td").map((cell) => plain(cell.text())))).toEqual([
      ["27.10.2031, 00:00", "10,00 zł", "26.10.2031, 00:00", "5,00 zł"],
      ["—", "—", "26.10.2031, 23:00", "7,00 zł"],
    ]);

    const chart = view.get("[data-testid=sales-chart]");
    await chart.trigger("focus");
    await chart.trigger("keydown", { key: "End" });
    expect(plain(view.get("[data-testid=chart-tooltip]").text())).toContain("7,00 zł");
    expect(view.findAll("[data-testid=chart-label]").map((label) => label.text())).toEqual(["00:00"]);
  });

  it("exports the days of the range in CSV, for an administrator only", async () => {
    mocks.get.mockResolvedValue(ok(report()));
    mocks.post.mockResolvedValue({ data: { id: "e-1" }, error: undefined, response: new Response(null, { status: 201 }) });
    const view = await mountView("/reports/sales?range=today");

    await view.get("[data-testid=csv-export]").trigger("click");
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "sales_report", filters: { from: "2026-12-11", to: "2026-12-11" } } });
    view.unmount();
    wrapper = await mountView("/reports/sales", ["marketing"]);
    expect(wrapper.find("[data-testid=csv-export]").exists()).toBe(false);
  });
});

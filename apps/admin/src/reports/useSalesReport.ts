import { ref, type Ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import { violationsOf } from "@/api/problem";
import type { components } from "@/api/schema";
import type { DayRange } from "./salesRange";

export type SalesReport = components["schemas"]["SalesReportResponse"];

/**
 * Loads the sales report of the range whenever the range changes. The report of the range before stays on screen while
 * the next one loads; only the newest request may change the state, so a slow answer for an older range is dropped.
 * A refused range (400) shows the messages of the API; any other failure says so and keeps nothing stale.
 */
export function useSalesReport(range: Ref<DayRange>) {
  const report = ref<SalesReport | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    const { from, to } = range.value;
    loading.value = true;
    error.value = null;
    try {
      const result = await getApiClient().GET("/api/v1/admin/reports/sales", { params: { query: { from, to } } });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        report.value = result.data;
        return;
      }
      report.value = null;
      const titles = result.response.status === 400 ? violationsOf(result.error).map((violation) => violation.title) : [];
      error.value = titles.length > 0 ? titles.join(" ") : `Nie udało się pobrać raportu sprzedaży (HTTP ${result.response.status}).`;
    } catch {
      if (request === latest) {
        report.value = null;
        error.value = "Nie udało się pobrać raportu sprzedaży. Sprawdź połączenie z API.";
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  watch(() => `${range.value.from}/${range.value.to}`, () => void load(), { immediate: true });

  return { report, loading, error, reload: load };
}

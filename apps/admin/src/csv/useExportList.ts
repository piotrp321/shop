import { computed, onUnmounted, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { createExport, EXPORT_STATUSES, type ExportJob, type ExportType, isExportType } from "./csvExport";

export type ExportAuthor = "mine" | "all";
export type ExportStatus = ExportJob["status"];

/** The page sizes of the list; 25 is the default of the API, so it is not sent. */
export const PER_PAGE_OPTIONS = [10, 25, 50];
export const DEFAULT_PER_PAGE = 25;

/** How often the page is read again while a job on it is pending or running. */
export const POLL_INTERVAL_MS = 3000;

/** How an action on a job ended: `refreshed` when the list was read again because the job was not as shown. */
export type ExportActionResult = { status: "done" } | { status: "download"; url: string } | { status: "refreshed"; message: string } | { status: "failed"; message: string };

/** An action that did not happen: the list read again, or the reason. */
type ExportActionMiss = Extract<ExportActionResult, { message: string }>;

export type ExportDownload = components["schemas"]["TransferDownloadResponse"];

const NOT_FOUND_MESSAGE = "Tego eksportu już nie ma – lista została odświeżona.";

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return "Nie masz dostępu do eksportów.";
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać eksportów (HTTP ${status}).`;
  }
}

export const isActive = (job: ExportJob): boolean => job.status === "pending" || job.status === "running";

/**
 * The export jobs (docs/features/csv-transfer/spec.md, P2), newest first, in pages of 10, 25 or 50. The author filter
 * (`mine` or `all`, the administrator's only: the API shows the others their own jobs either way) and the page size live
 * in the address, the paging is `useCursorPager`. While a job on the page is pending or running the page is read again
 * every `POLL_INTERVAL_MS`; the polling stops when none is, on an error and when the list is gone.
 *
 * The actions answer what happened; a job that is no longer as shown (409, 404) loads the page again.
 */
export function useExportList() {
  const url = useListUrlState({
    author: {
      parse: (raw) => (raw === "mine" || raw === "all" ? raw : null),
      fallback: "all",
    } satisfies ListParam<ExportAuthor, ExportAuthor>,
    type: {
      parse: (raw) => (isExportType(raw) ? raw : null),
      fallback: null,
    } satisfies ListParam<ExportType, null>,
    status: {
      parse: (raw) => (Object.hasOwn(EXPORT_STATUSES, raw) ? (raw as ExportStatus) : null),
      fallback: null,
    } satisfies ListParam<ExportStatus, null>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<ExportJob>> {
    const apiQuery: { author?: ExportAuthor; type?: ExportType; status?: ExportStatus; after?: string; perPage?: number } = {};
    if (query.author !== "all") {
      apiQuery.author = query.author;
    }
    if (query.type !== null) {
      apiQuery.type = query.type;
    }
    if (query.status !== null) {
      apiQuery.status = query.status;
    }
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/exports", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.nextCursor };
      }
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać eksportów. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  // ---- Polling: one timer, set again after every answer while a job on the page is not finished ----
  const polling = computed(() => pager.items.value.some(isActive) && pager.error.value === null && !pager.loading.value);
  let timer: ReturnType<typeof setTimeout> | null = null;
  function stopPolling(): void {
    if (timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
  }
  watch(
    polling,
    (on) => {
      stopPolling();
      if (on) {
        timer = setTimeout(() => {
          timer = null;
          void pager.refresh();
        }, POLL_INTERVAL_MS);
      }
    },
    { immediate: true },
  );
  onUnmounted(stopPolling);

  function setAuthor(author: ExportAuthor): void {
    url.set({ author });
  }

  function setType(type: ExportType | null): void {
    url.set({ type });
  }

  function setStatus(status: ExportStatus | null): void {
    url.set({ status });
  }

  /** True while the author, the type or the status is set: the list is then empty „for the filters”. */
  const filtered = computed(() => url.query.value.author !== "all" || url.query.value.type !== null || url.query.value.status !== null);

  function setPerPage(size: number): void {
    url.set({ perPage: size });
  }

  /** The answers every action shares: a job that is gone, or that changed (409), loads the page again. */
  async function settle(status: number, conflict: string, failure: string): Promise<ExportActionMiss> {
    switch (status) {
      case 404:
        await pager.refresh();
        return { status: "refreshed", message: NOT_FOUND_MESSAGE };
      case 409:
        await pager.refresh();
        return { status: "refreshed", message: conflict };
      case 403:
        return { status: "failed", message: "Nie masz uprawnień do tego eksportu." };
      case 503:
        return { status: "failed", message: "Serwer jest chwilowo przeciążony. Spróbuj ponownie za chwilę." };
      default:
        return { status: "failed", message: `${failure} (HTTP ${status}).` };
    }
  }

  const OFFLINE = "Sprawdź połączenie z API.";

  /** A signed address of the file, valid for 60 s: the view opens it at once. */
  async function download(job: ExportJob): Promise<ExportActionResult> {
    try {
      const result = await getApiClient().POST("/api/v1/admin/exports/{id}/download", { params: { path: { id: job.id } } });
      if (result.data) {
        return { status: "download", url: result.data.url };
      }
      return await settle(result.response.status, "Plik tego eksportu nie jest gotowy – lista została odświeżona.", "Nie udało się pobrać pliku");
    } catch {
      return { status: "failed", message: `Nie udało się pobrać pliku. ${OFFLINE}` };
    }
  }

  async function cancel(job: ExportJob): Promise<ExportActionResult> {
    try {
      const result = await getApiClient().POST("/api/v1/admin/exports/{id}/cancel", { params: { path: { id: job.id } } });
      if (result.data) {
        await pager.refresh();
        return { status: "done" };
      }
      return await settle(result.response.status, "Ten eksport już się zakończył – lista została odświeżona.", "Nie udało się anulować eksportu");
    } catch {
      return { status: "failed", message: `Nie udało się anulować eksportu. ${OFFLINE}` };
    }
  }

  async function remove(job: ExportJob): Promise<ExportActionResult> {
    try {
      const result = await getApiClient().DELETE("/api/v1/admin/exports/{id}", { params: { path: { id: job.id } } });
      if (result.response.ok) {
        await pager.refresh();
        return { status: "done" };
      }
      return await settle(result.response.status, "Ten eksport jest w toku – anuluj go, zanim go usuniesz. Lista została odświeżona.", "Nie udało się usunąć eksportu");
    } catch {
      return { status: "failed", message: `Nie udało się usunąć eksportu. ${OFFLINE}` };
    }
  }

  /** The audit of the downloads of the file (S5), the administrator's: who downloaded it and when, the oldest first. */
  async function downloadsOf(job: ExportJob): Promise<{ status: "audit"; downloads: ExportDownload[] } | ExportActionMiss> {
    try {
      const result = await getApiClient().GET("/api/v1/admin/exports/{id}", { params: { path: { id: job.id } } });
      if (result.data) {
        return { status: "audit", downloads: result.data.downloads ?? [] };
      }
      return await settle(result.response.status, NOT_FOUND_MESSAGE, "Nie udało się pobrać historii pobrań");
    } catch {
      return { status: "failed", message: `Nie udało się pobrać historii pobrań. ${OFFLINE}` };
    }
  }

  /** „Ponów”: a new job of the same grid with the same filters (E9). */
  async function repeat(job: ExportJob): Promise<ExportActionResult> {
    const result = await createExport(job.type, job.filters);
    if ("error" in result) {
      return { status: "failed", message: result.error };
    }
    await pager.refresh();
    return { status: "done" };
  }

  return {
    query: url.query,
    items: pager.items,
    loading: pager.loading,
    loaded: pager.loaded,
    error: pager.error,
    forbidden: pager.forbidden,
    hasPrevious: pager.hasPrevious,
    hasNext: pager.hasNext,
    pageNumber: pager.pageNumber,
    range: pager.range,
    total: pager.total,
    setAuthor,
    setType,
    setStatus,
    filtered,
    clearFilters: () => url.set({ author: "all", type: null, status: null }),
    setPerPage,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
    download,
    downloadsOf,
    cancel,
    remove,
    repeat,
  };
}

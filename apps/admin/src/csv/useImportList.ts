import { computed, onUnmounted, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { IMPORT_STATUSES, type ImportJob, type ImportType, isImportType } from "./csvImport";
import { DEFAULT_PER_PAGE, type ExportAuthor, PER_PAGE_OPTIONS, POLL_INTERVAL_MS } from "./useExportList";

export type ImportAuthor = ExportAuthor;
export type ImportStatus = ImportJob["status"];

/** How an action on a job ended: `refreshed` when the list was read again because the job was not as shown. */
export type ImportActionResult = { status: "done" } | { status: "download"; url: string } | { status: "refreshed"; message: string } | { status: "failed"; message: string };

type ImportActionMiss = Extract<ImportActionResult, { message: string }>;

/** An operation on the files of a job (S5): the upload started, completed or cancelled, or the report downloaded. */
export type ImportAuditEntry = components["schemas"]["ImportAuditResponse"];

const NOT_FOUND_MESSAGE = "Tego importu już nie ma – lista została odświeżona.";
const OFFLINE = "Sprawdź połączenie z API.";

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return "Nie masz dostępu do importów.";
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać importów (HTTP ${status}).`;
  }
}

/** A job the workers still read: the list is read again until it is not. */
export const isWorking = (job: ImportJob): boolean => job.status === "validating" || job.status === "running";

/** A job that may still be stopped (I1, I4): before its file, while it is read, awaiting the approval and running. */
export const isCancellable = (job: ImportJob): boolean => job.status === "pending" || isWorking(job) || job.status === "awaiting_approval";

/**
 * The import jobs (docs/features/csv-transfer/spec.md, P3), newest first, with the filter and the page size of the exports
 * (`useExportList`) in the address. While a job on the page is validated or run the page is read again every
 * `POLL_INTERVAL_MS`. The actions answer what happened; a job that is no longer as shown (409, 404) loads the page again.
 */
export function useImportList() {
  const url = useListUrlState({
    author: {
      parse: (raw) => (raw === "mine" || raw === "all" ? raw : null),
      fallback: "all",
    } satisfies ListParam<ImportAuthor, ImportAuthor>,
    type: {
      parse: (raw) => (isImportType(raw) ? raw : null),
      fallback: null,
    } satisfies ListParam<ImportType, null>,
    status: {
      parse: (raw) => (Object.hasOwn(IMPORT_STATUSES, raw) ? (raw as ImportStatus) : null),
      fallback: null,
    } satisfies ListParam<ImportStatus, null>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  async function fetchPage({ query, after, signal }: PageRequest<typeof url.query.value>): Promise<PageResult<ImportJob>> {
    const apiQuery: { author?: ImportAuthor; type?: ImportType; status?: ImportStatus; after?: string; perPage?: number } = {};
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
      const result = await getApiClient().GET("/api/v1/admin/imports", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.nextCursor };
      }
      return { error: failureMessage(result.response.status), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać importów. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  const polling = computed(() => pager.items.value.some(isWorking) && pager.error.value === null && !pager.loading.value);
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

  async function settle(status: number, conflict: string, failure: string): Promise<ImportActionMiss> {
    switch (status) {
      case 404:
        await pager.refresh();
        return { status: "refreshed", message: NOT_FOUND_MESSAGE };
      case 409:
        await pager.refresh();
        return { status: "refreshed", message: conflict };
      case 403:
        return { status: "failed", message: "Nie masz uprawnień do tego importu." };
      case 503:
        return { status: "failed", message: OVERLOAD_MESSAGE };
      default:
        return { status: "failed", message: `${failure} (HTTP ${status}).` };
    }
  }

  const path = (job: ImportJob) => ({ params: { path: { id: job.id } } });

  async function approve(job: ImportJob): Promise<ImportActionResult> {
    try {
      const result = await getApiClient().POST("/api/v1/admin/imports/{id}/approve", path(job));
      if (result.data) {
        await pager.refresh();
        return { status: "done" };
      }
      return await settle(result.response.status, "Ten import nie czeka już na zatwierdzenie – lista została odświeżona.", "Nie udało się zatwierdzić importu");
    } catch {
      return { status: "failed", message: `Nie udało się zatwierdzić importu. ${OFFLINE}` };
    }
  }

  async function cancel(job: ImportJob): Promise<ImportActionResult> {
    try {
      const result = await getApiClient().POST("/api/v1/admin/imports/{id}/cancel", path(job));
      if (result.data) {
        await pager.refresh();
        return { status: "done" };
      }
      return await settle(result.response.status, "Tego importu nie można już anulować – lista została odświeżona.", "Nie udało się anulować importu");
    } catch {
      return { status: "failed", message: `Nie udało się anulować importu. ${OFFLINE}` };
    }
  }

  async function remove(job: ImportJob): Promise<ImportActionResult> {
    try {
      const result = await getApiClient().DELETE("/api/v1/admin/imports/{id}", path(job));
      if (result.response.ok) {
        await pager.refresh();
        return { status: "done" };
      }
      return await settle(result.response.status, "Ten import jest w toku – anuluj go, zanim go usuniesz. Lista została odświeżona.", "Nie udało się usunąć importu");
    } catch {
      return { status: "failed", message: `Nie udało się usunąć importu. ${OFFLINE}` };
    }
  }

  /** A signed address of the report of errors, valid for 60 s: the view opens it at once. */
  async function report(job: ImportJob): Promise<ImportActionResult> {
    try {
      const result = await getApiClient().POST("/api/v1/admin/imports/{id}/errors/download", path(job));
      if (result.data) {
        return { status: "download", url: result.data.url };
      }
      return await settle(result.response.status, "Raport błędów tego importu nie jest gotowy – lista została odświeżona.", "Nie udało się pobrać raportu błędów");
    } catch {
      return { status: "failed", message: `Nie udało się pobrać raportu błędów. ${OFFLINE}` };
    }
  }

  /** The operations on the files of the job (S5), the administrator's, the oldest first. */
  async function auditOf(job: ImportJob): Promise<{ status: "audit"; entries: ImportAuditEntry[] } | ImportActionMiss> {
    try {
      const result = await getApiClient().GET("/api/v1/admin/imports/{id}", path(job));
      if (result.data) {
        return { status: "audit", entries: result.data.audit ?? [] };
      }
      return await settle(result.response.status, NOT_FOUND_MESSAGE, "Nie udało się pobrać historii operacji");
    } catch {
      return { status: "failed", message: `Nie udało się pobrać historii operacji. ${OFFLINE}` };
    }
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
    setAuthor: (author: ImportAuthor) => url.set({ author }),
    setType: (type: ImportType | null) => url.set({ type }),
    setStatus: (status: ImportStatus | null) => url.set({ status }),
    filtered: computed(() => url.query.value.author !== "all" || url.query.value.type !== null || url.query.value.status !== null),
    clearFilters: () => url.set({ author: "all", type: null, status: null }),
    setPerPage: (size: number) => url.set({ perPage: size }),
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
    refresh: pager.refresh,
    approve,
    cancel,
    remove,
    report,
    auditOf,
  };
}

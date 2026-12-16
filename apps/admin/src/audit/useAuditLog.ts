import { computed, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail, violationsOf } from "@/api/problem";
import type { components } from "@/api/schema";
import { useDayPreset, useDayRangeFields, validDay } from "@/composables/dayRange";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";
import { type ExportFilters, exportFilters } from "@/csv/csvExport";

export type AuditEntry = components["schemas"]["AuditEntryResponse"];

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do dziennika zmian.";
export const EMPTY_MESSAGE = "Nie ma jeszcze zapisanych zmian.";

export const PER_PAGE_OPTIONS = [10, 25, 50, 100];
export const DEFAULT_PER_PAGE = 25;

/** The longest value of an identifier or a type the address takes; the API judges the rest. */
const MAX_VALUE_LENGTH = 100;

const text = (raw: string): string | null => (raw.length <= MAX_VALUE_LENGTH ? raw : null);

interface AuditQuery {
  actorId?: string;
  resourceType?: string;
  resourceId?: string;
  action?: string;
  from?: string;
  to?: string;
  after?: string;
  perPage?: number;
}

function failureMessage(status: number, body: unknown): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 400:
    case 422:
      return violationsOf(body)[0]?.title ?? problemDetail(body) ?? `Nieprawidłowe filtry dziennika (HTTP ${status}).`;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać dziennika zmian (HTTP ${status}).`;
  }
}

/**
 * The audit trail of the panel (docs/features/audit-log/spec.md, „Odczyt”): the changes newest first with the filters of
 * the actor, of the resource (a type, and with it one resource), of the action and of the days (a preset or an own range),
 * all in the address (`useListUrlState`), and the paging by the cursor of the API (`useCursorPager`). The panel computes
 * nothing: it shows what the API sent. A resource id without its type is no filter (the API refuses it).
 */
export function useAuditLog() {
  const url = useListUrlState({
    actorId: { parse: text, fallback: null } satisfies ListParam<string, null>,
    resourceType: { parse: text, fallback: null } satisfies ListParam<string, null>,
    resourceId: { parse: text, fallback: null } satisfies ListParam<string, null>,
    action: { parse: text, fallback: null } satisfies ListParam<string, null>,
    from: { parse: validDay, fallback: null } satisfies ListParam<string, null>,
    to: { parse: validDay, fallback: null } satisfies ListParam<string, null>,
    perPage: {
      parse: (raw) => PER_PAGE_OPTIONS.find((size) => String(size) === raw) ?? null,
      fallback: DEFAULT_PER_PAGE,
    } satisfies ListParam<number, number>,
  });

  type Query = typeof url.query.value;

  /** The filters as the API takes them: the id of a resource only with its type. */
  function apiFilters(query: Query): AuditQuery {
    const filters: AuditQuery = {};
    if (query.actorId !== null) {
      filters.actorId = query.actorId;
    }
    if (query.resourceType !== null) {
      filters.resourceType = query.resourceType;
      if (query.resourceId !== null) {
        filters.resourceId = query.resourceId;
      }
    }
    if (query.action !== null) {
      filters.action = query.action;
    }
    if (query.from !== null) {
      filters.from = query.from;
    }
    if (query.to !== null) {
      filters.to = query.to;
    }
    return filters;
  }

  async function fetchPage({ query, after, signal }: PageRequest<Query>): Promise<PageResult<AuditEntry>> {
    const apiQuery = apiFilters(query);
    if (query.perPage !== DEFAULT_PER_PAGE) {
      apiQuery.perPage = query.perPage;
    }
    if (after) {
      apiQuery.after = after;
    }
    try {
      const result = await getApiClient().GET("/api/v1/admin/audit-entries", { params: { query: apiQuery }, signal });
      if (result.data) {
        return { items: result.data.items, next: result.data.nextCursor ?? null, total: result.data.total ?? null };
      }
      return { error: failureMessage(result.response.status, result.error), forbidden: result.response.status === 403, status: result.response.status };
    } catch {
      return { error: "Nie udało się pobrać dziennika zmian. Sprawdź połączenie z API." };
    }
  }

  const pager = useCursorPager(fetchPage, url.query, url.pager);

  const days = useDayRangeFields(() => ({ from: url.query.value.from, to: url.query.value.to }));
  const { customRange, dayPreset, selectDayPreset } = useDayPreset(days, () => ({ from: url.query.value.from, to: url.query.value.to }), () => applyRange());

  // The actor the filter was set from, with its name for the chip. The name counts only for the id of the filter it was
  // read with: an address alone (entering the page, Back, a typed id) has only the id.
  const chosenActor = ref<{ id: string; name: string | null } | null>(null);
  const actorName = computed(() => (chosenActor.value !== null && chosenActor.value.id === url.query.value.actorId ? chosenActor.value.name : null));

  watch(url.address, () => {
    days.sync();
    if (url.query.value.from === null && url.query.value.to === null) {
      customRange.value = false;
    }
  });

  const filterCount = computed(() => {
    const { actorId, resourceType, action, from, to } = url.query.value;
    return [actorId, resourceType, action, from ?? to].filter((value) => value !== null).length;
  });
  const filtered = computed(() => filterCount.value > 0);

  function applyRange(): void {
    if (days.rangeError.value === null) {
      url.set({ from: days.fromDay.value, to: days.toDay.value });
    }
  }

  function setFrom(day: string): void {
    days.fromField.value = day;
    applyRange();
  }

  function setTo(day: string): void {
    days.toField.value = day;
    applyRange();
  }

  /** The changes of one actor (a click on the name in a row or in the details), also of an account that no longer exists. */
  function setActor(id: string, name: string | null): void {
    chosenActor.value = { id, name };
    url.set({ actorId: id });
  }

  function clearActor(): void {
    url.set({ actorId: null });
  }

  /** The changes of one resource; without an id every resource of the type. */
  function setResource(type: string | null, id: string | null = null): void {
    url.set({ resourceType: type, resourceId: type === null ? null : id });
  }

  function setAction(action: string | null): void {
    url.set({ action });
  }

  function setPerPage(size: number): void {
    url.set({ perPage: size });
  }

  function clearFilters(): void {
    chosenActor.value = null;
    customRange.value = false;
    days.fromField.value = "";
    days.toField.value = "";
    url.clear();
  }

  /** The filters of „Eksportuj CSV”: the ones of the list, without the paging. */
  function filtersOfExport(): ExportFilters {
    return exportFilters(apiFilters(url.query.value));
  }

  return {
    query: url.query,
    actorName,
    fromField: days.fromField,
    toField: days.toField,
    rangeError: days.rangeError,
    dayBounds: days.dayBounds,
    dayPreset,
    filterCount,
    filtered,
    exportFilters: filtersOfExport,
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
    selectDayPreset,
    setFrom,
    setTo,
    setActor,
    clearActor,
    setResource,
    setAction,
    setPerPage,
    clearFilters,
    goNext: pager.goNext,
    goPrevious: pager.goPrevious,
    retry: pager.retry,
  };
}

/** How the details of an entry were read: the entry, or what the window says. */
export type AuditDetailResult = { entry: AuditEntry } | { error: string };

/** Reads one entry with its `before` and `after` (`GET /api/v1/admin/audit-entries/{id}`). */
export async function readAuditEntry(id: string, signal?: AbortSignal): Promise<AuditDetailResult> {
  try {
    const result = await getApiClient().GET("/api/v1/admin/audit-entries/{id}", { params: { path: { id } }, signal });
    if (result.data) {
      return { entry: result.data };
    }
    switch (result.response.status) {
      case 403:
        return { error: FORBIDDEN_MESSAGE };
      case 404:
        return { error: "Nie znaleźliśmy tego wpisu. Mógł wygasnąć i zostać usunięty." };
      case 503:
        return { error: OVERLOAD_MESSAGE };
      default:
        return { error: `Nie udało się pobrać szczegółów wpisu (HTTP ${result.response.status}).` };
    }
  } catch {
    return { error: "Nie udało się pobrać szczegółów wpisu. Sprawdź połączenie z API." };
  }
}

/** One field of the details: its name and the values before and after, as the text the window shows. */
export interface AuditFieldRow {
  field: string;
  before: string | null;
  after: string | null;
}

export const CHANGED_MARKER = "zmieniono";

/** A value of a field as text: the marker of personal data (`{"changed": true}`) as „zmieniono”, a structure as JSON. */
export function auditValueText(value: unknown): string {
  if (value === null || value === undefined) {
    return "—";
  }
  if (typeof value === "string") {
    return value;
  }
  if (typeof value === "object" && !Array.isArray(value)) {
    const keys = Object.keys(value);
    if (keys.length === 1 && keys[0] === "changed" && (value as { changed: unknown }).changed === true) {
      return CHANGED_MARKER;
    }
  }
  return typeof value === "object" ? JSON.stringify(value) : String(value);
}

/** The union of the fields of `before` and `after`, in the order they came (the fields of `before` first). */
export function auditFieldRows(before: Record<string, unknown> | null | undefined, after: Record<string, unknown> | null | undefined): AuditFieldRow[] {
  const fields = [...new Set([...Object.keys(before ?? {}), ...Object.keys(after ?? {})])];
  return fields.map((field) => ({
    field,
    before: before !== null && before !== undefined && Object.hasOwn(before, field) ? auditValueText(before[field]) : null,
    after: after !== null && after !== undefined && Object.hasOwn(after, field) ? auditValueText(after[field]) : null,
  }));
}

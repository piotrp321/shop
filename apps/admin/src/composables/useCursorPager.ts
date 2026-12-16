import { computed, onUnmounted, type Ref, ref, shallowRef, watch } from "vue";
import type { components } from "@/api/schema";
import { forgetPage, isReturnTo, reopenCount, rememberedPage, rememberPage } from "./listMemory";

/**
 * What a list asks of its page source: the query it shows, the cursor of the page (`after`, null for the first) and the
 * `signal` that the pager aborts when the request is replaced or the list is gone; the source hands it to the API client.
 */
export interface PageRequest<Q> {
  query: Q;
  after: string | null;
  signal: AbortSignal;
}

/** How many rows a list matches, counted by the API up to a limit: with `capped` there are more than `value`. */
export type ListTotal = components["schemas"]["BoundedCountResponse"];

/**
 * The answer of the page source: the rows, the cursor of the next page (null on the last page) and the `total` the API
 * gives with the first page only (null on the others), `degraded` (the API read the page from the database because the search
 * index could not answer), or the message of a failure with the HTTP `status` of the answer (none when there was no answer).
 * A failure with `forbidden` (a 403) is not worth a retry. The list composable owns the requests and the messages; the
 * pager only paces them.
 */
export type PageResult<Row> =
  | { items: Row[]; next: string | null; total?: ListTotal | null; degraded?: boolean }
  | { error: string; forbidden?: boolean; status?: number };

export interface CursorPagerOptions {
  /** The pager asks for nothing while this is false (e.g. until an address parameter is confirmed); true when omitted. */
  ready?: Ref<boolean>;
  /**
   * The name of the list in the memory of the lists (`listMemory`, the name of its route): the pager keeps the page it
   * shows there and opens on it again when the list comes back with the same query. Null or omitted: nothing is kept
   * (a picker in a form).
   */
  memory?: string | null;
}

const FALLBACK_MESSAGE = "Nie udało się pobrać danych. Sprawdź połączenie z API.";

// The answer of the API to a cursor it does not accept (`ProblemResponse::INVALID_QUERY`).
const INVALID_CURSOR = 400;

type Kind = "query" | "page";

/**
 * The paging of a list by the cursors of the API (docs/features/admin-design/spec.md, „Standard listy”): the one
 * implementation for every list. The panel keeps the stack of the cursors it has visited: `cursors[i]` is the `after` of
 * page i (null for the first), so „previous” is the cursor below the current one; the position is only in memory.
 *
 * - A new query (including a new `perPage`, which `query` must carry) starts again from the first page and drops the
 *   cursors, because a cursor belongs to the query it came from. The old rows stay (the view marks the table busy)
 *   until the answer, and a failed answer removes them: rows and cursors of another query are never shown or paired
 *   with the new one (#251 F10), `loaded` is false and only `error` is left until a retry succeeds. While it runs, the
 *   error of the old query is gone (a retry keeps its error until the answer) and there is no `range`, as the rows on
 *   the screen are not a page of the new query. `loading` is also true while the pager waits for `ready` before its
 *   first answer, so that the view shows its skeleton.
 * - The `total` comes with the first page only: the pager keeps it while the user pages on, and takes it again when the
 *   first page is loaded again. A new query drops it at once, so the total of another query is never shown beside its
 *   rows, and a failed answer to the new query leaves none.
 * - A failed change of the page, or of a refresh of the current page, keeps the page that is shown and its pager.
 * - Only the newest request may change the state; an older one that finishes late is ignored (`latest`). Every request
 *   has its own `AbortController`: a new query, another page, a retry, a refresh and the unmounting of the list abort the
 *   request in flight, so the browser drops it. The aborted request changes no state and shows no error: its answer,
 *   usually the failure of an aborted `fetch`, is ignored like any other late one.
 * - `retry` repeats the request that failed; `refresh` loads the current page again (after a write that moved it).
 * - With `memory`, every page shown is kept in the memory of the lists with its query (its cursor stack and the total
 *   of its first page). A list that the staff member returned to (`isReturnTo`: Back, crumbs, the menu) with the same query asks for that
 *   page at once, with the cursor of the API, so the return costs one request like any page; the total of the first page
 *   is shown again with it. When the API refuses that cursor (a 400), the list opens on its first page and the kept page
 *   is forgotten; any other failure (a network error, no answer, a 5xx, a 403) is shown like the failure of any page and
 *   keeps the page in the memory, so `retry` and a later return ask for it again.
 */
export function useCursorPager<Row, Q extends { perPage: number }>(
  fetchPage: (request: PageRequest<Q>) => Promise<PageResult<Row>>,
  query: Ref<Q>,
  options: CursorPagerOptions = {},
) {
  const ready = options.ready ?? ref(true);
  const memory = options.memory ?? null;
  const items = shallowRef<Row[]>([]);
  const next = ref<string | null>(null);
  const cursors = ref<(string | null)[]>([null]);
  const requesting = ref(false);
  const loaded = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  // The page and the page size of the rows on the screen, for „Pokazano X–Y”.
  const shown = ref<{ page: number; perPage: number } | null>(null);
  // The total of the query, from its first page.
  const total = ref<ListTotal | null>(null);
  // The page on the screen was read from the database, not from the search index: the view says so.
  const degraded = ref(false);

  let attempted: { stack: (string | null)[]; kind: Kind; restored?: ListTotal | null } = { stack: [null], kind: "query" };
  let latest = 0;
  // The controller of the request in flight; null once it has been answered, so that only a request still running is aborted.
  let inFlight: AbortController | null = null;
  // True until the first query of the list is asked for.
  let opening = true;

  // True also while the pager waits for `ready` before its first answer, so the list shows its skeleton, not an empty card.
  const loading = computed(() => requesting.value || (!ready.value && !loaded.value && error.value === null));
  const hasPrevious = computed(() => cursors.value.length > 1);
  const hasNext = computed(() => next.value !== null);
  const pageNumber = computed(() => cursors.value.length);
  const range = computed(() => {
    if (shown.value === null || items.value.length === 0) {
      return null;
    }
    const from = (shown.value.page - 1) * shown.value.perPage + 1;
    return { from, to: from + items.value.length - 1 };
  });

  /**
   * `restored` is the total kept with a page of the memory: the request opens the query on that page, and when the API
   * refuses its cursor the query opens on its first page instead.
   */
  async function load(stack: (string | null)[], kind: Kind, fresh = false, restored?: ListTotal | null): Promise<void> {
    const request = ++latest;
    inFlight?.abort();
    const own = new AbortController();
    inFlight = own;
    attempted = { stack, kind, restored };
    requesting.value = true;
    if (kind === "query") {
      // The cursors belong to the old query: dropping them now means that a failed request cannot be paged with them,
      // and the old rows are not numbered as a page of it.
      cursors.value = [null];
      next.value = null;
      shown.value = null;
      total.value = null;
    }
    if (fresh) {
      // A new query is not a retry: the failure of the old one is not its state.
      error.value = null;
      forbidden.value = false;
    }
    const current = query.value;
    let result: PageResult<Row>;
    try {
      result = await fetchPage({ query: current, after: stack[stack.length - 1] ?? null, signal: own.signal });
    } catch {
      result = { error: FALLBACK_MESSAGE };
    }
    if (request !== latest || own.signal.aborted) {
      return;
    }
    inFlight = null;
    requesting.value = false;
    if ("error" in result && restored !== undefined && result.status === INVALID_CURSOR) {
      if (memory !== null) {
        forgetPage(memory);
      }
      return load([null], "query", true);
    }
    if ("error" in result) {
      error.value = result.error;
      forbidden.value = result.forbidden === true;
      if (kind === "query") {
        items.value = [];
        loaded.value = false;
        shown.value = null;
        degraded.value = false;
      }
      return;
    }
    items.value = result.items;
    degraded.value = result.degraded === true;
    next.value = result.next;
    if (result.total) {
      total.value = result.total;
    } else if (restored !== undefined && stack.length > 1) {
      total.value = restored;
    } else if (stack.length === 1) {
      // The first page of the query without a total (the API gave none): there is nothing to keep.
      total.value = null;
    }
    cursors.value = stack;
    shown.value = { page: stack.length, perPage: current.perPage };
    loaded.value = true;
    error.value = null;
    forbidden.value = false;
    if (memory !== null) {
      rememberPage(memory, JSON.stringify(current), stack, total.value);
    }
  }

  watch(
    () => (ready.value ? JSON.stringify(query.value) : null),
    (key) => {
      if (key === null) {
        return;
      }
      // Only the first query of a list the staff member returned to opens on a kept page: a query chosen on the screen, or
      // brought by a link with parameters of its own, starts from the first page.
      const page = memory === null || !opening || !isReturnTo(memory) ? null : rememberedPage(memory, key);
      opening = false;
      if (page !== null && page.cursors.length > 1) {
        void load(page.cursors, "query", true, page.total);
      } else {
        void load([null], "query", true);
      }
    },
    { immediate: true },
  );

  // The item of the menu of the list that is open: back to the first page of the same query.
  if (memory !== null) {
    watch(
      () => reopenCount(memory),
      () => {
        // `attempted` is also the page that is still being asked for: `load` aborts that request.
        if (ready.value && (cursors.value.length > 1 || attempted.stack.length > 1)) {
          void load([null], "query", true);
        }
      },
    );
  }

  function goNext(): Promise<void> {
    return next.value === null ? Promise.resolve() : load([...cursors.value, next.value], "page");
  }

  function goPrevious(): Promise<void> {
    return hasPrevious.value ? load(cursors.value.slice(0, -1), "page") : Promise.resolve();
  }

  function retry(): Promise<void> {
    return load(attempted.stack, attempted.kind, false, attempted.restored);
  }

  function refresh(): Promise<void> {
    return loaded.value ? load(cursors.value, "page") : load([null], "query");
  }

  onUnmounted(() => {
    latest++;
    inFlight?.abort();
    inFlight = null;
  });

  return { items, loading, loaded, error, forbidden, degraded, hasPrevious, hasNext, pageNumber, range, total, goNext, goPrevious, retry, refresh };
}

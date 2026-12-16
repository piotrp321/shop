import { nextTick, reactive } from "vue";
import type { LocationQueryRaw, RouteLocationNormalized, Router } from "vue-router";
import type { ListTotal } from "./useCursorPager";

/**
 * The memory of the lists of the panel (docs/features/admin-design/spec.md, „Powrót do listy”): what a list showed when
 * the staff member left it, so that a return shows it again. It lives in the memory of the tab only (a reload starts
 * the lists again from their address and their first page) and is kept per list, by the name of its route.
 *
 * - `params`: the parameters of the address of the list (`useListUrlState`): search, filters, order, page size. A
 *   navigation of the panel to the list (crumbs, links, the menu) from another screen that carries none of them gets
 *   them back (`installListMemory`); Back and Forward keep the address of their history entry, which already has them.
 * - `page`: the cursors of the page that was shown (`useCursorPager`) and the total of its first page, for the query
 *   they belong to: a list that opens with the same query opens on that page.
 * - `scroll`: the position of the window when the list was left, for the address it had: the list scrolls back to it
 *   once its rows are shown (`DataTable`, the tree of categories).
 */
interface RememberedPage {
  signature: string;
  cursors: (string | null)[];
  total: ListTotal | null;
}

interface RememberedScroll {
  fullPath: string;
  top: number;
}

interface ListEntry {
  path: string;
  keys: string[];
  params: Record<string, string>;
}

const lists = new Map<string, ListEntry>();
const pages = new Map<string, RememberedPage>();
const scrolls = new Map<string, RememberedScroll>();
// The list the last navigation to another screen returned to (null: it opened something else), and the position to
// scroll to once its rows are shown.
let returnedTo: string | null = null;
let pendingScroll: { top: number } | null = null;

/**
 * The parameters `params` of the address of the list `name` at `path` (only those that are not the fallback), out of its
 * `keys`. Only a return to the same path gets them back: the card of another customer starts afresh.
 */
export function rememberParams(name: string, path: string, keys: string[], params: Record<string, string>): void {
  lists.set(name, { path, keys, params });
}

/**
 * Whether the screen of the route `name` was opened by a return to it (Back or Forward, or a navigation of the panel
 * without any parameter of the list): only then the pager opens on the kept page. A link with parameters of its own
 * (a task of the dashboard) opens them from the first page.
 */
export function isReturnTo(name: string): boolean {
  return returnedTo === name;
}

/** The page the list `name` shows for the query of `signature`: its cursor stack and the total of the first page. */
export function rememberPage(name: string, signature: string, cursors: (string | null)[], total: ListTotal | null): void {
  pages.set(name, { signature, cursors: [...cursors], total });
}

/** The page to open the list `name` on, when it was last shown with the same query; null otherwise. */
export function rememberedPage(name: string, signature: string): RememberedPage | null {
  const page = pages.get(name);
  return page !== undefined && page.signature === signature ? { ...page, cursors: [...page.cursors] } : null;
}

/** Forgets the page of the list `name` (a restored page that the API no longer gives). */
export function forgetPage(name: string): void {
  pages.delete(name);
}

/**
 * Called by a list once its rows are shown (`DataTable`, the tree of categories): when the last navigation returned to
 * the list, the window scrolls back to where it was when the list was left. Once per return; the next navigation drops
 * a return whose list never showed its rows (a failure).
 */
export function restoreListScroll(): void {
  if (pendingScroll === null) {
    return;
  }
  const { top } = pendingScroll;
  pendingScroll = null;
  void nextTick(() => window.scrollTo({ top, left: 0, behavior: "instant" }));
}

// How many times the staff member chose the item of the menu of the list that is open, per list: the pager of the list
// goes back to its first page (the address does not change, so the router has nothing to navigate).
const reopens = reactive<Record<string, number>>({});

/** The list `name` was chosen in the menu while it is open: it returns to its first page. */
export function reopenList(name: string): void {
  reopens[name] = (reopens[name] ?? 0) + 1;
  window.scrollTo({ top: 0, left: 0, behavior: "instant" });
}

/** The number of the reopenings of the list `name`, for the pager to watch. */
export function reopenCount(name: string): number {
  return reopens[name] ?? 0;
}

/** Clears the memory (the tests). */
export function resetListMemory(): void {
  lists.clear();
  pages.clear();
  scrolls.clear();
  returnedTo = null;
  pendingScroll = null;
}

const nameOf = (route: RouteLocationNormalized) => (typeof route.name === "string" ? route.name : null);

// The router of the panel (one per tab; the tests install a new one each), the target of the navigation that runs now
// (null when none runs) and the list a guard has just redirected to the parameters it had.
let installed: Router | null = null;
let navigating: RouteLocationNormalized | null = null;
let redirectedTo: string | null = null;

if (typeof window !== "undefined") {
  window.addEventListener(
    "scroll",
    () => {
      const route = installed?.currentRoute.value;
      const name = route === undefined ? null : nameOf(route);
      if (navigating === null && route !== undefined && name !== null && route.meta.list === true) {
        scrolls.set(name, { fullPath: route.fullPath, top: window.scrollY });
      }
    },
    { passive: true },
  );
}

/**
 * The guards of the memory, installed before any other guard of the router.
 *
 * - A navigation to a list from another route is a return when it is Back or Forward (the router reports its address
 *   as the current location of the history before the guards run, a navigation of the panel only after them) or when
 *   it carries none of the parameters of the list (crumbs, links, the menu). Such a navigation of the panel gets the
 *   parameters the list had at the same path by a redirect, so that the address says them as after Back; Back and
 *   Forward keep the address of their own history entry. A navigation with parameters of the list is no return.
 * - The position of the window is kept for the list on the screen (a route with `meta.list`) while no navigation runs:
 *   the browser may move the window when Back starts, and the next screen moves it when it focuses its heading. A
 *   return to the list at the same address scrolls it back there once its rows are shown (`restoreListScroll`).
 */
export function installListMemory(router: Router): void {
  installed = router;
  navigating = null;
  redirectedTo = null;
  let returning = false;

  router.beforeEach((to, from) => {
    navigating = to;
    const target = nameOf(to);
    if (target === null || target === nameOf(from)) {
      return true;
    }
    const redirected = redirectedTo === target;
    redirectedTo = null;
    const entry = lists.get(target);
    const back = router.options.history.location === to.fullPath;
    const bare = entry === undefined || !entry.keys.some((key) => key in to.query);
    returning = redirected || back || bare;
    if (back || !bare || entry === undefined || entry.path !== to.path || Object.keys(entry.params).length === 0) {
      return true;
    }
    redirectedTo = target;
    return { path: to.path, query: { ...to.query, ...entry.params } as LocationQueryRaw, hash: to.hash };
  });

  router.afterEach((to, from, failure) => {
    if (navigating === to) {
      navigating = null;
    }
    if (failure) {
      return;
    }
    const target = nameOf(to);
    if (target !== null && target === nameOf(from)) {
      if (to.fullPath !== from.fullPath) {
        // The list changed its own address (a filter): the position belongs to the new one, and a return that never
        // showed its rows (a failure) does not scroll the new query.
        pendingScroll = null;
        if (to.meta.list === true) {
          scrolls.set(target, { fullPath: to.fullPath, top: window.scrollY });
        }
      }
      return;
    }
    returnedTo = target !== null && returning ? target : null;
    const scroll = target === null ? undefined : scrolls.get(target);
    pendingScroll = returnedTo !== null && to.meta.list === true && scroll !== undefined && scroll.fullPath === to.fullPath ? { top: scroll.top } : null;
  });

  // A guard that threw ends the navigation without `afterEach`.
  router.onError(() => {
    navigating = null;
  });
}

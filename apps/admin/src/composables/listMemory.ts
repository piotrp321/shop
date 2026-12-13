import { nextTick } from "vue";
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
  keys: string[];
  params: Record<string, string>;
}

const lists = new Map<string, ListEntry>();
const pages = new Map<string, RememberedPage>();
const scrolls = new Map<string, RememberedScroll>();
// The list the last navigation returned to, with the position to scroll to once its rows are shown.
let pendingScroll: { top: number } | null = null;

/** The parameters `params` of the address of the list `name` (only those that are not the fallback), out of its `keys`. */
export function rememberParams(name: string, keys: string[], params: Record<string, string>): void {
  lists.set(name, { keys, params });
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

/** Clears the memory (the tests). */
export function resetListMemory(): void {
  lists.clear();
  pages.clear();
  scrolls.clear();
  pendingScroll = null;
}

const nameOf = (route: RouteLocationNormalized) => (typeof route.name === "string" ? route.name : null);

// The router of the panel (one per tab; the tests install a new one each) and whether a navigation of it runs now.
let installed: Router | null = null;
let navigating = false;

if (typeof window !== "undefined") {
  window.addEventListener(
    "scroll",
    () => {
      const route = installed?.currentRoute.value;
      const name = route === undefined ? null : nameOf(route);
      if (!navigating && route !== undefined && name !== null && route.meta.list === true) {
        scrolls.set(name, { fullPath: route.fullPath, top: window.scrollY });
      }
    },
    { passive: true },
  );
}

/**
 * The guards of the memory, installed before any other guard of the router.
 *
 * - A navigation to a list from another route, without any of the parameters of the list, gets the parameters the list
 *   had: by a redirect, so that the address says them, as if the staff member had come back with Back. Back and Forward
 *   are left alone: their address is the one of their own history entry (the router reports it as the current location
 *   of the history before the guards run, a navigation of the panel only after them).
 * - The position of the window is kept for the list on the screen (a route with `meta.list`) while no navigation runs:
 *   the browser may move the window when Back starts, and the next screen moves it when it focuses its heading. A
 *   return to the list at the same address scrolls it back there once its rows are shown (`restoreListScroll`).
 */
export function installListMemory(router: Router): void {
  installed = router;
  navigating = false;
  router.beforeEach((to, from) => {
    navigating = true;
    const target = nameOf(to);
    if (target === null || target === nameOf(from)) {
      return true;
    }
    const entry = lists.get(target);
    const back = router.options.history.location === to.fullPath;
    if (back || entry === undefined || Object.keys(entry.params).length === 0 || entry.keys.some((key) => key in to.query)) {
      return true;
    }
    return { path: to.path, query: { ...to.query, ...entry.params } as LocationQueryRaw, hash: to.hash };
  });

  router.afterEach((to, from, failure) => {
    navigating = false;
    if (failure) {
      return;
    }
    const target = nameOf(to);
    if (target === null) {
      pendingScroll = null;
      return;
    }
    if (target === nameOf(from)) {
      // The list changed its own address (a filter): the position belongs to the new one.
      if (to.meta.list === true) {
        scrolls.set(target, { fullPath: to.fullPath, top: window.scrollY });
      }
      return;
    }
    const scroll = scrolls.get(target);
    pendingScroll = to.meta.list === true && scroll !== undefined && scroll.fullPath === to.fullPath ? { top: scroll.top } : null;
  });
}

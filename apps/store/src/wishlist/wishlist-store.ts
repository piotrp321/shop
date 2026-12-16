import { useSyncExternalStore } from "react";
import { type AccountSession, addToAccountWishlist, loadAccountWishlist, mergeAccountWishlist, removeFromAccountWishlist } from "@/api/client";
import { isUuid } from "@/cart/cookies";
import { WISHLIST_LIMIT } from "./limit";


const STORAGE_KEY = "shop.wishlist";

/**
 * What the last change says (`aria-live`; `error` ones are shown to everybody, not only heard); `seq` makes the same text
 * announced twice.
 */
export type WishlistState = { ready: boolean; ids: readonly string[]; message: string; error: boolean; seq: number; stale: boolean };

// `stale`: the list of the API could not be had, so `ids` may be wrong until `retryWishlist` succeeds.
const SERVER_STATE: WishlistState = { ready: false, ids: [], message: "", error: false, seq: 0, stale: false };

let state: WishlistState = SERVER_STATE;
let mode: "unknown" | "guest" | "account" = "unknown";
let chain: Promise<void> = Promise.resolve();
// The writes of the customer that are queued or running: the list of the API is shown only when the last one is done.
let pending = 0;
const listeners = new Set<() => void>();

function set(next: Partial<WishlistState>) {
  state = { ...state, ...next };
  listeners.forEach((listener) => listener());
}

const say = (message: string, error = false) => set({ message, error, seq: state.seq + 1 });

function readGuest(): string[] {
  try {
    const stored: unknown = JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? "[]");
    if (!Array.isArray(stored)) return [];
    const ids = stored.filter((id): id is string => typeof id === "string" && isUuid(id)).map((id) => id.toLowerCase());
    return [...new Set(ids)].slice(0, WISHLIST_LIMIT);
  } catch {
    return [];
  }
}

function writeGuest(ids: readonly string[]) {
  try {
    if (ids.length === 0) window.localStorage.removeItem(STORAGE_KEY);
    else window.localStorage.setItem(STORAGE_KEY, JSON.stringify(ids));
  } catch {
    // Storage that is full or forbidden: the list lives until the page is left.
  }
}

/**
 * Tells the store who is signed in (the header reads the session once per page). A guest has the list in
 * `localStorage`; a customer has it in the database, and the list of the guest is joined to it once, by one request,
 * and removed from the browser only after the API answered. Calling it again with the same kind of visitor does nothing.
 */
export function startWishlist(session: AccountSession) {
  const next = session === null ? "guest" : "account";
  if (next === mode) return;
  mode = next;
  if (next === "guest") {
    set({ ready: true, ids: readGuest() });
    return;
  }
  set({ ready: false });
  chain = chain.then(syncAccount);
}

/** The list of the customer: the list of the guest joined to it first (only after the answer it leaves the browser). */
async function syncAccount() {
  const guest = readGuest();
  const merged = guest.length > 0 ? await mergeAccountWishlist(guest) : null;
  if (merged?.status === "ok") {
    writeGuest([]);
    set({ ready: true, stale: false, ids: merged.productIds });
    return;
  }
  // Nothing to merge, or the merge failed (the list of the guest stays for the next try): read the list.
  const list = await loadAccountWishlist();
  if (list.status === "ok") set({ ready: true, stale: false, ids: list.productIds });
  else set({ ready: true, stale: true });
}

/** The button of a customer whose list could not be had: tries once more. */
export function retryWishlist() {
  if (mode !== "account" || !state.stale) return;
  chain = chain.then(syncAccount);
}

/** The list of the API replaces the one shown, unless a later write of the customer is still to come (its answer is the list). */
async function resync(known?: readonly string[]) {
  const ids = known ?? (await loadAccountWishlist().then((list) => (list.status === "ok" ? list.productIds : null)));
  if (pending > 0) return;
  if (ids !== null) {
    set({ ids });
    return;
  }
  // The API does not answer, so what is shown may be wrong until the visitor asks again.
  set({ stale: true });
}

/** Adds the product to the favourites or removes it; the name is for the announcement. */
export function toggleWishlist(productId: string, name: string) {
  if (!state.ready) return;
  const id = productId.toLowerCase();
  const adding = !state.ids.includes(id);
  if (adding && state.ids.length >= WISHLIST_LIMIT) {
    say(`Możesz mieć najwyżej ${WISHLIST_LIMIT} ulubionych produktów. Usuń któryś, aby dodać nowy.`, true);
    return;
  }
  const after = adding ? [id, ...state.ids] : state.ids.filter((known) => known !== id);
  set({ ids: after });
  const done = adding ? `Dodano do ulubionych: ${name}` : `Usunięto z ulubionych: ${name}`;
  if (mode === "guest") {
    writeGuest(after);
    say(done);
    return;
  }
  // One write of the customer at a time, so the answers come in the order of the clicks.
  pending += 1;
  chain = chain.then(async () => {
    const result = await (adding ? addToAccountWishlist(id) : removeFromAccountWishlist(id));
    pending -= 1;
    if (result.status === "ok") {
      await resync(result.productIds);
      say(done);
      return;
    }
    // What is shown rests on the clicks, some of which may have failed: show what the API holds.
    say(result.status === "limit" && result.detail ? result.detail : "Nie udało się zmienić ulubionych. Spróbuj ponownie.", true);
    await resync();
  });
}

/**
 * Removes the ids that have no product any more (the page of the favourites found none): they take a place of the
 * limit and are counted, but nobody can see them to remove them.
 */
export function forgetWishlist(productIds: readonly string[]) {
  const gone = new Set(productIds.map((id) => id.toLowerCase()));
  const present = state.ids.filter((id) => gone.has(id));
  if (!state.ready || present.length === 0) return;
  const after = state.ids.filter((id) => !gone.has(id));
  set({ ids: after });
  if (mode === "guest") {
    writeGuest(after);
    return;
  }
  pending += 1;
  chain = chain.then(async () => {
    let last: readonly string[] | undefined;
    for (const id of present) {
      const result = await removeFromAccountWishlist(id);
      if (result.status === "ok") last = result.productIds;
    }
    pending -= 1;
    await resync(last);
  });
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** The favourites as the browser knows them; the server and the first render of the browser see none, so the HTML is the same for everybody. */
export const useWishlist = (): WishlistState => useSyncExternalStore(subscribe, () => state, () => SERVER_STATE);

/** For the tests: forgets everything. */
export function resetWishlistForTests() {
  state = SERVER_STATE;
  mode = "unknown";
  chain = Promise.resolve();
  pending = 0;
  listeners.clear();
}

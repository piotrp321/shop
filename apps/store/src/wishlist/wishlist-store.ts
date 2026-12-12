import { useSyncExternalStore } from "react";
import { type AccountSession, addToAccountWishlist, loadAccountWishlist, mergeAccountWishlist, removeFromAccountWishlist } from "@/api/client";
import { isUuid } from "@/cart/cookies";
import { WISHLIST_LIMIT } from "./limit";


const STORAGE_KEY = "shop.wishlist";

/** What a screen reader hears of the last change (`aria-live`); `seq` makes the same text announced twice. */
export type WishlistState = { ready: boolean; ids: readonly string[]; message: string; seq: number };

const SERVER_STATE: WishlistState = { ready: false, ids: [], message: "", seq: 0 };

let state: WishlistState = SERVER_STATE;
let mode: "unknown" | "guest" | "account" = "unknown";
let chain: Promise<void> = Promise.resolve();
const listeners = new Set<() => void>();

function set(next: Partial<WishlistState>) {
  state = { ...state, ...next };
  listeners.forEach((listener) => listener());
}

const say = (message: string) => set({ message, seq: state.seq + 1 });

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
  chain = chain.then(async () => {
    const guest = readGuest();
    const merged = guest.length > 0 ? await mergeAccountWishlist(guest) : null;
    if (merged?.status === "ok") {
      writeGuest([]);
      set({ ready: true, ids: merged.productIds });
      return;
    }
    // Nothing to merge, or the merge failed (the list of the guest stays for the next page): read the list.
    const list = await loadAccountWishlist();
    if (list.status === "ok") set({ ready: true, ids: list.productIds });
    else mode = "unknown";
  });
}

/** Adds the product to the favourites or removes it; the name is for the announcement. */
export function toggleWishlist(productId: string, name: string) {
  if (!state.ready) return;
  const id = productId.toLowerCase();
  const adding = !state.ids.includes(id);
  const before = state.ids;
  if (adding && before.length >= WISHLIST_LIMIT) {
    say(`Możesz mieć najwyżej ${WISHLIST_LIMIT} ulubionych produktów. Usuń któryś, aby dodać nowy.`);
    return;
  }
  const after = adding ? [id, ...before] : before.filter((known) => known !== id);
  set({ ids: after });
  const done = adding ? `Dodano do ulubionych: ${name}` : `Usunięto z ulubionych: ${name}`;
  if (mode === "guest") {
    writeGuest(after);
    say(done);
    return;
  }
  // One write of the customer at a time, so the answers come in the order of the clicks.
  chain = chain.then(async () => {
    const result = await (adding ? addToAccountWishlist(id) : removeFromAccountWishlist(id));
    if (result.status === "ok") {
      set({ ids: result.productIds });
      say(done);
      return;
    }
    set({ ids: before });
    say(result.status === "limit" && result.detail ? result.detail : "Nie udało się zmienić ulubionych. Spróbuj ponownie.");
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
  listeners.clear();
}

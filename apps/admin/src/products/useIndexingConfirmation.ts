import { computed, onUnmounted, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import { ownWrites } from "./ownWrites";

/** How long after an answer the next check of the index is made. */
export const CHECK_INTERVAL_MS = 1000;
/** How long after its write the panel waits for the index to have it; then it stops and offers the refresh. */
export const GIVE_UP_AFTER_MS = 30_000;

export const WAITING_MESSAGE = "Lista odświeży się po zaindeksowaniu zmiany.";
export const LATE_MESSAGE = "Zmiana pojawi się na liście za chwilę.";

type Outcome = "indexed" | "missing" | "failed" | "aborted";

/**
 * The list of products reads the search index, which takes a write of the staff member a moment after the database has
 * it (docs/features/admin-queries/spec.md, D12). The form records every write in `ownWrites`; the list view, while it is on
 * the screen, asks the API every second whether the index has the product at the version of the write
 * (`GET /products/{id}/search-status`) and refreshes the list once, when every write is there. It waits at most
 * {@link GIVE_UP_AFTER_MS} from the write; at the limit, or when the API answers a failure (503 included), it stops and
 * the view offers the refresh by hand. A newer write of the same product replaces the older check (the document with the
 * newer version holds the older write too), a view that is left drops its checks and asks for nothing more, and a write
 * stays recorded until the index has it or the time has passed, so the list that is opened later still waits for it.
 *
 * `state` is `waiting` (the message is in a live region), `late` (the message and the button) or `idle`.
 *
 * @param onIndexed refreshes the list; called once per confirmation (or press of the button)
 */
export function useIndexingConfirmation(onIndexed: () => unknown) {
  const state = ref<"idle" | "waiting" | "late">("idle");
  const message = computed(() => (state.value === "waiting" ? WAITING_MESSAGE : state.value === "late" ? LATE_MESSAGE : ""));
  const checks = new Map<string, { version: number; controller: AbortController }>();
  let confirmed = false;

  function ask(id: string, version: number, signal: AbortSignal): Promise<Outcome> {
    return getApiClient()
      .GET("/api/v1/admin/products/{id}/search-status", { params: { path: { id }, query: { version } }, signal })
      .then((result): Outcome => {
        if (signal.aborted) {
          return "aborted";
        }
        return result.data ? (result.data.indexed ? "indexed" : "missing") : "failed";
      })
      .catch((): Outcome => (signal.aborted ? "aborted" : "failed"));
  }

  function pause(signal: AbortSignal): Promise<void> {
    return new Promise((resolve) => {
      const timer = setTimeout(done, CHECK_INTERVAL_MS);
      function done() {
        clearTimeout(timer);
        signal.removeEventListener("abort", done);
        resolve();
      }
      signal.addEventListener("abort", done);
    });
  }

  async function run(id: string, version: number, at: number, controller: AbortController): Promise<void> {
    const { signal } = controller;
    while (!signal.aborted) {
      if (Date.now() - at >= GIVE_UP_AFTER_MS) {
        giveUp();
        return;
      }
      const outcome = await ask(id, version, signal);
      if (outcome === "aborted") {
        return;
      }
      if (outcome === "failed") {
        giveUp();
        return;
      }
      if (outcome === "indexed") {
        checks.delete(id);
        confirmed = true;
        ownWrites.forget(id, version);
        finishIfDone();
        return;
      }
      await pause(signal);
    }
  }

  function stopChecks(): void {
    for (const check of checks.values()) {
      check.controller.abort();
    }
    checks.clear();
  }

  function giveUp(): void {
    stopChecks();
    confirmed = false;
    state.value = "late";
  }

  function finishIfDone(): void {
    if (ownWrites.list.value.length > 0 || checks.size > 0) {
      return;
    }
    state.value = "idle";
    if (confirmed) {
      confirmed = false;
      void onIndexed();
    }
  }

  // The recorded writes are the truth: a check per product, for the version recorded, none for a write that is gone or old.
  function sync(): void {
    const now = Date.now();
    for (const write of ownWrites.list.value) {
      if (now - write.at >= GIVE_UP_AFTER_MS) {
        ownWrites.forget(write.id, write.version);
      }
    }
    const current = new Map(ownWrites.list.value.map((write) => [write.id, write]));
    for (const [id, check] of checks) {
      if (current.get(id)?.version !== check.version) {
        check.controller.abort();
        checks.delete(id);
      }
    }
    if (current.size === 0) {
      finishIfDone();
      return;
    }
    state.value = "waiting";
    for (const write of current.values()) {
      if (!checks.has(write.id)) {
        const controller = new AbortController();
        checks.set(write.id, { version: write.version, controller });
        void run(write.id, write.version, write.at, controller);
      }
    }
  }

  watch(
    ownWrites.list,
    sync,
    { immediate: true },
  );

  /** The button of the late message: the writes are given up, the list is refreshed once. */
  async function refreshNow(): Promise<void> {
    for (const write of ownWrites.list.value) {
      ownWrites.forget(write.id, write.version);
    }
    stopChecks();
    confirmed = false;
    state.value = "idle";
    await onIndexed();
  }

  /**
   * The page on the screen was read from the database (`degraded`), which already holds every write: nothing to wait
   * for, and the index may never confirm (an index of an older definition has no version of the product).
   */
  function settleFromDatabase(): void {
    for (const write of ownWrites.list.value) {
      ownWrites.forget(write.id, write.version);
    }
    stopChecks();
    confirmed = false;
    state.value = "idle";
  }

  onUnmounted(stopChecks);

  return { state, message, refreshNow, settleFromDatabase };
}

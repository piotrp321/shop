import { useLayoutEffect, useMemo, useReducer, useRef } from "react";
import { clearPendingOrder, type PendingOrder, savePendingOrder } from "./pending-order";

/**
 * What the checkout is doing about the order (docs/features/kasa-fixes/spec.md, K4): one request at a time.
 * - `idle`: nothing is on its way;
 * - `reading-buyer`: the saved data of the account (addresses, billing details) is read after the first read and fills
 *   the form, which is locked till then;
 * - `checking-code`: a discount code is checked or removed; the fields stay editable, the order waits;
 * - `placing`: the order, or the retry of an uncertain one, is on its way; nothing of the form changes;
 * - `reading-changes`: a refusal of the order is followed by a read of the summary (and the session); still locked;
 * - `refreshing`: the summary marked stale is read again.
 */
export type AttemptPhase = "idle" | "reading-buyer" | "checking-code" | "placing" | "reading-changes" | "refreshing";

/** A text, or the expired session with its link to sign in again. */
export type PendingNote = string | "unauthorized";

/**
 * The summary shown may not be the one of the API any more: a read after a refusal failed. `code` is the discount code
 * the summary is to be read with again. The order waits for a read that succeeds (K8).
 */
export type Stale = { code: string | null; refreshFailed: boolean };

export type AttemptState = {
  phase: AttemptPhase;
  /**
   * The key of one logical attempt. Made on entry and kept after a 429 of the rate limit and after a 409 that leaves the
   * request as it was. A new one for a new attempt: after every change of the form or of the delivery method, after
   * `IdempotencyKeyReused`, a changed cart, total or buyer and an unavailable delivery method, when a code is applied or
   * removed or refused (the request carries another code and total), and when the customer starts again after an
   * uncertain result. Never while an uncertain attempt is left: its retry goes with its key.
   */
  key: string;
  /**
   * The attempt whose result is uncertain (no answer, the limit of the browser, 403, 5xx, an answer that is not of the
   * API or the BFF): it may have placed the order. Kept in the session storage of the tab too, so a reload shows it
   * again. While it is left the form is locked and only its retry, with the same request and key, or a start again is offered.
   */
  pending: PendingOrder | null;
  /** Why the last retry of the uncertain attempt did not settle it: an answer that never reached the check of the key. */
  note: PendingNote | null;
  stale: Stale | null;
  /** Counts the changes, so that a phase left and entered again in one render still ends the claim of `begin`. */
  revision: number;
};

type Action =
  | { type: "phase"; phase: AttemptPhase }
  | { type: "renew"; key: string }
  | { type: "uncertain"; attempt: PendingOrder }
  | { type: "restore"; attempt: PendingOrder }
  | { type: "unsettled"; note: PendingNote | null }
  | { type: "settled" }
  | { type: "start-over"; key: string }
  | { type: "stale"; stale: Stale | null };

function reduce(state: AttemptState, action: Action): AttemptState {
  const next = apply(state, action);
  return next === state ? state : { ...next, revision: state.revision + 1 };
}

function apply(state: AttemptState, action: Action): AttemptState {
  switch (action.type) {
    case "phase":
      return { ...state, phase: action.phase };
    case "renew":
      return state.pending === null ? { ...state, key: action.key } : state;
    case "uncertain":
      return { ...state, phase: "idle", pending: action.attempt, note: null };
    case "restore":
      return { ...state, pending: action.attempt, key: action.attempt.key, note: null };
    case "unsettled":
      return { ...state, phase: "idle", note: action.note };
    case "settled":
      return { ...state, pending: null, note: null };
    case "start-over":
      return { ...state, pending: null, note: null, key: action.key };
    case "stale":
      return { ...state, stale: action.stale };
  }
}

/** The key of one order attempt; sent again on a retry, so that a repeated request never places a second order. */
const newIdempotencyKey = () => crypto.randomUUID();

/**
 * The state of the order attempt of the checkout in one reducer. A request starts with `begin`, which claims the
 * attempt at once, before any render: a second event of the same render (two Enters) finds it claimed. The claim ends
 * only when the render back in `idle` is committed, so an event between an answer and the render of it does nothing
 * either and never sends what the screen showed before the answer.
 */
export function useOrderAttempt() {
  const [state, dispatch] = useReducer(reduce, undefined, (): AttemptState => ({ phase: "idle", key: newIdempotencyKey(), pending: null, note: null, stale: null, revision: 0 }));
  const { phase, pending, revision } = state;
  const claimed = useRef(false);
  useLayoutEffect(() => {
    if (phase === "idle") claimed.current = false;
  }, [phase, revision]);
  // The actions only dispatch and claim: the same functions in every render, safe in the dependencies of an effect.
  const actions = useMemo(
    () => ({
      /** Starts a request from `idle`; false when another one has the attempt (also one not rendered yet). */
      begin: (next: Exclude<AttemptPhase, "idle">) => {
        if (claimed.current) return false;
        claimed.current = true;
        dispatch({ type: "phase", phase: next });
        return true;
      },
      /** Goes on to the next phase of the request that has the attempt. */
      enter: (next: Exclude<AttemptPhase, "idle">) => dispatch({ type: "phase", phase: next }),
      finish: () => dispatch({ type: "phase", phase: "idle" }),
      /** Starts a new attempt with a new key; nothing while an uncertain attempt is left. */
      renewKey: () => dispatch({ type: "renew", key: newIdempotencyKey() }),
      /** Keeps the request in the tab before it is sent: a reload while it is on its way shows it as uncertain. */
      sending: (attempt: PendingOrder) => savePendingOrder(attempt),
      /** Forgets the request kept by `sending` once its own answer settled it (the order, or its refusal). */
      forget: () => clearPendingOrder(),
      /** Keeps the attempt whose result is uncertain for its retry, also over a reload of the page. */
      keepUncertain: (attempt: PendingOrder) => {
        savePendingOrder(attempt);
        dispatch({ type: "uncertain", attempt });
      },
      /** Shows the uncertain attempt kept by an earlier page of this tab. */
      restore: (attempt: PendingOrder) => dispatch({ type: "restore", attempt }),
      /** A retry that did not settle the uncertain attempt; the attempt stays with `note`. */
      unsettled: (note: PendingNote | null) => dispatch({ type: "unsettled", note }),
      /** An answer settled the uncertain attempt: the order with its key exists. */
      settle: () => {
        clearPendingOrder();
        dispatch({ type: "settled" });
      },
      /** Starts again knowingly: forgets the uncertain attempt, with a new key. */
      startOver: () => {
        clearPendingOrder();
        dispatch({ type: "start-over", key: newIdempotencyKey() });
      },
      markStale: (stale: Stale | null) => dispatch({ type: "stale", stale }),
    }),
    [],
  );
  return {
    ...state,
    /** Nothing of the form changes: the order is on its way or its refusal is read, an uncertain attempt is left, or the account fills the form. */
    formLocked: phase === "placing" || phase === "reading-changes" || phase === "reading-buyer" || pending !== null,
    /** The order (or its retry) is on its way, with what follows its answer. */
    placing: phase === "placing" || phase === "reading-changes",
    /** A new request of the customer may start. */
    free: phase === "idle",
    ...actions,
  };
}

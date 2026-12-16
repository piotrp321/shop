"use client";

import Link from "next/link";
import { useEffect, useLayoutEffect, useRef, useState } from "react";
import { type AccountResult, type CustomerOrderList, type CustomerOrderListItem, loadCustomerOrders } from "@/api/client";
import { formatPrice } from "@/catalog/format-price";
import { Panel } from "@/components/ScreenLayout";
import { ACCOUNT_TITLE_ID, AccountTitle, LoadFailedAlert } from "./AccountScreen";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { navigateTo } from "@/checkout/navigate";
import { HISTORY_PATH, formatOrderMoment, LOAD_FAILED, loginHref, ORDER_STATUS_BADGES, ORDER_STATUS_LABELS } from "./order-format";
import { OrderPaymentNote } from "./OrderPaymentNote";
import { SignedOut } from "./SignedOut";

type State = {
  /** `failed` only for the first page: a failed next page keeps `ready` and says so in `more`. */
  phase: "loading" | "ready" | "failed";
  items: CustomerOrderListItem[];
  nextCursor: string | null;
  more: "idle" | "loading" | "failed";
  signedOut: boolean;
};

/** The head and the cells of the table as the template's `.shop-table`; below `md` each row is a card of labelled lines. */
const HEAD = "border-b border-border px-3 pb-3.5 text-label font-semibold tracking-[0.08em] whitespace-nowrap text-muted-foreground uppercase first:pl-0 last:pr-0 last:text-right";
const CELL =
  "px-3 py-[1.125rem] align-middle tabular-nums first:pl-0 last:pr-0 last:text-right max-md:flex max-md:items-center max-md:justify-between max-md:gap-4 max-md:px-0 max-md:py-[0.3125rem] max-md:text-right max-md:before:text-xs max-md:before:text-muted-foreground max-md:before:content-[attr(data-title)]";

const INITIAL: State = { phase: "loading", items: [], nextCursor: null, more: "idle", signedOut: false };

/** What the first page came to: the page itself, a failure, or a session that is over (to the login). */
function applyFirst(result: AccountResult<CustomerOrderList>, setState: (state: State | ((current: State) => State)) => void) {
  if (result.status === "unauthorized") {
    navigateTo(loginHref(HISTORY_PATH));
    setState((current) => ({ ...current, signedOut: true }));
  } else if (result.status === "ok") {
    setState({ phase: "ready", items: result.data.items, nextCursor: result.data.nextCursor, more: "idle", signedOut: false });
  } else {
    setState({ ...INITIAL, phase: "failed" });
  }
}

/**
 * The order history of the signed-in customer: newest first, a page at a time with "Pokaż więcej". Rendered in the
 * browser from the store's `/api/account/orders`; a session that is missing or over takes the customer to the login,
 * which brings them back here. A next page that fails leaves the orders already loaded.
 */
export function OrdersPage() {
  const [state, setState] = useState<State>(INITIAL);
  // Bumped by a retry of the first page.
  const [attempt, setAttempt] = useState(0);
  // A click while a next page is loading asks for nothing more.
  const busy = useRef(false);
  // The first order of a next page and what asked for it, for the focus once the page is in.
  const pendingFocus = useRef<{ index: number; trigger: HTMLElement | null } | null>(null);
  const table = useRef<HTMLTableElement>(null);

  useEffect(() => {
    let active = true;
    void loadCustomerOrders().then((result) => {
      if (active) applyFirst(result, setState);
    });
    return () => {
      active = false;
    };
  }, [attempt]);

  function retryFirst() {
    setState(INITIAL);
    setAttempt((current) => current + 1);
  }

  /**
   * Loads the next page. Once it is in, the focus goes to the link of its first order (#262) if it is still on what asked
   * for the page (the button, or the retry that the answer removed): before the paint (#879), so never on the body.
   */
  async function showMore(cursor: string, trigger: HTMLElement | null) {
    if (busy.current) return;
    busy.current = true;
    const retry = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    setState((current) => ({ ...current, more: "loading" }));
    const result = await loadCustomerOrders(cursor);
    busy.current = false;
    if (result.status === "ok") {
      setState((current) => {
        pendingFocus.current = { index: current.items.length, trigger: trigger ?? retry };
        return { ...current, items: [...current.items, ...result.data.items], nextCursor: result.data.nextCursor, more: "idle" };
      });
    } else if (result.status === "unauthorized") {
      navigateTo(loginHref(HISTORY_PATH));
      setState((current) => ({ ...current, more: "idle", signedOut: true }));
    } else {
      setState((current) => ({ ...current, more: "failed" }));
    }
  }

  useLayoutEffect(() => {
    const target = pendingFocus.current;
    if (target === null) return;
    pendingFocus.current = null;
    const active = document.activeElement;
    if (active === target.trigger || active === document.body || active === null) {
      table.current?.querySelectorAll<HTMLElement>("[data-order-link]")[target.index]?.focus();
    }
  }, [state.items]);

  return (
    <>
      <AccountTitle meta="Od najnowszego">Moje zamówienia</AccountTitle>
      {state.phase === "loading" && !state.signedOut ? <p className="text-muted-foreground">Wczytywanie…</p> : null}
      {state.signedOut ? <SignedOut returnTo={HISTORY_PATH} /> : null}
      {state.phase === "failed" && !state.signedOut ? (
        <LoadFailedAlert message={LOAD_FAILED} onRetry={retryFirst} />
      ) : null}
      {state.phase === "ready" && state.items.length === 0 ? (
        <Panel>
          <p className="text-lg">Nie masz jeszcze zamówień.</p>
        </Panel>
      ) : null}
      {state.items.length > 0 ? (
        <Panel>
          {/*
            Below md the rows are cards (display: block); the explicit roles keep the table for screen readers there, and
            the label of each cell (data-title) stands in for the hidden head.
          */}
          <table ref={table} role="table" aria-labelledby={ACCOUNT_TITLE_ID} className="w-full border-collapse text-left text-ui">
            <thead role="rowgroup" className="max-md:hidden">
              <tr role="row">
                {["Zamówienie", "Data", "Status", "Kwota"].map((head) => (
                  <th key={head} role="columnheader" scope="col" className={HEAD}>
                    {head}
                  </th>
                ))}
                <th role="columnheader" scope="col" className={HEAD}>
                  <span className="sr-only">Szczegóły</span>
                </th>
              </tr>
            </thead>
            <tbody role="rowgroup">
              {state.items.map((order) => {
                const href = `${HISTORY_PATH}/${encodeURIComponent(order.orderId)}`;
                return (
                  <tr key={order.orderId} role="row" className="border-b border-border max-md:block max-md:py-3.5">
                    <td role="cell" data-title="Zamówienie" className={CELL}>
                      <Link href={href} data-order-link className="font-semibold hover:text-primary">
                        {order.number}
                      </Link>
                    </td>
                    <td role="cell" data-title="Data" className={CELL}>
                      {formatOrderMoment(order.placedAt)}
                    </td>
                    <td role="cell" data-title="Status" className={CELL}>
                      <span className="inline-flex flex-col items-end gap-1 md:items-start">
                        <Badge variant={ORDER_STATUS_BADGES[order.status]}>{ORDER_STATUS_LABELS[order.status]}</Badge>
                        <OrderPaymentNote status={order.status} paymentDeadline={order.paymentDeadline} paymentDeadlinePassed={order.paymentDeadlinePassed} />
                      </span>
                    </td>
                    <td role="cell" data-title="Kwota" className={CELL}>
                      <span className="flex flex-col">
                        <strong className="font-semibold">{formatPrice(order.totalGross, order.currency)}</strong>{" "}
                        <span className="text-sm text-muted-foreground">{order.itemCount} szt.</span>
                      </span>
                    </td>
                    <td role="cell" className={cn(CELL, "max-md:justify-end max-md:pt-2.5")}>
                      <Button asChild variant="dark" size="sm">
                        <Link href={href} aria-label={`Szczegóły zamówienia ${order.number}`}>
                          Szczegóły
                        </Link>
                      </Button>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
          {state.more === "failed" ? (
            <div className="mt-6">
              <LoadFailedAlert message={LOAD_FAILED} onRetry={() => void showMore(state.nextCursor ?? "", null)} />
            </div>
          ) : null}
          {state.nextCursor !== null && state.more !== "failed" ? (
            <Button
              type="button"
              variant="outline"
              className="mt-6"
              aria-disabled={state.more === "loading" || undefined}
              onClick={(event) => void showMore(state.nextCursor ?? "", event.currentTarget)}
            >
              Pokaż więcej
            </Button>
          ) : null}
        </Panel>
      ) : null}
    </>
  );
}

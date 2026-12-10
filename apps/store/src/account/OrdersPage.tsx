"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { type AccountResult, type CustomerOrderList, type CustomerOrderListItem, loadCustomerOrders } from "@/api/client";
import { formatPrice } from "@/catalog/format-price";
import { ScreenMain } from "@/components/ScreenLayout";
import { AccountTitle, LoadFailedAlert } from "./AccountScreen";
import { BILLING_DETAILS_PATH } from "./BillingDetailsPage";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { navigateTo } from "@/checkout/navigate";
import { HISTORY_PATH, formatOrderMoment, LOAD_FAILED, loginHref, ORDER_STATUS_LABELS } from "./order-format";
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

  async function showMore(cursor: string) {
    if (busy.current) return;
    busy.current = true;
    setState((current) => ({ ...current, more: "loading" }));
    const result = await loadCustomerOrders(cursor);
    busy.current = false;
    if (result.status === "ok") {
      setState((current) => ({ ...current, items: [...current.items, ...result.data.items], nextCursor: result.data.nextCursor, more: "idle" }));
    } else if (result.status === "unauthorized") {
      navigateTo(loginHref(HISTORY_PATH));
      setState((current) => ({ ...current, more: "idle", signedOut: true }));
    } else {
      setState((current) => ({ ...current, more: "failed" }));
    }
  }

  return (
    <ScreenMain>
      <AccountTitle>Moje zamówienia</AccountTitle>
      {state.phase === "loading" && !state.signedOut ? <p className="text-muted-foreground">Wczytywanie…</p> : null}
      {state.signedOut ? <SignedOut returnTo={HISTORY_PATH} /> : null}
      {state.phase === "failed" && !state.signedOut ? (
        <LoadFailedAlert message={LOAD_FAILED} onRetry={retryFirst} />
      ) : null}
      {state.phase === "ready" && state.items.length === 0 ? <p className="text-lg">Nie masz jeszcze zamówień.</p> : null}
      {state.items.length > 0 ? (
        <ul className="flex flex-col gap-3">
          {state.items.map((order) => (
            <li key={order.orderId}>
              <Card>
                <CardContent className="flex flex-col gap-1">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <Link href={`${HISTORY_PATH}/${encodeURIComponent(order.orderId)}`} className="font-semibold text-link underline underline-offset-4">
                      {order.number}
                    </Link>
                    <Badge variant="outline">{ORDER_STATUS_LABELS[order.status]}</Badge>
                  </div>
                  <div className="flex flex-wrap items-baseline justify-between gap-2 text-sm text-muted-foreground">
                    <span>{formatOrderMoment(order.placedAt)}</span>
                    <span>{order.itemCount} szt.</span>
                    <span className="font-semibold text-foreground">{formatPrice(order.totalGross, order.currency)}</span>
                  </div>
                  <OrderPaymentNote status={order.status} paymentDeadline={order.paymentDeadline} paymentDeadlinePassed={order.paymentDeadlinePassed} />
                </CardContent>
              </Card>
            </li>
          ))}
        </ul>
      ) : null}
      {state.phase === "ready" && state.more === "failed" ? (
        <LoadFailedAlert message={LOAD_FAILED} onRetry={() => void showMore(state.nextCursor ?? "")} />
      ) : null}
      {state.phase === "ready" && state.nextCursor !== null && state.more !== "failed" ? (
        <Button type="button" variant="outline" className="self-start" disabled={state.more === "loading"} onClick={() => void showMore(state.nextCursor ?? "")}>
          Pokaż więcej
        </Button>
      ) : null}
      {state.signedOut ? null : (
        <Link href={BILLING_DETAILS_PATH} className="self-start text-link underline underline-offset-4">
          Dane do faktury
        </Link>
      )}
      {state.signedOut ? null : (
        // A full load: /auth/account sends the browser on to the account console of Keycloak.
        <Button asChild variant="link" className="self-start px-0 underline">
          {/* eslint-disable-next-line @next/next/no-html-link-for-pages -- route handler, not a page: the catch-all app/[...path] matches every path, and /auth/* needs a full load */}
          <a href="/auth/account">Dane konta i usunięcie konta</a>
        </Button>
      )}
    </ScreenMain>
  );
}

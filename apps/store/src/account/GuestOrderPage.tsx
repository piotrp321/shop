"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { type AccountResult, type CustomerOrder, loadGuestOrder } from "@/api/client";
import { ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { OrderContent } from "./OrderDetailPage";

type State = { kind: "loading" } | { kind: "ready"; order: CustomerOrder } | { kind: "not_found" } | { kind: "failed" };

const NOT_FOUND = "Nie znaleźliśmy zamówienia. Sprawdź, czy otwierasz pełny link z e-maila albo ze strony potwierdzenia.";
const LOAD_FAILED = "Nie udało się wczytać zamówienia. Spróbuj ponownie.";

// The BFF of a guest never answers 401; one would be a bug, shown as a failure.
const stateOf = (result: AccountResult<CustomerOrder>): State =>
  result.status === "ok" ? { kind: "ready", order: result.data } : result.status === "not_found" ? { kind: "not_found" } : { kind: "failed" };

/**
 * The status page of an order of a guest (`/zamowienie/<orderId>#<accessToken>`): the link of the confirmation page
 * and of the order e-mails. The access token is in the fragment, which the browser never sends to a server (no logs,
 * no `Referer`); the page reads it here and sends it to the store's `/api/orders/<id>` in a header. The same content
 * as the order page of the account, without a way back to a history the guest does not have.
 */
export function GuestOrderPage({ orderId }: { orderId: string }) {
  const [state, setState] = useState<State>({ kind: "loading" });
  // Bumped by a retry and by another link opened on this page (only the fragment changes, so the page stays).
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    const again = () => {
      setState({ kind: "loading" });
      setAttempt((current) => current + 1);
    };
    window.addEventListener("hashchange", again);
    return () => window.removeEventListener("hashchange", again);
  }, []);

  useEffect(() => {
    let active = true;
    const accessToken = window.location.hash.slice(1);
    const read: Promise<AccountResult<CustomerOrder>> = accessToken === "" ? Promise.resolve({ status: "not_found" }) : loadGuestOrder(orderId, accessToken);
    void read.then((result) => {
      if (active) setState(stateOf(result));
    });
    return () => {
      active = false;
    };
  }, [orderId, attempt]);

  function retry() {
    setState({ kind: "loading" });
    setAttempt((current) => current + 1);
  }

  const order = state.kind === "ready" ? state.order : null;

  return (
    <ScreenMain>
      <ScreenTitle>{order ? `Zamówienie ${order.number}` : "Zamówienie"}</ScreenTitle>
      {state.kind === "loading" ? <p className="text-muted-foreground">Wczytywanie…</p> : null}
      {state.kind === "not_found" ? (
        <Alert variant="destructive">
          <AlertDescription>{NOT_FOUND}</AlertDescription>
        </Alert>
      ) : null}
      {state.kind === "failed" ? (
        <Alert variant="destructive" className="justify-items-start gap-3">
          <AlertDescription>{LOAD_FAILED}</AlertDescription>
          <Button type="button" variant="outline" onClick={retry}>
            Spróbuj ponownie
          </Button>
        </Alert>
      ) : null}
      {order ? <OrderContent order={order} /> : null}
      {state.kind !== "loading" ? (
        <Button asChild variant="link" className="self-start px-0 underline">
          <Link href="/">Wróć do sklepu</Link>
        </Button>
      ) : null}
    </ScreenMain>
  );
}

"use client";

import { ArrowLeftIcon } from "lucide-react";
import Link from "next/link";
import { useEffect, useState } from "react";
import { type AccountResult, type CustomerOrder, loadGuestOrder } from "@/api/client";
import { ScreenBody, ScreenHead, ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { ACCOUNT_TITLE_ID, LoadFailedAlert } from "./AccountScreen";
import { formatOrderMoment } from "./order-format";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { OrderContent } from "./OrderDetailPage";
import { OrderReturnRequests } from "./OrderReturnRequests";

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

  /** Reads the order again after a return request, keeping the page as it is when the read fails. */
  async function refresh() {
    const accessToken = window.location.hash.slice(1);
    const result = await loadGuestOrder(orderId, accessToken);
    // A link with another token opened meanwhile reads its own order: this answer is of the old one.
    if (result.status === "ok" && window.location.hash.slice(1) === accessToken) setState({ kind: "ready", order: result.data });
  }

  function retry() {
    setState({ kind: "loading" });
    setAttempt((current) => current + 1);
  }

  const order = state.kind === "ready" ? state.order : null;

  return (
    <ScreenMain>
      <ScreenHead crumbs={[{ name: "Status zamówienia" }]} lead={order ? `Złożone ${formatOrderMoment(order.placedAt)}` : undefined}>
        <ScreenTitle id={ACCOUNT_TITLE_ID} tabIndex={-1}>
          {order ? `Zamówienie ${order.number}` : "Zamówienie"}
        </ScreenTitle>
      </ScreenHead>
      <ScreenBody className="flex flex-col gap-6">
        {state.kind === "loading" ? <p className="text-muted-foreground">Wczytywanie…</p> : null}
        {state.kind === "not_found" ? (
          <Alert variant="destructive">
            <AlertDescription>{NOT_FOUND}</AlertDescription>
          </Alert>
        ) : null}
        {state.kind === "failed" ? <LoadFailedAlert message={LOAD_FAILED} onRetry={retry} /> : null}
        {order ? <OrderContent order={order} /> : null}
        {order ? <OrderReturnRequests order={order} submitter={{ orderId: order.orderId, accessToken: window.location.hash.slice(1) }} onSubmitted={refresh} /> : null}
        {state.kind !== "loading" ? (
          <Button asChild variant="outline" size="sm" className="self-start">
            <Link href="/">
              <ArrowLeftIcon aria-hidden />
              Wróć do sklepu
            </Link>
          </Button>
        ) : null}
      </ScreenBody>
    </ScreenMain>
  );
}

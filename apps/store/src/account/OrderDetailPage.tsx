"use client";

import Link from "next/link";
import { ArrowLeftIcon, CheckIcon, CircleXIcon, CreditCardIcon, HouseIcon, type LucideIcon, ReceiptTextIcon, TruckIcon, Undo2Icon } from "lucide-react";
import { type CSSProperties, useEffect, useState } from "react";
import { type AccountResult, type CustomerOrder, loadCustomerOrder } from "@/api/client";
import { formatPrice } from "@/catalog/format-price";
import { Panel } from "@/components/ScreenLayout";
import { AccountTitle, LoadFailedAlert } from "./AccountScreen";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { navigateTo } from "@/checkout/navigate";
import { HISTORY_PATH, formatOrderMoment, LOAD_FAILED, loginHref, ORDER_STATUS_BADGES, ORDER_STATUS_LABELS } from "./order-format";
import { OrderInvoices } from "./OrderInvoices";
import { OrderPaymentNote } from "./OrderPaymentNote";
import { OrderReturnRequests } from "./OrderReturnRequests";
import { SignedOut } from "./SignedOut";

type State = { kind: "loading" } | { kind: "ready"; order: CustomerOrder } | { kind: "not_found" } | { kind: "failed" } | { kind: "signed_out" };

const NOT_FOUND = "Nie znaleźliśmy zamówienia.";

/** The moments of the statuses an order can have, in the order they come; the ones it has not reached are left out. */
const DATES = [
  ["placedAt", "Złożone"],
  ["paidAt", "Opłacone"],
  ["shippedAt", "Wysłane"],
  ["deliveredAt", "Dostarczone"],
  ["cancelledAt", "Anulowane"],
  ["returnedAt", "Zwrócone"],
] as const;

function stateOf(result: AccountResult<CustomerOrder>): State {
  switch (result.status) {
    case "ok":
      return { kind: "ready", order: result.data };
    case "not_found":
      return { kind: "not_found" };
    case "unauthorized":
      return { kind: "signed_out" };
    case "failed":
      return { kind: "failed" };
  }
}

/**
 * One order of the signed-in customer: its lines (valued before the discount of the code, which has its own line),
 * delivery (the method and its cost, an order placed before the delivery has none), the returned pieces of each line
 * of a returned order, totals (after the discount and with
 * the delivery), address, the shipment (the tracking number with its link, only once staff wrote a number) and the
 * dates of its statuses, all as the API gives them. Rendered in the browser from the store's `/api/account/orders/<id>`. A session that is missing or over
 * takes the customer to the login, which brings them back to this order.
 */
export function OrderDetailPage({ orderId }: { orderId: string }) {
  const [state, setState] = useState<State>({ kind: "loading" });
  // Bumped by a retry.
  const [attempt, setAttempt] = useState(0);
  const here = `${HISTORY_PATH}/${encodeURIComponent(orderId)}`;

  useEffect(() => {
    let active = true;
    void loadCustomerOrder(orderId).then((result) => {
      if (!active) return;
      if (result.status === "unauthorized") {
        navigateTo(loginHref(`${HISTORY_PATH}/${encodeURIComponent(orderId)}`));
      }
      setState(stateOf(result));
    });
    return () => {
      active = false;
    };
  }, [orderId, attempt]);

  /** Reads the order again after a return request, with the answers of the first read. */
  async function refresh() {
    const result = await loadCustomerOrder(orderId);
    if (result.status === "unauthorized") {
      navigateTo(loginHref(here));
    }
    setState(stateOf(result));
  }

  function signOut() {
    navigateTo(loginHref(here));
    setState({ kind: "signed_out" });
  }

  function retry() {
    setState({ kind: "loading" });
    setAttempt((current) => current + 1);
  }

  const order = state.kind === "ready" ? state.order : null;

  return (
    <>
      <AccountTitle meta={order ? `Złożone ${formatOrderMoment(order.placedAt)}` : undefined}>{order ? `Zamówienie ${order.number}` : "Zamówienie"}</AccountTitle>
      {state.kind === "loading" ? <p className="text-muted-foreground">Wczytywanie…</p> : null}
      {state.kind === "signed_out" ? <SignedOut returnTo={here} /> : null}
      {state.kind === "not_found" ? (
        <Alert variant="destructive">
          <AlertDescription>{NOT_FOUND}</AlertDescription>
        </Alert>
      ) : null}
      {state.kind === "failed" ? <LoadFailedAlert message={LOAD_FAILED} onRetry={retry} /> : null}
      {order ? <OrderContent order={order} /> : null}
      {order ? <OrderReturnRequests order={order} submitter={{ orderId: order.orderId }} onSubmitted={refresh} onSignedOut={signOut} /> : null}
      {order ? <OrderInvoices orderId={order.orderId} returnTo={here} /> : null}
      {state.kind !== "loading" && state.kind !== "signed_out" ? (
        <Button asChild variant="outline" size="sm" className="self-start">
          <Link href={HISTORY_PATH}>
            <ArrowLeftIcon aria-hidden />
            Wróć do zamówień
          </Link>
        </Button>
      ) : null}
    </>
  );
}

const FLOW = new Set<string>(["placedAt", "paidAt", "shippedAt", "deliveredAt"]);
const STEP_ICONS: Record<(typeof DATES)[number][0], LucideIcon> = {
  placedAt: ReceiptTextIcon,
  paidAt: CreditCardIcon,
  shippedAt: TruckIcon,
  deliveredAt: HouseIcon,
  cancelledAt: CircleXIcon,
  returnedAt: Undo2Icon,
};

/** A label of the template's order facts (`.order-overview-label`). */
const FACT_LABEL = "text-2xs font-semibold tracking-[0.1em] text-muted-foreground uppercase";

/**
 * The dates of the statuses as the progress of the template's track order (`.track-progress`): the usual course of an
 * order with the moments it reached (a check on the primary dot), the last one the current step. A cancelled or returned
 * order shows only the moments it has. What is reached is what the API dated; the page decides nothing.
 */
function OrderProgress({ order }: { order: CustomerOrder }) {
  const ended = order.cancelledAt !== null || order.returnedAt !== null;
  const steps = DATES.filter(([field]) => order[field] !== null || (!ended && FLOW.has(field)));
  const reached = steps.filter(([field]) => order[field] !== null).length;
  const progress = steps.length > 1 ? Math.max(reached - 1, 0) / (steps.length - 1) : 0;

  return (
    <div className="relative mt-8">
      <div aria-hidden style={{ "--stages": steps.length, "--p": progress } as CSSProperties} className="absolute inset-x-0 top-[calc(var(--dot)/2-1.5px)] [--dot:2rem] sm:[--dot:2.5rem]">
        <div className="mx-[calc(50%/var(--stages))] h-[3px] rounded-xs bg-border">
          <div className="h-full w-[calc(100%*var(--p))] origin-left rounded-xs bg-primary motion-safe:animate-track-fill" />
        </div>
      </div>
      <ol aria-label="Daty zamówienia" style={{ "--stages": steps.length } as CSSProperties} className="relative grid grid-cols-[repeat(var(--stages),minmax(0,1fr))] text-center [--dot:2rem] sm:[--dot:2.5rem]">
        {steps.map(([field, label], index) => {
          const moment = order[field];
          const Icon = moment === null ? STEP_ICONS[field] : CheckIcon;
          return (
            <li key={field} aria-current={index === reached - 1 ? "step" : undefined} className="flex flex-col items-center">
              <span
                className={cn(
                  "grid size-(--dot) place-items-center rounded-full border-2",
                  moment === null ? "border-border bg-card text-muted-foreground" : "border-primary bg-primary text-primary-foreground",
                )}
              >
                <Icon aria-hidden strokeWidth={moment === null ? 2 : 3} className="size-4 sm:size-[1.125rem]" />
              </span>
              <span className={cn("mt-3 block px-1 text-xs leading-[1.3] font-semibold sm:text-sm", moment === null && "text-muted-foreground")}>{label}</span>
              {moment === null ? (
                <span className="sr-only">jeszcze nie</span>
              ) : (
                <span className="text-xs text-muted-foreground max-sm:text-2xs">{formatOrderMoment(moment)}</span>
              )}
            </li>
          );
        })}
      </ol>
    </div>
  );
}

/**
 * What the account page and the status page of a guest show of an order, as an order of the template's track order: the
 * status with the progress of its dates, then the address and the shipment beside the lines with the totals. An address
 * the retention emptied (only the country stays, docs/features/privacy/spec.md) is told as removed.
 */
export function OrderContent({ order }: { order: CustomerOrder }) {
  const currency = order.totals.currency;
  return (
    <Panel>
      <div className="flex flex-col gap-2">
        <p className="flex flex-wrap items-center gap-3">
          <span className="text-sm text-muted-foreground">Status</span>
          <Badge variant={ORDER_STATUS_BADGES[order.status]} data-testid="order-status">
            {ORDER_STATUS_LABELS[order.status]}
          </Badge>
        </p>
        <OrderPaymentNote status={order.status} paymentDeadline={order.paymentDeadline} paymentDeadlinePassed={order.paymentDeadlinePassed} />
      </div>

      <OrderProgress order={order} />

      <div className="mt-10 grid gap-8 border-t border-border pt-8 lg:grid-cols-12 lg:gap-12">
        <div className="flex flex-col gap-6 lg:col-span-7">
          <OrderDestination shippingAddress={order.shippingAddress} pickupPoint={order.pickupPoint} />

          {order.shipment === null ? null : (
            <div role="group" aria-label="Przesyłka" className="flex flex-col gap-1.5">
              <h3 className={FACT_LABEL}>Przesyłka</h3>
              <p>
                Numer przesyłki: <strong data-testid="tracking-number" className="font-semibold break-all">{order.shipment.trackingNumber}</strong>
              </p>
              {order.shipment.trackingUrl === null ? null : (
                <Button asChild variant="outline" size="sm" className="self-start">
                  <a href={order.shipment.trackingUrl} target="_blank" rel="noopener noreferrer">
                    <TruckIcon aria-hidden />
                    Śledź przesyłkę <span className="sr-only">(otwiera się w nowej karcie)</span>
                  </a>
                </Button>
              )}
            </div>
          )}
        </div>

        <div className="rounded-lg bg-background p-6 lg:col-span-5">
          <h3 className={FACT_LABEL}>W tym zamówieniu</h3>
          <ul aria-label="Pozycje zamówienia" className="mt-2 text-ui">
            {order.lines.map((line) => (
              <li key={line.variantId} className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-4 border-b border-border py-3.5">
                <div className="flex min-w-0 flex-col">
                  <span className="leading-[1.35] font-semibold wrap-anywhere">{line.productName}</span>
                  {line.variantLabel === "" ? null : <span className="text-sm text-muted-foreground wrap-anywhere">{line.variantLabel}</span>}
                  <span className="text-sm text-muted-foreground">
                    {line.quantity} × <span data-testid="unit-price">{formatPrice(line.unitGross, currency)}</span>
                  </span>
                  {line.returnedQuantity === null ? null : (
                    <span data-testid="line-returned" className="text-sm text-muted-foreground">
                      Zwrócono: {line.returnedQuantity} z {line.quantity} szt.
                    </span>
                  )}
                </div>
                <span data-testid="line-total" className="text-right font-semibold tabular-nums">
                  {formatPrice(line.grossBeforeDiscount, currency)}
                </span>
              </li>
            ))}
          </ul>

          <dl className="mt-2 flex flex-col text-sm">
            {order.cartPromotion?.amountGross == null ? null : (
              <div data-testid="order-cart-promotion" className={SUM_ROW}>
                <dt className="min-w-0 wrap-anywhere">{order.cartPromotion.name}</dt>
                <dd>−{formatPrice(order.cartPromotion.amountGross, currency)}</dd>
              </div>
            )}
            {order.discount === null ? null : (
              <div data-testid="order-discount" className={SUM_ROW}>
                <dt className="min-w-0 wrap-anywhere">Kod {order.discount.code}</dt>
                <dd>−{formatPrice(order.discount.amountGross, currency)}</dd>
              </div>
            )}
            {order.delivery === null ? null : (
              <div data-testid="order-delivery" className={SUM_ROW}>
                <dt className="min-w-0 wrap-anywhere">
                  Dostawa ({order.delivery.methodName})
                  {order.freeDelivery === null ? null : (
                    <span data-testid="order-free-delivery" className="block text-muted-foreground">
                      {order.freeDelivery.name}
                    </span>
                  )}
                </dt>
                <dd>{order.delivery.gross === 0 ? "Darmowa" : formatPrice(order.delivery.gross, currency)}</dd>
              </div>
            )}
            <div className={SUM_ROW}>
              <dt>Wartość netto</dt>
              <dd data-testid="total-net">{formatPrice(order.totals.net, currency)}</dd>
            </div>
            <div className={SUM_ROW}>
              <dt>VAT</dt>
              <dd data-testid="total-vat">{formatPrice(order.totals.vat, currency)}</dd>
            </div>
            <div className="flex items-baseline justify-between gap-6 pt-4 text-base font-semibold">
              <dt>Razem brutto</dt>
              <dd data-testid="total-gross" className="text-2xl font-bold tracking-[-0.02em] tabular-nums">
                {formatPrice(order.totals.gross, currency)}
              </dd>
            </div>
          </dl>
        </div>
      </div>
    </Panel>
  );
}

const SUM_ROW = "flex justify-between gap-6 border-b border-border py-3 tabular-nums";

/**
 * Where the order goes: the pickup point (its name, address and opening hours) or the delivery address; an address
 * emptied by the retention of personal data says so (docs/features/checkout-delivery/spec.md, D10).
 */
function OrderDestination({ shippingAddress, pickupPoint }: Pick<CustomerOrder, "shippingAddress" | "pickupPoint">) {
  if (pickupPoint !== null) {
    return (
      <div role="group" aria-label="Punkt odbioru" className="flex flex-col gap-1.5">
        <h3 className={FACT_LABEL}>Punkt odbioru</h3>
        <address className="not-italic wrap-anywhere">
          <div className="font-semibold">
            {pickupPoint.name} ({pickupPoint.code})
          </div>
          <div>{pickupPoint.street}</div>
          <div>
            {pickupPoint.postalCode} {pickupPoint.city}
          </div>
          <div className="text-sm text-muted-foreground">{pickupPoint.openingHours}</div>
        </address>
      </div>
    );
  }
  return (
    <div role="group" aria-label="Adres dostawy" className="flex flex-col gap-1.5">
      <h3 className={FACT_LABEL}>Adres dostawy</h3>
      {shippingAddress === null || (shippingAddress.street === "" && shippingAddress.city === "") ? (
        <p className="text-muted-foreground">Dane usunięte po okresie przechowywania.</p>
      ) : (
        <address className="not-italic wrap-anywhere">
          <div>{shippingAddress.street}</div>
          <div>
            {shippingAddress.postalCode} {shippingAddress.city}
          </div>
        </address>
      )}
    </div>
  );
}

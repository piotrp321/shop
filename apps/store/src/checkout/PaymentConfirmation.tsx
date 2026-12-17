"use client";

import Link from "next/link";
import { type ReactNode, useEffect, useLayoutEffect, useRef, useState } from "react";
import { getPaymentStatus, type PaymentStatusReadResult, type PaymentStatusView, startPayment } from "@/api/client";
import { SessionExpired } from "@/cart/messages";
import { formatPrice } from "@/catalog/format-price";
import { BLOCKED_CHOICE, blockedRadio, RADIO, RADIO_CARD } from "@/components/LockableFields";
import { Panel, PanelTitle, ScreenBody, ScreenHead, ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { cn } from "@/lib/utils";
import { ArrowLeft, Lock } from "lucide-react";
import { formatDeadlineTime } from "./format-time";
import { navigateTo } from "./navigate";
import type { PaymentProvider } from "./payment-api";

/** What the page knows of the order's payment: the status of the API, or why there is none. */
export type StatusView = { kind: "ok"; status: PaymentStatusView } | { kind: "failed" } | { kind: "unauthorized" } | { kind: "not_found" };

/** What the checkout cookie says of the order (the access token stays on the server). */
export type PlacedOrder = { number: string; email: string; totalGross: number; currency: string };

type Phase = "paid" | "cancelled" | "after_deadline" | "pending" | "retry";

const POLL_INTERVAL_MS = 2_000;
const POLL_WINDOW_MS = 30_000;
const CONFIRMATION_PATH = "/checkout/confirmation";

const CHOOSE_PROVIDER = "Wybierz sposób płatności.";
const START_FAILED = "Nie udało się rozpocząć płatności. Spróbuj ponownie.";
const RATE_LIMITED = "Zbyt wiele prób płatności. Spróbuj ponownie za kilka minut.";
const READ_FAILED = "Nie udało się sprawdzić statusu płatności.";
const NOT_FOUND = "Nie znaleźliśmy zamówienia.";
const PROVIDER_PREFIX = "payment-provider-";
const PROVIDER_ERROR_ID = "payment-provider-error";
const MESSAGE_ID = "payment-message";
const HEADING_ID = "payment-heading";

/**
 * The phase is told by the API: `canStartPayment` is false for a new order only after its deadline (before the
 * cancellation), so the browser's clock decides nothing.
 */
function phaseOf(status: PaymentStatusView): Phase {
  if (status.orderStatus === "paid") return "paid";
  if (status.orderStatus === "cancelled") return "cancelled";
  if (!status.canStartPayment) return "after_deadline";
  return status.latestPayment?.status === "pending" ? "pending" : "retry";
}

/** A payment is awaited (the order may still be paid by a webhook that has not come yet). */
const isAwaited = (view: StatusView) => view.kind === "ok" && (phaseOf(view.status) === "pending" || phaseOf(view.status) === "after_deadline");

/** The view a read leads to; a failed read leads to none (what was shown stays). */
function viewOf(result: PaymentStatusReadResult): StatusView | null {
  switch (result.status) {
    case "ok":
      return { kind: "ok", status: result.data };
    case "not_found":
      return { kind: "not_found" };
    case "unauthorized":
      return { kind: "unauthorized" };
    case "failed":
      return null;
  }
}

/**
 * The confirmation page of an order: what became of its payment, from the status the server read (`initial`) and
 * refreshed through `/api/checkout/payment`. A pending payment is awaited with a refresh every 2 seconds for 30 seconds,
 * skipped while the tab is hidden and done at once when it is shown again; after that the customer can check again, go
 * back to the payment of the provider or pay another way. All texts and states follow the API; the browser's clock is
 * not used.
 */
export function PaymentConfirmation({
  order,
  initial,
  providers,
  statusHref,
  account = false,
}: {
  order: PlacedOrder;
  initial: StatusView;
  providers: PaymentProvider[] | null;
  /** The status page of the order: `/zamowienie/<id>#<accessToken>` of a guest, the order page of the account of a customer. */
  statusHref: string;
  /** The order of a signed-in customer: its page is in the account, so the advice of a guest (keep the link) does not fit. */
  account?: boolean;
}) {
  const [view, setView] = useState<StatusView>(initial);
  // The 30 seconds of refreshing: closed when they pass, opened again (new `windowId`) by an action that waits for the
  // payment once more.
  const [windowOpen, setWindowOpen] = useState(true);
  const [windowId, setWindowId] = useState(0);
  const [provider, setProvider] = useState<string | null>(null);
  const [providerError, setProviderError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [attention, setAttention] = useState<{ id: string; seq: number } | null>(null);
  // The refresh by itself (or the check on request) that changed the page while an element had the focus; see the effects.
  const [polled, setPolled] = useState<{ active: Element; seq: number } | null>(null);
  const [checked, setChecked] = useState(0);
  const checkRef = useRef<HTMLButtonElement>(null);
  // The key of one payment attempt, kept for a retry of an uncertain result with the same provider.
  const attempt = useRef<{ provider: string; key: string } | null>(null);
  // Only the newest read may change the page.
  const newestRead = useRef(0);
  // A payment being started: a second activation before the page renders `busy` sends nothing.
  const paying = useRef(false);

  const awaited = isAwaited(view);

  useEffect(() => {
    if (!awaited) return;
    const poll = () => {
      const read = ++newestRead.current;
      void getPaymentStatus().then((result) => {
        const next = viewOf(result);
        if (read !== newestRead.current || next === null) return;
        const active = document.activeElement;
        setView(next);
        // The change may remove the element with the focus (the way back to the payment): the effect below checks that.
        if (active && active !== document.body) setPolled((current) => ({ active, seq: (current?.seq ?? 0) + 1 }));
      });
    };
    // A hidden tab asks nothing; shown again, it asks at once, also after the 30 seconds.
    const tick = () => {
      if (!document.hidden) poll();
    };
    let interval = windowOpen ? setInterval(tick, POLL_INTERVAL_MS) : undefined;
    const onVisibility = () => {
      if (document.hidden) return;
      poll();
      // The next refresh comes 2 seconds after this read, not at the old rhythm right after it.
      if (interval !== undefined) {
        clearInterval(interval);
        interval = setInterval(tick, POLL_INTERVAL_MS);
      }
    };
    document.addEventListener("visibilitychange", onVisibility);
    const stop = windowOpen ? setTimeout(() => setWindowOpen(false), POLL_WINDOW_MS) : undefined;
    return () => {
      document.removeEventListener("visibilitychange", onVisibility);
      clearInterval(interval);
      clearTimeout(stop);
    };
  }, [awaited, windowOpen, windowId]);

  useLayoutEffect(() => {
    if (attention) document.getElementById(attention.id)?.focus();
  }, [attention]);

  // The refresh by itself never moves the focus, except off an element that it removed: that goes to the heading.
  useLayoutEffect(() => {
    if (polled && !polled.active.isConnected && document.activeElement === document.body) document.getElementById(HEADING_ID)?.focus();
  }, [polled]);

  // After a check on request the focus was where the customer left it (on the button, or lost with it): it stays on the
  // button when that is still on the screen, and goes to the heading when it is not.
  useLayoutEffect(() => {
    if (checked > 0) (checkRef.current ?? document.getElementById(HEADING_ID))?.focus();
  }, [checked]);

  const focus = (id: string) => setAttention((current) => ({ id, seq: (current?.seq ?? 0) + 1 }));
  const firstProviderId = providers?.length ? `${PROVIDER_PREFIX}${providers[0].code}` : MESSAGE_ID;

  /** Reads the status now. The page shows the answer, except for a failed read, which leaves the page as it was. */
  async function refresh(): Promise<StatusView | null> {
    const read = ++newestRead.current;
    const next = viewOf(await getPaymentStatus());
    if (read === newestRead.current && next !== null) setView(next);
    return next;
  }

  async function checkAgain(trigger: HTMLElement) {
    if (busy) return;
    setBusy(true);
    setMessage(null);
    const read = ++newestRead.current;
    const next = viewOf(await getPaymentStatus());
    // The customer may have gone to another control while the read ran: then the focus stays there.
    const active = document.activeElement;
    const keepsFocus = active === trigger || active === document.body || active === null;
    if (read === newestRead.current && next !== null) setView(next);
    // The customer moved the focus to another control, and the answer may remove it: the effect on `polled` checks that.
    if (!keepsFocus && active) setPolled((current) => ({ active, seq: (current?.seq ?? 0) + 1 }));
    // A page that already has a status keeps it and says the read failed; one that has none shows its own message.
    if (next === null) setMessage(view.kind === "ok" ? READ_FAILED : null);
    setBusy(false);
    if (keepsFocus) setChecked((count) => count + 1);
  }

  /**
   * Starts the payment. The button keeps the focus while the request runs (`aria-disabled`, #861); after the answer the
   * focus goes to what tells it only when it is still on the button or was lost with it (F2): a customer who moved on
   * keeps the focus where it is.
   */
  async function pay(trigger: HTMLElement) {
    if (busy || paying.current) return;
    if (provider === null) {
      setProviderError(CHOOSE_PROVIDER);
      focus(firstProviderId);
      return;
    }
    const key = attempt.current?.provider === provider ? attempt.current.key : crypto.randomUUID();
    attempt.current = { provider, key };
    paying.current = true;
    setBusy(true);
    setMessage(null);
    setProviderError(null);
    const result = await startPayment(provider, key);
    let attentionTarget = MESSAGE_ID;
    switch (result.status) {
      case "ok":
        attempt.current = null;
        if (result.redirectUrl !== null) {
          // The page of the provider is on its way: the button stays locked.
          navigateTo(result.redirectUrl);
          return;
        }
        await refresh();
        // No message to point at: the page itself changed, so the focus goes to its heading.
        attentionTarget = HEADING_ID;
        break;
      case "conflict":
        // Only `reason` (told by the type of the problem) decides; `unknown` is an uncertain result like a failure.
        if (result.reason === "unknown") {
          setMessage(START_FAILED);
          break;
        }
        attempt.current = null;
        if (result.reason === "in_progress") {
          setWindowOpen(true);
          setWindowId((id) => id + 1);
        }
        if (result.reason === "key_reused") {
          setMessage(result.detail || START_FAILED);
          break;
        }
        {
          // The order changed under the customer: what the API says now is the answer; the text only when it still
          // helps (a paid or cancelled order says it itself).
          const next = await refresh();
          const settled = next?.kind === "ok" && (phaseOf(next.status) === "paid" || phaseOf(next.status) === "cancelled");
          setMessage(settled ? null : result.detail || START_FAILED);
        }
        break;
      case "not_found":
        attempt.current = null;
        setView({ kind: "not_found" });
        break;
      case "unauthorized":
        attempt.current = null;
        setView({ kind: "unauthorized" });
        break;
      case "invalid": {
        attempt.current = null;
        const forProvider = result.violations.find((violation) => violation.propertyPath === "provider");
        const others = result.violations.filter((violation) => violation.propertyPath !== "provider").map((violation) => violation.title);
        if (forProvider) {
          setProviderError(forProvider.title);
          attentionTarget = firstProviderId;
        }
        if (others.length > 0 || !forProvider) {
          setMessage(others.length > 0 ? others.join(" ") : result.detail || START_FAILED);
          attentionTarget = MESSAGE_ID;
        }
        break;
      }
      case "rate_limited":
        // Nothing was started: the same key and provider go again on the next click.
        setMessage(RATE_LIMITED);
        break;
      case "failed":
        setMessage(START_FAILED);
        break;
    }
    paying.current = false;
    setBusy(false);
    const active = document.activeElement;
    if (active === trigger || active === document.body || active === null) focus(attentionTarget);
  }

  const status = view.kind === "ok" ? view.status : null;
  const phase = status ? phaseOf(status) : null;
  const total = status ? { gross: status.totalGross, currency: status.currency } : { gross: order.totalGross, currency: order.currency };
  const showsFacts = view.kind === "ok" || view.kind === "failed";
  const closed = phase === "cancelled" || view.kind === "unauthorized" || view.kind === "not_found";

  const payForm = (label: string) => (
    <PayForm
      providers={providers}
      value={provider}
      error={providerError}
      busy={busy}
      label={label}
      onChange={(code) => {
        if (busy) return;
        setProvider(code);
        setProviderError(null);
      }}
      onPay={(trigger) => void pay(trigger)}
    />
  );
  const checkButton = (
    // aria-disabled, not disabled: a disabled button would drop the keyboard focus for the time of the read.
    <Button
      ref={checkRef}
      type="button"
      variant="outline"
      aria-disabled={busy || undefined}
      className="aria-disabled:cursor-not-allowed aria-disabled:border-border aria-disabled:text-muted-foreground"
      onClick={(event) => void checkAgain(event.currentTarget)}
    >
      Sprawdź ponownie
    </Button>
  );

  return (
    <ScreenMain>
      <ScreenHead crumbs={[{ name: "Potwierdzenie zamówienia" }]} step={closed ? undefined : 3}>
        <ScreenTitle id={HEADING_ID} tabIndex={-1}>
          {closed ? "Zamówienie" : "Dziękujemy za zamówienie"}
        </ScreenTitle>
      </ScreenHead>
      <ScreenBody className="flex flex-col gap-6">
        {showsFacts ? (
          // The template's order overview: the facts of the order in one card, two columns on a phone.
          <dl className="grid grid-cols-2 gap-px overflow-hidden rounded-xl bg-border shadow-card md:grid-cols-[repeat(auto-fit,minmax(9rem,1fr))]">
            <OverviewFact label="Numer zamówienia">
              <span data-testid="order-number">{status?.orderNumber ?? order.number}</span>
            </OverviewFact>
            <OverviewFact label="Kwota brutto">
              <span data-testid="order-total">{formatPrice(total.gross, total.currency)}</span>
            </OverviewFact>
            <OverviewFact label="E-mail" className="max-md:col-span-2">
              {order.email}
            </OverviewFact>
          </dl>
        ) : null}
        <div className="grid items-start gap-6 lg:grid-cols-12 lg:gap-8">
          <Panel as="section" aria-labelledby="payment-title" className="flex min-w-0 flex-col items-start gap-4 lg:col-span-7">
            <PanelTitle id="payment-title">Płatność</PanelTitle>
            {message ? (
              <Alert id={MESSAGE_ID} variant="destructive" tabIndex={-1}>
                <AlertDescription>{message}</AlertDescription>
              </Alert>
            ) : null}

            {view.kind === "failed" ? (
              <div className="flex flex-col items-start gap-3">
                {/* Gone while the check runs, back after a failed one; the button and its focus stay. */}
                {busy ? null : (
                  <Alert variant="destructive">
                    <AlertDescription>{READ_FAILED}</AlertDescription>
                  </Alert>
                )}
                {checkButton}
              </div>
            ) : null}
            {view.kind === "unauthorized" ? (
              <Alert id={MESSAGE_ID} variant="destructive" tabIndex={-1}>
                <AlertDescription>
                  <SessionExpired returnTo={CONFIRMATION_PATH} />
                </AlertDescription>
              </Alert>
            ) : null}
            {view.kind === "not_found" ? (
              <Alert id={MESSAGE_ID} variant="destructive" tabIndex={-1}>
                <AlertDescription>{NOT_FOUND}</AlertDescription>
              </Alert>
            ) : null}

            {/* The one region of the status sentences: present from the first render, empty when there is no status. The
                negative margin takes back the gap of the empty one. */}
            <div role="status" data-testid="payment-status" className="flex flex-col items-start gap-2 text-ui empty:-mb-4">
              {status && phase === "paid" ? <p>Płatność przyjęta. Potwierdzenie wysłaliśmy na adres {order.email}.</p> : null}
              {status && phase === "cancelled" ? <p>Zamówienie zostało anulowane.</p> : null}
              {status && phase === "pending" ? (
                <>
                  <p className="font-semibold">Opłać do {formatDeadlineTime(status.paymentDeadline)}</p>
                  <p>Czekamy na potwierdzenie płatności…</p>
                  {windowOpen ? null : <p>Nie mamy jeszcze potwierdzenia płatności.</p>}
                </>
              ) : null}
              {status && phase === "after_deadline" ? (
                <p>Minął termin płatności. Jeśli zapłaciłeś, czekamy na potwierdzenie; w przeciwnym razie zamówienie zostanie anulowane.</p>
              ) : null}
              {status && phase === "retry" ? (
                <>
                  <p className="font-semibold">Opłać do {formatDeadlineTime(status.paymentDeadline)}</p>
                  {status.latestPayment?.status === "failed" ? <p className="text-destructive">Płatność nie powiodła się.</p> : null}
                </>
              ) : null}
            </div>
            {status && phase === "pending" ? (
              <>
                {status.latestPayment?.resumeUrl ? (
                  <Button asChild variant="link" className="px-0 underline">
                    <a href={status.latestPayment.resumeUrl}>Wróć do płatności</a>
                  </Button>
                ) : null}
                {windowOpen ? null : (
                  <div className="flex w-full flex-col items-start gap-4">
                    {checkButton}
                    {payForm("Zapłać innym sposobem")}
                  </div>
                )}
              </>
            ) : null}
            {status && phase === "after_deadline" && !windowOpen ? checkButton : null}
            {status && phase === "retry" ? payForm("Zapłać") : null}
          </Panel>
          <Panel as="aside" aria-labelledby="payment-next-title" className="flex min-w-0 flex-col gap-4 lg:col-span-5">
            <PanelTitle id="payment-next-title">Co dalej</PanelTitle>
            {showsFacts ? (
              <>
                <p className="text-ui text-muted-foreground">
                  {account
                    ? "Status zamówienia, numer przesyłki i historię sprawdzisz w każdej chwili w „Moich zamówieniach” na koncie."
                    : "Zachowaj ten link: status zamówienia, numer przesyłki i historię sprawdzisz pod nim w każdej chwili. Wysłaliśmy go też e-mailem."}
                </p>
                {/* A full load: the status page reads the token of the fragment when it starts. */}
                <Button asChild className="self-start">
                  <a href={statusHref}>{account ? "Zobacz zamówienie w koncie" : "Status zamówienia"}</a>
                </Button>
              </>
            ) : null}
            <Button asChild variant="outline" className="self-start">
              <Link href="/">
                <ArrowLeft aria-hidden strokeWidth={1.75} />
                Wróć do sklepu
              </Link>
            </Button>
          </Panel>
        </div>
      </ScreenBody>
    </ScreenMain>
  );
}

/** A fact of the order overview: the small uppercase label over the value (`.order-overview`). */
function OverviewFact({ label, className, children }: { label: string; className?: string; children: ReactNode }) {
  return (
    <div className={cn("min-w-0 bg-card px-5 py-[1.125rem]", className)}>
      <dt className="text-[0.6875rem] font-semibold tracking-[0.1em] text-muted-foreground uppercase">{label}</dt>
      <dd className="mt-1.5 font-semibold tabular-nums wrap-anywhere">{children}</dd>
    </div>
  );
}

function PayForm({
  providers,
  value,
  error,
  busy,
  label,
  onChange,
  onPay,
}: {
  providers: PaymentProvider[] | null;
  value: string | null;
  error: string | null;
  busy: boolean;
  label: string;
  onChange: (code: string) => void;
  onPay: (trigger: HTMLElement) => void;
}) {
  if (providers === null || providers.length === 0) {
    return (
      <Alert role="status">
        <AlertDescription>Płatności są chwilowo niedostępne. Spróbuj za chwilę.</AlertDescription>
      </Alert>
    );
  }
  return (
    <div className="flex w-full flex-col gap-4">
      <div
        role="radiogroup"
        aria-labelledby="payment-provider-label"
        aria-required="true"
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? PROVIDER_ERROR_ID : undefined}
        className="flex flex-col gap-2.5"
      >
        <span id="payment-provider-label" className="text-ui font-semibold">
          Sposób płatności
        </span>
        {providers.map(({ code, name }) => (
          <Label key={code} htmlFor={`${PROVIDER_PREFIX}${code}`} className={cn(RADIO_CARD, busy && BLOCKED_CHOICE)}>
            <input
              id={`${PROVIDER_PREFIX}${code}`}
              type="radio"
              name="payment-provider"
              value={code}
              checked={value === code}
              onChange={() => onChange(code)}
              {...blockedRadio(busy)}
              className={RADIO}
            />
            <span className="flex-1 font-semibold">{name}</span>
          </Label>
        ))}
        {error ? (
          <p id={PROVIDER_ERROR_ID} className="text-sm text-destructive">
            {error}
          </p>
        ) : null}
      </div>
      {/* aria-disabled, not disabled: a disabled button would drop the keyboard focus for the time of the request (#861). */}
      <Button type="button" size="lg" className="w-full" aria-disabled={busy || undefined} onClick={(event) => onPay(event.currentTarget)}>
        <Lock aria-hidden strokeWidth={1.75} />
        {label}
      </Button>
    </div>
  );
}

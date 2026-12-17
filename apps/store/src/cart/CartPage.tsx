"use client";

import { ArrowLeft, ArrowRight, BadgeCheck, ShoppingCart, Truck, X } from "lucide-react";
import Link from "next/link";
import { type MouseEvent, type ReactNode, useEffect, useLayoutEffect, useRef, useState } from "react";
import { type CartResult, type CartView, changeCartItemQuantity, loadCart, removeCartItem } from "@/api/client";
import { formatPrice } from "@/catalog/format-price";
import { ProductPhoto } from "@/catalog/ProductPhoto";
import { QuantityBox } from "@/components/QuantityBox";
import { Panel, PanelTitle, ScreenBody, ScreenHead, ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import {
  type CartActions,
  type CartOperation,
  NO_ACTIONS,
  actionsFinished,
  dropWaitingQuantity,
  give,
  hasRemovalGiven,
  hasWaitingQuantity,
  isIdle,
  isQuantitySent,
  isRemovalGiven,
  runActions,
  sendNext,
} from "./cart-actions";
import { announceCartChange } from "./events";
import { CART_RATE_LIMITED, SAVE_FAILED, SessionExpired } from "./messages";
import { aimedAtShownRows, pointerReleased, rowsMoved, watchPointer } from "./pointer-release";

type CartLine = CartView["lines"][number];

type Loaded =
  | { status: "loading" }
  | { status: "error" }
  | { status: "unauthorized" }
  | { status: "ready"; cart: CartView };

// Shown instead of a price or next to it; the API decides the state, the store only names it.
const STATE_LABELS: Record<Exclude<CartLine["state"], "purchasable">, string> = {
  no_price: "Cena niedostępna",
  out_of_stock: "Niedostępny",
  insufficient_stock: "Dostępna ilość jest mniejsza niż w koszyku",
  unavailable_product: "Produkt nie jest już dostępny",
};

const PHOTO_SIZES = "88px";
const MIN_QUANTITY = 1;
const MAX_QUANTITY = 99;
// The limit of a line the API sets too (its 409 says the same); a number over it keeps the quantity and says why.
const MAX_QUANTITY_MESSAGE = "Można dodać najwyżej 99 sztuk jednej pozycji.";

const TITLE_ID = "cart-title";
const RETRY_ID = "cart-retry";
const EMPTY_ID = "cart-empty";
const CHECKOUT_ID = "cart-checkout";
const CHECKOUT_PATH = "/checkout";
// The controls an action came from; the focus is looked up by them after the answer.
const QUANTITY_ID_PREFIX = "cart-quantity-";
const removeId = (variantId: string) => `cart-remove-${variantId}`;
const quantityId = (variantId: string) => `${QUANTITY_ID_PREFIX}${variantId}`;

// What the status region says. The region is one element for every state of the screen and only its text changes.
const LOADING = "Wczytywanie koszyka…";
const LINE_GONE = "Pozycja została już usunięta";
// The cart read again is empty: it may have become an order in another tab, which the page cannot know (K11).
const CART_NOW_EMPTY = "Koszyk zmienił się w międzyczasie i jest teraz pusty.";
const REMOVED_UNNAMED = "Usunięto pozycję z koszyka.";
const SAVING = "Zapisujemy zmiany w koszyku…";
// At "Przejdź do kasy" when a change it waited for was not saved.
const NOT_SAVED = "Nie udało się zapisać zmian w koszyku. Sprawdź pozycje i spróbuj ponownie.";

/**
 * How an operation of the cart page ended: saved, refused (a message at the line), gone (a 404 of a line that is not in
 * the cart any more) or unauthorized (a 401 drops the actions still waiting).
 */
type Outcome = "saved" | "refused" | "gone" | "unauthorized";

/**
 * "Przejdź do kasy" activated while operations were on their way or waited: `waiting` for them (the controls of the
 * lines are locked), `failed` when one of them was not saved (a message at the link), `none` otherwise.
 */
type Checkout = "none" | "waiting" | "failed";

/**
 * The cart of the browser, loaded from `/api/cart`. Every view comes from the last answer of the API; nothing is
 * computed here, and a refused change leaves the last view as it was. One operation goes to the API at a time; an
 * action given meanwhile waits at its line (`cart-actions.ts`) and goes after the answer, also when the page is left.
 *
 * The one status region (`cart-status`) says what the page is doing or did: it reads the cart, a line was removed, a
 * line was gone already. Its text stays until the next operation the customer starts; an operation that waited for
 * the one before it does not clear the text, it only replaces it with its own. After a removal the focus goes to the
 * next line, and after a retry of the load to the title, but only when the customer did not move it meanwhile.
 *
 * "Przejdź do kasy" first commits the entry of the focused quantity field. With nothing on its way and nothing waiting
 * the link works as a link; otherwise the page waits for the operations, with the controls locked, and opens the
 * checkout only when all of them were saved and the cart can be ordered (docs/features/cart/spec.md, „Przejście do
 * kasy”). A failure, a 404, a 401 or leaving the page ends the waiting without the checkout.
 */
export function CartPage() {
  const [loaded, setLoaded] = useState<Loaded>({ status: "loading" });
  const [lineErrors, setLineErrors] = useState<Record<string, string>>({});
  // The text of the status region once the cart is read; "" says nothing.
  const [status, setStatus] = useState("");
  // "Spróbuj ponownie" reads the cart again while the error stays (the button keeps the focus). The ref stops a second
  // activation before the render that shows the state.
  const [retrying, setRetrying] = useState(false);
  const retryRunning = useRef(false);
  // Where the focus goes after an answer (an element id): set only when the customer left it where the action came from.
  const [attention, setAttention] = useState<{ id: string; seq: number } | null>(null);
  // The view the page shows, for an answer that comes after a render: the operations that waited for another one run
  // in the closure of the render that started the sending, whose `loaded` is old by then.
  const view = useRef<CartView | null>(null);
  // Bumped after the answer to an operation of the line, so that its quantity field shows the quantity of the last
  // view (also after a refused change).
  const [resets, setResets] = useState<Record<string, number>>({});
  // The actions are read and changed through the ref only: an answer must not see the actions of the render that sent
  // the request. The state is the copy the render shows.
  const actions = useRef<CartActions>(NO_ACTIONS);
  const [shownActions, setShownActions] = useState<CartActions>(NO_ACTIONS);
  // Read and changed through the ref like the actions; the state is the copy the render shows.
  const checkout = useRef<Checkout>("none");
  const [shownCheckout, setShownCheckout] = useState<Checkout>("none");
  // The sending goes on after the page is left (`runActions`); a late answer must not open the checkout then.
  const mounted = useRef(false);
  // The waiting ended with a cart that can be ordered: the link is clicked once, after the render that shows it. The
  // state brings the render, the ref makes the click happen once.
  const [openings, setOpenings] = useState(0);
  const openRequested = useRef(false);

  // The answers of the operations wait while a pointer is pressed (`pointer-release.ts`).
  useEffect(() => watchPointer(), []);

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  useEffect(() => {
    let active = true;
    // Actions given on a cart page that was left may still run: the cart is read after them, not before.
    void actionsFinished()
      .then(() => loadCart())
      .then((result) => {
        if (active) applyLoaded(toLoaded(result));
      });
    return () => {
      active = false;
    };
  }, []);

  useLayoutEffect(() => {
    if (attention) document.getElementById(attention.id)?.focus();
  }, [attention]);

  // The checkout opens through the link once the render of the last answer shows it: an earlier answer may have put
  // the inactive button in its place. The page is idle by then, so the click goes to `next/link`, as without the
  // waiting (a navigation of the client), and the page is not locked when that navigation does not happen.
  useEffect(() => {
    if (!openRequested.current) return;
    openRequested.current = false;
    document.getElementById(CHECKOUT_ID)?.click();
  }, [openings]);

  function applyLoaded(next: Loaded) {
    view.current = next.status === "ready" ? next.cart : null;
    setLoaded(next);
  }

  /** The focus is still on the control the action came from, or was lost with it (F2). */
  function focusStays(originId: string): boolean {
    const focus = document.activeElement;
    return focus === null || focus === document.body || focus === document.getElementById(originId);
  }

  /** The focus is on the body or on an element of the cart that is not the title: the view of an expired session takes it away. */
  function focusLeavesWithView(): boolean {
    const focus = document.activeElement;
    if (focus === null || focus === document.body) return true;
    return focus.closest("main") !== null && focus.id !== TITLE_ID;
  }

  function focusAt(id: string) {
    setAttention((current) => ({ id, seq: (current?.seq ?? 0) + 1 }));
  }

  async function retry() {
    if (retryRunning.current) return;
    retryRunning.current = true;
    setRetrying(true);
    const result = toLoaded(await loadCart());
    const keepsFocus = focusStays(RETRY_ID);
    retryRunning.current = false;
    setRetrying(false);
    applyLoaded(result);
    if (keepsFocus) focusAt(result.status === "error" ? RETRY_ID : TITLE_ID);
  }

  function show(cart: CartView) {
    // A line that went moves the rows below it under a resting mouse (#887).
    if (view.current !== null && view.current.lines.length !== cart.lines.length) rowsMoved();
    applyLoaded({ status: "ready", cart });
    announceCartChange(cart.totals.itemCount);
  }

  /**
   * A line the page showed is not in the cart of the answer: the focus it had goes to a line that is left (F3). A
   * quantity is committed by leaving its field, also with Tab to "Usuń" of the same line, so the focus there counts as
   * where the change came from.
   */
  function moveFocusFromGoneLine(operation: CartOperation, before: CartView | null, after: CartView) {
    const target = focusAfterGone(before, after, operation.variantId);
    if (target !== null && originsOf(operation).some((origin) => focusStays(origin))) focusAt(target);
  }

  /**
   * The cart of the answer has no link to the checkout any more (it is empty or has a line that cannot be bought): the
   * focus the link had goes to the text of the empty cart or to the title (F3), however the waiting for it ended.
   */
  function moveFocusFromGoneLink(before: CartView | null, after: CartView) {
    if (before === null || !canBeOrdered(before) || canBeOrdered(after)) return;
    if (focusStays(CHECKOUT_ID)) focusAt(after.lines.length === 0 ? EMPTY_ID : TITLE_ID);
  }

  function resetQuantityField(variantId: string) {
    setResets((current) => ({ ...current, [variantId]: (current[variantId] ?? 0) + 1 }));
  }

  function showLineError(variantId: string, message: string | null) {
    setLineErrors((current) => {
      const next = { ...current };
      if (message === null) delete next[variantId];
      else next[variantId] = message;
      return next;
    });
  }

  function setActions(next: CartActions) {
    actions.current = next;
    setShownActions(next);
  }

  function setCheckout(next: Checkout) {
    checkout.current = next;
    setShownCheckout(next);
  }

  /** An entry not committed yet is committed the way a click elsewhere does it: by leaving the field. */
  function commitFocusedEntry() {
    const focused = document.activeElement;
    if (focused instanceof HTMLInputElement && focused.id.startsWith(QUANTITY_ID_PREFIX)) focused.blur();
  }

  /**
   * "Przejdź do kasy": the link itself when nothing is on its way and nothing waits; otherwise the page waits for the
   * operations and keeps the focus on the link (F1). A click with a modifier key is left to the browser (a new tab or
   * window), outside the guarantee of the page.
   */
  function goToCheckout(event: MouseEvent<HTMLAnchorElement>) {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    if (checkout.current === "waiting") {
      event.preventDefault();
      return;
    }
    const link = event.currentTarget;
    commitFocusedEntry();
    if (isIdle(actions.current)) {
      // `next/link` opens the checkout.
      if (checkout.current === "failed") setCheckout("none");
      return;
    }
    event.preventDefault();
    setStatus("");
    setCheckout("waiting");
    if (document.activeElement !== link) link.focus();
  }

  /**
   * Every operation is answered: the checkout the customer asked for opens when the cart can be ordered, through the link
   * itself after the render of this cart (the effect above), so a cart page the browser keeps for "Wstecz" waits for
   * nothing. A page that was left opens nothing.
   */
  function finishCheckout() {
    const cart = view.current;
    if (checkout.current !== "waiting") return;
    setCheckout("none");
    if (!mounted.current || cart === null || !canBeOrdered(cart)) return;
    openRequested.current = true;
    setOpenings((count) => count + 1);
  }

  /** Sends the operation at once when nothing is on its way; otherwise it waits at its line. */
  function request(operation: CartOperation) {
    const before = actions.current;
    const after = give(before, operation);
    if (after === before) return;
    setActions(after);
    if (before.sent === null) runActions(sendAll);
  }

  /** The customer changed the entry of a field: its waiting quantity is not sent. */
  function editQuantity(variantId: string) {
    const after = dropWaitingQuantity(actions.current, variantId);
    if (after !== actions.current) setActions(after);
  }

  /** Sends the waiting operations one by one, in their order, until none is left or the session expires. */
  async function sendAll() {
    // The first operation was given by the customer after the earlier ones ended, so it clears the text of the status
    // region; the ones that waited for another operation only replace it with their own text.
    let givenNow = true;
    for (;;) {
      const next = sendNext(actions.current);
      setActions(next);
      if (next.sent === null) {
        finishCheckout();
        return;
      }
      const outcome = await send(next.sent, givenNow);
      givenNow = false;
      if (outcome === "unauthorized") {
        // The view of the expired session has no controls: the focus that is in the cart (a field, a "Usuń", the link) or
        // on the body would be lost with it, so it goes to the title (F2, F3); a focus outside the cart stays.
        const keepsFocus = focusLeavesWithView();
        setActions(NO_ACTIONS);
        if (checkout.current === "waiting") setCheckout("none");
        applyLoaded({ status: "unauthorized" });
        if (keepsFocus) focusAt(TITLE_ID);
        return;
      }
      // An operation that was not saved ends the waiting for good: a later success does not bring it back.
      if (outcome !== "saved" && checkout.current === "waiting") setCheckout(outcome === "gone" ? "none" : "failed");
    }
  }

  async function send(operation: CartOperation, givenNow: boolean): Promise<Outcome> {
    const { variantId, action } = operation;
    // The message of the line stays while its operation runs: it going at the start (a blur, so the mouse down on a
    // control below) would move that control before the mouse up. The answer takes it away or replaces it.
    if (givenNow) setStatus("");
    const result = action.kind === "remove" ? await removeCartItem(variantId) : await changeCartItemQuantity(variantId, action.quantity);
    // An answer is applied when no pointer is pressed: it changes the page, and the control under the pointer must not move.
    await pointerReleased();
    if (result.status === "ok") {
      const before = view.current;
      show(result.data);
      showLineError(variantId, null);
      // The field shows the quantity the API answered with, also when it is not the one typed.
      resetQuantityField(variantId);
      if (action.kind === "remove") setStatus(removedText(before, variantId));
      moveFocusFromGoneLink(before, result.data);
      moveFocusFromGoneLine(operation, before, result.data);
      return "saved";
    }
    if (result.status === "unauthorized") return "unauthorized";
    if (result.status === "not_found" || result.status === "failed") {
      // The cart read again decides. A 404 does not prove the line is gone (an unavailable product answers 404 to a
      // change). No answer (a lost connection, the limit of the browser, a 5xx) does not prove the write was not done:
      // it is not sent again (docs/features/kasa-fixes/spec.md, K1), and a cart that already has it counts as saved.
      const reloaded = await loadCart();
      await pointerReleased();
      if (reloaded.status === "unauthorized") return "unauthorized";
      if (reloaded.status === "ok") {
        const before = view.current;
        show(reloaded.data);
        moveFocusFromGoneLink(before, reloaded.data);
        const line = reloaded.data.lines.find((candidate) => candidate.variantId === variantId);
        const done = result.status === "failed" && (action.kind === "remove" ? line === undefined : line?.quantity === action.quantity);
        if (done || line === undefined) {
          showLineError(variantId, null);
          resetQuantityField(variantId);
          // An empty cart read again is told without giving it to the operation, whose result is not known (K11).
          setStatus(reloaded.data.lines.length === 0 ? CART_NOW_EMPTY : done && action.kind === "remove" ? removedText(before, variantId) : done ? "" : LINE_GONE);
          moveFocusFromGoneLine(operation, before, reloaded.data);
          return done ? "saved" : "gone";
        }
      }
      showLineError(variantId, (result.status === "not_found" && reloaded.status === "ok" && result.detail) || SAVE_FAILED);
    } else if (result.status === "rate_limited") {
      showLineError(variantId, CART_RATE_LIMITED);
    } else {
      showLineError(variantId, (result.status === "conflict" && result.detail) || SAVE_FAILED);
    }
    resetQuantityField(variantId);
    return "refused";
  }

  const linesLocked = shownCheckout === "waiting";
  // What the status region says now; the texts of the other operations of the screen are chosen here too.
  const statusText = loaded.status === "loading" || retrying ? LOADING : linesLocked ? SAVING : status;

  return (
    <ScreenMain>
      <ScreenHead crumbs={[{ name: "Koszyk" }]} step={1}>
        <ScreenTitle id={TITLE_ID} tabIndex={-1}>
          Koszyk
        </ScreenTitle>
      </ScreenHead>
      <ScreenBody className="flex flex-col gap-6">
        {loaded.status === "unauthorized" ? (
          <Alert variant="destructive">
            <AlertDescription>
              <SessionExpired returnTo="/cart" />
            </AlertDescription>
          </Alert>
        ) : null}
        {loaded.status === "error" ? (
          <div className="flex flex-col items-start gap-3">
            {retrying ? null : (
              <Alert variant="destructive">
                <AlertDescription>Nie udało się wczytać koszyka</AlertDescription>
              </Alert>
            )}
            {/* A running read blocks with `aria-disabled`, not `disabled`: a disabled button loses the keyboard focus. */}
            <Button
              id={RETRY_ID}
              type="button"
              variant="outline"
              aria-disabled={retrying || undefined}
              onClick={() => void retry()}
            >
              Spróbuj ponownie
            </Button>
          </div>
        ) : null}
        {loaded.status === "ready" ? (
          loaded.cart.lines.length === 0 ? (
            <EmptyCart />
          ) : (
            <div className="grid gap-6 lg:grid-cols-12 lg:gap-8">
              <Panel className="lg:col-span-8">
                <CartDelivery delivery={loaded.cart.delivery} freeDelivery={loaded.cart.freeDelivery} currency={loaded.cart.totals.currency} />
                {/* The column heads of the template table, for the eye only: every value of a line is named in it. */}
                <div
                  aria-hidden
                  className="mt-8 hidden grid-cols-[5.5rem_minmax(0,1fr)_5.5rem_7rem_6rem_2.25rem] gap-x-4 border-b border-border pb-3.5 text-label font-semibold tracking-[0.08em] text-muted-foreground uppercase md:grid xl:gap-x-6"
                >
                  <span className="col-span-2">Produkt</span>
                  <span>Cena</span>
                  <span>Ilość</span>
                  <span className="col-span-2 pr-[3.25rem] text-right xl:pr-[3.75rem]">Wartość</span>
                </div>
                <ul aria-label="Pozycje koszyka" className="flex flex-col max-md:mt-6">
                  {loaded.cart.lines.map((line) => (
                    <CartLineRow
                      key={line.variantId}
                      line={line}
                      quantitySaving={isQuantitySent(shownActions, line.variantId)}
                      removalGiven={isRemovalGiven(shownActions, line.variantId)}
                      removalRunning={hasRemovalGiven(shownActions)}
                      quantityWaiting={hasWaitingQuantity(shownActions, line.variantId)}
                      locked={linesLocked}
                      error={lineErrors[line.variantId]}
                      resetKey={resets[line.variantId] ?? 0}
                      onEditQuantity={() => editQuantity(line.variantId)}
                      onQuantityOverLimit={() => showLineError(line.variantId, MAX_QUANTITY_MESSAGE)}
                      onChangeQuantity={(quantity) => request({ variantId: line.variantId, action: { kind: "quantity", quantity } })}
                      onRemove={() => request({ variantId: line.variantId, action: { kind: "remove" } })}
                    />
                  ))}
                </ul>
                <div className="mt-8">
                  <Link href="/" className="inline-flex items-center gap-2 font-semibold text-foreground transition-colors hover:text-primary">
                    <ArrowLeft aria-hidden className="size-4" strokeWidth={1.75} />
                    Kontynuuj zakupy
                  </Link>
                </div>
              </Panel>
              <aside aria-labelledby="cart-summary-title" className="lg:col-span-4">
                <Panel className="lg:sticky lg:top-[calc(3.5rem+1.5rem)]">
                  <CartSummary cart={loaded.cart} />
                  <CheckoutButton cart={loaded.cart} checkout={shownCheckout} onActivate={goToCheckout} />
                </Panel>
              </aside>
            </div>
          )
        ) : null}
        {/*
          The last element of the screen, so that its text appearing and going (also at the mouse down that starts an
          operation, when the focus leaves a field) never moves a control the customer is about to press. An empty region
          takes no room: the negative margin cancels the gap above it.
        */}
        <p role="status" data-testid="cart-status" className="break-words text-muted-foreground empty:-mt-6">
          {statusText}
        </p>
      </ScreenBody>
    </ScreenMain>
  );
}

/** The empty cart as the template (`.custom-empty`): a white card with the cart in a tinted circle, a title and the way back. */
function EmptyCart() {
  return (
    <div className="rounded-xl bg-card px-6 py-14 text-center shadow-card">
      <span aria-hidden className="mx-auto grid size-11 place-items-center rounded-full bg-soft text-primary">
        <ShoppingCart className="size-[1.375rem]" strokeWidth={1.75} />
      </span>
      <h2 id={EMPTY_ID} tabIndex={-1} className="mt-5 text-2xl font-semibold tracking-[-0.03em]">
        Twój koszyk jest pusty
      </h2>
      <p className="mx-auto mt-2 max-w-sm text-soft-foreground">Dodaj produkty z katalogu, a zobaczysz je tutaj.</p>
      <div className="mt-6 flex flex-wrap justify-center gap-3">
        <Button asChild>
          <Link href="/">Zobacz produkty</Link>
        </Button>
      </div>
    </div>
  );
}

/** The cart has the link to the checkout: lines, all of which can be bought. */
const canBeOrdered = (cart: CartView): boolean => cart.lines.length > 0 && !cart.hasExcludedLines;

function toLoaded(result: CartResult<CartView>): Loaded {
  if (result.status === "ok") return { status: "ready", cart: result.data };
  return { status: result.status === "unauthorized" ? "unauthorized" : "error" };
}

/** The status text after a removal: the name of the line like the label of its quantity field, or none for a line without a name. */
function removedText(before: CartView | null, variantId: string): string {
  const product = before?.lines.find((line) => line.variantId === variantId)?.product;
  if (!product?.name) return REMOVED_UNNAMED;
  return `Usunięto z koszyka: ${product.variantLabel ? `${product.name}, ${product.variantLabel}` : product.name}.`;
}

/**
 * The id of the element that takes the focus of a line that is not in the cart any more: "Usuń" of the next line that
 * is left, else of the previous one; the text of the empty cart when nothing is left. Null when the line is still there
 * (or was not shown), so the focus stays.
 */
function focusAfterGone(before: CartView | null, after: CartView, variantId: string): string | null {
  const index = before?.lines.findIndex((line) => line.variantId === variantId) ?? -1;
  if (before === null || index === -1 || after.lines.some((line) => line.variantId === variantId)) return null;
  if (after.lines.length === 0) return EMPTY_ID;
  const left = (lines: CartLine[]) => lines.filter((line) => after.lines.some((kept) => kept.variantId === line.variantId));
  const target = left(before.lines.slice(index + 1))[0] ?? left(before.lines.slice(0, index)).at(-1) ?? after.lines[0];
  return removeId(target.variantId);
}

/** The controls an operation came from: its removal button, and for a quantity also its field (committed by Tab too). */
function originsOf({ variantId, action }: CartOperation): string[] {
  return action.kind === "remove" ? [removeId(variantId)] : [quantityId(variantId), removeId(variantId)];
}

/** The order summary of the template (`.totals-row`): the count, then the total in the row of the total (24/700). */
function CartSummary({ cart }: { cart: CartView }) {
  return (
    <>
      <PanelTitle id="cart-summary-title">Podsumowanie</PanelTitle>
      <dl className="mt-4">
        <div className="flex items-baseline justify-between gap-4 border-b border-border py-3.5 text-ui tabular-nums">
          <dt className="text-soft-foreground">Liczba sztuk</dt>
          <dd className="font-semibold" data-testid="cart-item-count">
            {cart.totals.itemCount}
          </dd>
        </div>
        {cart.cartPromotion?.amountGross != null ? (
          <div className="flex items-baseline justify-between gap-4 border-b border-border py-3.5 text-ui tabular-nums">
            <dt className="min-w-0 text-soft-foreground wrap-anywhere">{cart.cartPromotion.name}</dt>
            <dd className="shrink-0 font-semibold" data-testid="cart-promotion">
              −{formatPrice(cart.cartPromotion.amountGross, cart.totals.currency)}
            </dd>
          </div>
        ) : null}
        <div className="flex items-baseline justify-between gap-4 pt-5 text-ui tabular-nums">
          <dt className="font-semibold">Wartość brutto</dt>
          <dd className="text-2xl font-bold tracking-[-0.03em]" data-testid="cart-total">
            {formatPrice(cart.totals.gross, cart.totals.currency)}
          </dd>
        </div>
      </dl>
      {cart.hasExcludedLines ? <p className="mt-2 text-sm text-destructive">Część produktów nie jest wliczona</p> : null}
    </>
  );
}

/**
 * The delivery note of the template (`.shipping-meter`) above the lines, as the API computed it: the cheapest cost
 * ("Dostawa od", or "Darmowa dostawa" when it is 0) and what is missing to free delivery. Without the bar of the
 * template: the API gives no threshold to measure it against. The method is chosen in the checkout. The region is there
 * before the rows change, so a screen reader announces the change after every edit of the cart.
 */
function CartDelivery({ delivery, freeDelivery, currency }: { delivery: CartView["delivery"]; freeDelivery: CartView["freeDelivery"]; currency: string }) {
  const fromGross = delivery?.fromGross ?? null;
  const missingToFreeGross = delivery?.missingToFreeGross ?? null;
  const free = fromGross === 0;
  return (
    <div data-testid="cart-delivery" aria-live="polite" aria-atomic="true">
      {fromGross === null && missingToFreeGross === null ? null : (
        <div
          className={cn(
            "flex items-start gap-3 rounded-lg px-5 py-4 text-ui transition-colors duration-500",
            free ? "bg-success-tint" : "bg-chip",
          )}
        >
          {free ? (
            <BadgeCheck aria-hidden className="mt-px size-5 shrink-0 text-success" strokeWidth={1.75} />
          ) : (
            <Truck aria-hidden className="mt-px size-5 shrink-0 text-primary" strokeWidth={1.75} />
          )}
          <div className="flex flex-col gap-0.5">
            {fromGross === null ? null : (
              <p data-testid="cart-delivery-from">
                {free ? <strong className="font-semibold">Darmowa dostawa</strong> : `Dostawa od ${formatPrice(fromGross, currency)}`}
              </p>
            )}
            {freeDelivery === null ? null : (
              <p data-testid="cart-free-delivery" className="text-sm text-muted-foreground wrap-anywhere">
                {freeDelivery.name}
              </p>
            )}
            {missingToFreeGross === null ? null : (
              <p data-testid="cart-delivery-missing">
                Do <strong className="font-semibold">darmowej dostawy</strong> brakuje{" "}
                <strong className="font-semibold">{formatPrice(missingToFreeGross, currency)}</strong>
              </p>
            )}
          </div>
        </div>
      )}
    </div>
  );
}

const EXCLUDED_LINES_HINT = "Usuń albo popraw oznaczone pozycje, żeby złożyć zamówienie.";

/**
 * The way to the checkout; a cart with a line that cannot be bought (`hasExcludedLines` of the API) cannot be ordered.
 * The link stays a link while it waits for the changes of the cart: `aria-disabled`, not a button with `disabled`, so it
 * keeps the focus. The message of a change it waited for in vain is under it, so it never moves the link.
 */
function CheckoutButton({
  cart,
  checkout,
  onActivate,
}: {
  cart: CartView;
  checkout: Checkout;
  onActivate: (event: MouseEvent<HTMLAnchorElement>) => void;
}) {
  if (!cart.hasExcludedLines) {
    return (
      <div className="mt-5 flex flex-col gap-2">
        <Button asChild size="lg" className="w-full">
          <Link id={CHECKOUT_ID} href={CHECKOUT_PATH} aria-disabled={checkout === "waiting" || undefined} onClick={onActivate}>
            Przejdź do kasy
            <ArrowRight aria-hidden strokeWidth={1.75} />
          </Link>
        </Button>
        {checkout === "failed" ? (
          <Alert variant="destructive">
            <AlertDescription>{NOT_SAVED}</AlertDescription>
          </Alert>
        ) : null}
      </div>
    );
  }
  return (
    <div className="mt-5 flex flex-col gap-2">
      <Button type="button" size="lg" className="w-full" disabled aria-describedby="checkout-blocked">
        Przejdź do kasy
        <ArrowRight aria-hidden strokeWidth={1.75} />
      </Button>
      <p id="checkout-blocked" className="text-sm text-muted-foreground">
        {EXCLUDED_LINES_HINT}
      </p>
    </div>
  );
}

/**
 * A row of the cart table of the template (`.cart-table`): the photo (88 px), the name with the variant, the price,
 * the quantity, the subtotal and the round remove button. Below 768 px the row is the card of the template, in the order
 * of the document: the photo beside the name, the price, then the quantity, the subtotal and the remove button in one row.
 *
 * `quantitySaving`: the change of this line's quantity is on its way, so its field is read-only. `removalGiven`: its
 * removal is on its way or waits, so both controls are inactive. `quantityWaiting`: a quantity of this line waits for
 * the operation of another line. `locked`: the page waits for its operations to open the checkout, so both controls are
 * inactive.
 */
function CartLineRow({
  line,
  quantitySaving,
  removalGiven,
  removalRunning,
  quantityWaiting,
  locked,
  error,
  resetKey,
  onEditQuantity,
  onQuantityOverLimit,
  onChangeQuantity,
  onRemove,
}: {
  line: CartLine;
  quantitySaving: boolean;
  removalGiven: boolean;
  /** A removal of some line is not answered yet: this "Usuń" waits for it too. */
  removalRunning: boolean;
  quantityWaiting: boolean;
  locked: boolean;
  error?: string;
  resetKey: number;
  onEditQuantity: () => void;
  onQuantityOverLimit: () => void;
  onChangeQuantity: (quantity: number) => void;
  onRemove: () => void;
}) {
  const name = line.product?.name;
  const variantLabel = line.product?.variantLabel;
  const removeInactive = removalGiven || removalRunning || locked;
  return (
    <li className="grid grid-cols-[5.5rem_minmax(0,1fr)_auto_auto] [grid-template-areas:'thumb_name_name_name'_'thumb_price_price_price'_'qty_qty_total_remove'] items-center gap-x-4 gap-y-1.5 border-b border-border py-5 text-ui md:grid-cols-[5.5rem_minmax(0,1fr)_5.5rem_7rem_6rem_2.25rem] md:[grid-template-areas:'thumb_name_price_qty_total_remove'] xl:gap-x-6 md:py-[1.375rem]">
      <div className="w-[5.5rem] self-start overflow-hidden rounded-md bg-product [grid-area:thumb] md:self-center">
        {line.product ? <ProductPhoto image={line.product.image} sizes={PHOTO_SIZES} className="mix-blend-multiply" /> : null}
      </div>
      <div className="flex min-w-0 flex-col [grid-area:name]">
        {name ? <h2 className="text-ui leading-[1.35] font-semibold wrap-anywhere">{name}</h2> : null}
        {variantLabel ? (
          <p data-testid="variant-label" className="mt-0.5 text-xs text-muted-foreground wrap-anywhere">
            {variantLabel}
          </p>
        ) : null}
        {line.state === "purchasable" ? null : <p className="mt-1.5 text-xs font-medium text-destructive">{STATE_LABELS[line.state]}</p>}
      </div>
      <div className="text-xs tabular-nums [grid-area:price] md:text-ui">
        {line.unitPrice ? (
          <p>
            <span className="text-muted-foreground md:sr-only">Cena: </span>
            <span data-testid="unit-price">{formatPrice(line.unitPrice.gross, line.unitPrice.currency)}</span>
          </p>
        ) : null}
      </div>
      <div className="mt-1.5 [grid-area:qty] md:mt-0">
        <QuantityField
          id={quantityId(line.variantId)}
          name={name ? (variantLabel ? `${name}, ${variantLabel}` : name) : undefined}
          quantity={line.quantity}
          resetKey={resetKey}
          locked={quantitySaving || removalGiven || locked}
          waiting={quantityWaiting}
          onEdit={onEditQuantity}
          onOverLimit={onQuantityOverLimit}
          onCommit={onChangeQuantity}
        />
      </div>
      <div className="mt-1.5 justify-self-end [grid-area:total] md:mt-0">
        {line.lineTotal ? (
          <p data-testid="line-total" className="font-semibold tabular-nums">
            {formatPrice(line.lineTotal.gross, line.lineTotal.currency)}
          </p>
        ) : null}
      </div>
      <div className="mt-1.5 justify-self-end [grid-area:remove] md:mt-0">
        {/* aria-disabled, not disabled: a disabled button would drop the keyboard focus while the removal is on its way. */}
        <button
          id={removeId(line.variantId)}
          type="button"
          aria-disabled={removeInactive || undefined}
          className="inline-grid size-9 place-items-center rounded-full text-muted-foreground transition-colors hover:bg-destructive-tint hover:text-destructive aria-disabled:cursor-not-allowed aria-disabled:bg-transparent aria-disabled:text-muted-foreground"
          onClick={(event) => {
            // A press of a mouse that rested while the rows moved was aimed at another line (#887): nothing happens.
            if (!removeInactive && aimedAtShownRows(event)) onRemove();
          }}
          aria-label={name ? `Usuń: ${name}` : "Usuń"}
        >
          <X aria-hidden className="size-4" strokeWidth={1.75} />
        </button>
      </div>
      {error ? (
        <Alert variant="destructive" className="col-span-full mt-2">
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}
    </li>
  );
}

/**
 * Commits a changed number on blur or Enter; anything but a whole number from 1 to 99 goes back to the quantity, and a
 * whole number over 99 also says the limit (`onOverLimit`), so the quantity does not come back without a word.
 * It is the same element for the whole life of the line, so the keyboard focus stays where the customer put it: while
 * the change of its quantity is saved or its removal is given, the field is `aria-disabled` and read-only (not
 * `disabled`, which would drop the focus) and ignores every commit. A committed quantity that waits for the operation
 * of another line stays in the field, which stays editable: a new entry drops it (`onEdit`). `resetKey` brings the
 * quantity of the line back after the answer to its own operation; an answer for another line does not overwrite an
 * entry not committed yet or a waiting quantity.
 */
function QuantityField({
  id,
  name,
  quantity,
  resetKey,
  locked,
  waiting,
  onEdit,
  onOverLimit,
  onCommit,
}: {
  id: string;
  name?: string;
  quantity: number;
  resetKey: number;
  locked: boolean;
  waiting: boolean;
  onEdit: () => void;
  onOverLimit: () => void;
  onCommit: (quantity: number) => void;
}): ReactNode {
  const [draft, setDraft] = useState(String(quantity));
  const [shown, setShown] = useState({ quantity, resetKey });

  if (shown.resetKey !== resetKey) {
    // The answer to the line's own operation: the field shows its quantity, also after a refused change.
    setShown({ quantity, resetKey });
    setDraft(String(quantity));
  } else if (shown.quantity !== quantity) {
    // The answer to another line's operation brings a new quantity of this one: only an untouched field shows it.
    setShown({ quantity, resetKey });
    if (!waiting && draft === String(shown.quantity)) setDraft(String(quantity));
  }

  function commitValue(value: number) {
    if (locked) return;
    if (!Number.isInteger(value) || value < MIN_QUANTITY || value > MAX_QUANTITY || value === quantity) {
      setDraft(String(quantity));
      if (Number.isInteger(value) && value > MAX_QUANTITY) onOverLimit();
      return;
    }
    setDraft(String(value));
    onCommit(value);
  }

  function commit() {
    commitValue(draft.trim() === "" ? Number.NaN : Number(draft));
  }

  // The steppers of the template (`.qty .qty-btn`) commit the quantity of the line one up or down, like an entry.
  function step(by: number) {
    if (locked) return;
    const base = Number.isInteger(Number(draft)) && draft.trim() !== "" ? Number(draft) : quantity;
    // A step past the limits does nothing: it must not bring back the quantity over an entry that waits.
    if (base + by < MIN_QUANTITY || base + by > MAX_QUANTITY) return;
    // A step is a new entry: it drops the quantity that waits, like typing, so a step back to the quantity sends nothing.
    onEdit();
    commitValue(base + by);
  }

  return (
    <QuantityBox
      id={id}
      name={name}
      locked={locked}
      minusInactive={quantity <= MIN_QUANTITY}
      plusInactive={quantity >= MAX_QUANTITY}
      onStep={step}
      min={MIN_QUANTITY}
      max={MAX_QUANTITY}
      value={draft}
      onChange={(event) => {
        if (locked) return;
        setDraft(event.target.value);
        onEdit();
      }}
      onBlur={commit}
      onKeyDown={(event) => {
        if (event.key === "Enter") {
          event.preventDefault();
          commit();
        }
      }}
    />
  );
}

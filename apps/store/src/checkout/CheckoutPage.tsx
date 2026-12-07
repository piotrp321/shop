"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { type FormEvent, type KeyboardEvent, type MouseEvent, useEffect, useEffectEvent, useRef, useState } from "react";
import {
  type AccountSession,
  type BillingDetailsInput,
  type CartView,
  loadAccountSession,
  loadCart,
  type PlaceOrderInput,
  type PlaceOrderResult,
  placeOrder,
} from "@/api/client";
import { announceSession } from "@/account/session-events";
import { actionsFinished } from "@/cart/cart-actions";
import { announceCartChange } from "@/cart/events";
import { SessionExpired } from "@/cart/messages";
import { formatPrice } from "@/catalog/format-price";
import { ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Separator } from "@/components/ui/separator";
import { cn } from "@/lib/utils";
import { GUEST_BUYER } from "./buyer";
import { cartChanges } from "./cart-changes";
import { navigateTo } from "./navigate";
import type { PaymentProvider } from "./payment-api";
import { clearPendingOrder, type PendingOrder, readPendingOrder, savePendingOrder } from "./pending-order";

type Loaded =
  | { status: "loading" }
  | { status: "error" }
  | { status: "unauthorized" }
  | { status: "ready"; cart: CartView; session: AccountSession };

type Form = { email: string; fullName: string; phone: string; street: string; postalCode: string; city: string };
type FieldName = keyof Form;

/**
 * Other details for the invoice than the contact and the address (docs/features/invoicing/spec.md, D2): sent only when
 * `wanted`; a person has no NIP field.
 */
type Billing = { wanted: boolean; type: BillingDetailsInput["type"]; name: string; nip: string; street: string; postalCode: string; city: string };
type BillingField = "type" | "name" | "nip" | "street" | "postalCode" | "city";
type BillingText = Exclude<BillingField, "type">;

/** The refusals after which the checkout reads the cart and tells what changed (#852). */
type ChangeReason = "cart_changed" | "total_changed";

/** Why the last order was not placed; each is shown above the form (the UI table of the checkout spec). */
type Failure =
  | { kind: "conflict"; detail: string; offersCart: boolean }
  | { kind: "changed"; reason: ChangeReason; changes: string[] }
  /** The buyer changed: `email` is the account of the session read, null when it is signed out. */
  | { kind: "buyer"; email: string | null }
  | { kind: "not_found" }
  | { kind: "unauthorized" }
  | { kind: "message"; text: string };

const FIELDS: { name: FieldName; label: string; type: string; autoComplete: string }[] = [
  { name: "email", label: "E-mail", type: "email", autoComplete: "email" },
  { name: "fullName", label: "Imię i nazwisko", type: "text", autoComplete: "name" },
  { name: "phone", label: "Telefon", type: "tel", autoComplete: "tel" },
  { name: "street", label: "Ulica i numer", type: "text", autoComplete: "street-address" },
  { name: "postalCode", label: "Kod pocztowy", type: "text", autoComplete: "postal-code" },
  { name: "city", label: "Miejscowość", type: "text", autoComplete: "address-level2" },
];

/** The fields of the other details for the invoice, in the order of the page; the NIP only for a company. */
const BILLING_FIELDS: { name: BillingText; label: (type: Billing["type"]) => string; autoComplete: (type: Billing["type"]) => string }[] = [
  {
    name: "name",
    label: (type) => (type === "company" ? "Nazwa firmy" : "Imię i nazwisko"),
    autoComplete: (type) => (type === "company" ? "billing organization" : "billing name"),
  },
  { name: "nip", label: () => "NIP", autoComplete: () => "off" },
  { name: "street", label: () => "Ulica i numer", autoComplete: () => "billing street-address" },
  { name: "postalCode", label: () => "Kod pocztowy", autoComplete: () => "billing postal-code" },
  { name: "city", label: () => "Miejscowość", autoComplete: () => "billing address-level2" },
];
const BILLING_TYPES: { type: Billing["type"]; label: string }[] = [
  { type: "company", label: "Firma" },
  { type: "person", label: "Osoba prywatna" },
];
const BILLING_ID_PREFIX = "checkout-billing-";
const BILLING_WANTED_ID = "checkout-billing-wanted";
const BILLING_TYPE_ERROR_ID = "checkout-billing-type-error";
/** The prefix of the violations of the other details for the invoice: `billingDetails.<field>`. */
const BILLING_PATH = "billingDetails.";

const CHOOSE_PROVIDER = "Wybierz sposób płatności.";
const CHOOSE_DELIVERY = "Wybierz sposób dostawy.";
/** What the summary says instead of the cost of the delivery and of the total until a method is chosen. */
const CHOOSE_DELIVERY_SHORT = "Wybierz sposób dostawy";
const DELIVERY_ID_PREFIX = "checkout-delivery-";
const DELIVERY_ERROR_ID = "checkout-delivery-error";
const PROVIDER_ID_PREFIX = "checkout-provider-";
const PROVIDER_ERROR_ID = "checkout-provider-error";
const NO_METHODS = "Nie możemy teraz przyjąć zamówienia: brak dostępnych sposobów dostawy. Spróbuj później.";
const SUBMIT_FAILED = "Nie udało się złożyć zamówienia. Spróbuj ponownie.";
/** The message of an uncertain result: the retry sends the same request with the same key, so it never places a second order. */
const UNCERTAIN_RESULT = "Nie wiemy, czy zamówienie zostało złożone. „Spróbuj ponownie” wyśle to samo zamówienie: jeśli zostało złożone, nie złożymy go drugi raz.";
const START_OVER_WARNING =
  "„Zacznij od nowa” zaczyna nowe zamówienie: jeśli wcześniejsza próba je złożyła, będzie to drugie zamówienie. Zanim zaczniesz od nowa, sprawdź, czy w poczcie jest potwierdzenie zamówienia.";
const RATE_LIMITED = "Zbyt wiele prób złożenia zamówienia. Spróbuj ponownie za kilka minut.";
const CART_GONE = "Koszyk nie jest już dostępny.";
const ATTEMPT_PLACED =
  "Wcześniejsza próba złożyła zamówienie: potwierdzenie jest w poczcie. Zamów ponownie tylko wtedy, gdy chcesz złożyć drugie zamówienie.";
const BUYER_CHANGED_PENDING = "Od wczytania kasy zmieniło się konto. Wróć na konto, z którego zamawiałeś, i spróbuj ponownie.";
/** The first paragraph of the message of a changed cart or total; the API's `detail` is not shown. */
const CHANGED: Record<ChangeReason, string> = {
  cart_changed: "Zawartość koszyka zmieniła się od wczytania kasy. Nie złożyliśmy zamówienia.",
  total_changed: "Kwota zamówienia zmieniła się od wczytania kasy. Nie złożyliśmy zamówienia.",
};
const CHANGED_LAST = "Sprawdź podsumowanie i zamów ponownie.";
const SIGNED_IN_AS = (email: string) =>
  `Od wczytania kasy zmieniło się konto: teraz to ${email}. Nie złożyliśmy zamówienia. Zamówienie będzie zamówieniem tego konta: sprawdź dane i podsumowanie, potem zamów ponownie.`;
const SIGNED_OUT = "Od wczytania kasy nastąpiło wylogowanie. Nie złożyliśmy zamówienia. Podaj adres e-mail, sprawdź dane i podsumowanie, potem zamów ponownie.";
const FIELD_ID_PREFIX = "checkout-";
const FAILURE_ID = "checkout-failure";
const TITLE_ID = "checkout-title";
const RETRY_ID = "checkout-retry";
const LOAD_FAILED = "Nie udało się wczytać kasy";
/** What the status region says while the checkout is read. */
const LOADING = "Wczytywanie…";
/** What the status region says from the order being sent to its refusal, or to leaving the page after a success. */
const PLACING = "Składamy zamówienie…";
/** The keys that change the choice of a radio of a group: the arrows move it, Space chooses the focused one. */
const CHOICE_KEYS = new Set(["ArrowUp", "ArrowDown", "ArrowLeft", "ArrowRight", " "]);
const LOGIN_HREF = `/auth/login?returnTo=${encodeURIComponent("/checkout")}`;

const CODE_INPUT_ID = "checkout-discount-code";
const CODE_ERROR_ID = "checkout-discount-code-error";
const CODE_REMOVE_ID = "checkout-discount-remove";
const CODE_SECTION_ID = "checkout-discount-section";
const CODE_MAX_LENGTH = 64;
const CODE_BLANK = "Wpisz kod rabatowy.";
/** The limit of code checks of the API (429 of the preview of a code). */
const CODE_RATE_LIMITED = "Zbyt wiele prób sprawdzenia kodu. Spróbuj ponownie za kilka minut.";
const CODE_NOT_CHECKED = "Nie udało się sprawdzić kodu. Spróbuj ponownie.";
const CODE_NOT_REMOVED = "Nie udało się odświeżyć podsumowania. Spróbuj ponownie.";

/** What the summary of the cart says about the code asked for: applied (the code), or the text of its rejection. */
type Preview =
  | { status: "ok"; cart: CartView; appliedCode: string | null; codeError: string | null }
  | { status: "unauthorized" }
  | { status: "failed" };
type PreviewRead = Extract<Preview, { status: "ok" }>;

/** One read of the whole checkout: the summary with a code and the session, both or nothing. */
type CheckoutRead = { status: "ok"; preview: PreviewRead; session: AccountSession } | { status: "unauthorized" } | { status: "failed" };

const emptyForm: Form = { email: "", fullName: "", phone: "", street: "", postalCode: "", city: "" };
const emptyBilling: Billing = { wanted: false, type: "company", name: "", nip: "", street: "", postalCode: "", city: "" };

/** The key of one order attempt; sent again on a retry, so that a repeated request never places a second order. */
const newIdempotencyKey = () => crypto.randomUUID();

/**
 * The checkout: the summary of the cart from `/api/cart`, the contact and the address, the choice of the payment
 * provider, the choice of the delivery method among the options of the cart, and the order of the whole cart through
 * `/api/checkout`, which also starts the payment: the browser then goes to the page of the provider, or to the
 * confirmation page when the payment could not be started. Every amount comes from the API; the expected total is
 * `totalGross` of the chosen delivery option of the summary shown. A signed-in customer orders with the e-mail of the
 * account.
 *
 * `providers` is the list of the API read by the server (null when it was not available) and `pendingOrderNumber` the
 * number of the order of the `store_order_confirmation` cookie, if there is one: after a "back" from the provider the
 * cart is empty, and the page offers to pay that order.
 */
export function CheckoutPage({ providers, pendingOrderNumber }: { providers: PaymentProvider[] | null; pendingOrderNumber: string | null }) {
  const router = useRouter();
  const { customerAccounts, loaded: switchesLoaded } = useSiteSwitches();
  const [loaded, setLoaded] = useState<Loaded>({ status: "loading" });
  const [form, setForm] = useState<Form>(emptyForm);
  const [fieldErrors, setFieldErrors] = useState<Partial<Record<FieldName, string>>>({});
  const [billing, setBilling] = useState<Billing>(emptyBilling);
  const [billingErrors, setBillingErrors] = useState<Partial<Record<BillingField, string>>>({});
  const [failure, setFailure] = useState<Failure | null>(null);
  // No default: a customer chooses how to pay. The key of the order does not depend on it (the provider is not part of
  // the order, only of the payment started after it).
  const [provider, setProvider] = useState<string | null>(null);
  const [providerError, setProviderError] = useState<string | null>(null);
  // The id of the chosen delivery method, no default. The option is looked up in the summary shown: a method that is
  // no longer among its options is no choice.
  const [deliveryMethodId, setDeliveryMethodId] = useState<string | null>(null);
  // The same choice as it is now, for what a read of the summary does when its answer comes: the method is not locked
  // while a code is checked, so the render of the click may hold an older one. Set only by `chooseMethod`.
  const chosenMethod = useRef<string | null>(null);
  const [deliveryError, setDeliveryError] = useState<string | null>(null);
  // What the live region of the summary says about the delivery after the summary was read again (a code, a 409).
  const [summaryStatus, setSummaryStatus] = useState("");
  const [submitting, setSubmitting] = useState(false);
  // "Spróbuj ponownie" of the page reads the checkout again while the error stays (the button keeps the focus);
  // `loaded` says "loading" only for the first read.
  const [retrying, setRetrying] = useState(false);
  // The discount code lives in this component only (D3): a reload of the page starts without one, unless an attempt
  // whose result is uncertain carries it. `appliedCode` is the code the summary of `loaded` was priced with; `codeInput`
  // is what the customer types.
  const [codeInput, setCodeInput] = useState("");
  const [appliedCode, setAppliedCode] = useState<string | null>(null);
  const [codeError, setCodeError] = useState<string | null>(null);
  const [codeStatus, setCodeStatus] = useState("");
  const [codeBusy, setCodeBusy] = useState(false);
  // The request on its way, read by the handlers: the order or a check of the code. One at a time; while the order runs
  // nothing of the form changes. The states above render the same, but a second event may come before they do.
  const running = useRef<"order" | "code" | null>(null);
  // Where the focus goes after an answer: the message, a field, the code.
  const [attention, setAttention] = useState<{ id: string; seq: number } | null>(null);
  // The key of one logical attempt. Made on entry and kept after a 429 of the rate limit and after a 409 that leaves the
  // request as it was. A new one for a new attempt: after every change of the form or of the delivery method, after
  // `IdempotencyKeyReused`, a changed cart, total or buyer and an unavailable delivery method, when a code is applied or
  // removed or refused (the request carries another code and total), and when the customer starts again after an
  // uncertain result.
  const [idempotencyKey, setIdempotencyKey] = useState(newIdempotencyKey);
  // The attempt whose result is uncertain (a network error, 403, 5xx, an answer without the order): it may have placed
  // the order. Kept in the session storage of the tab too, so a reload shows it again. While it is left the form is
  // locked and only its retry, with the same request and key, or a start again is offered.
  const [pending, setPending] = useState<PendingOrder | null>(null);
  // Why the last retry of the uncertain attempt did not settle it: an answer the BFF or the limit gave without the key
  // being checked by the API, so the order may still have been placed.
  const [pendingNote, setPendingNote] = useState<PendingNote | null>(null);

  /** Starts a new attempt with a new key. */
  function renewKey() {
    setIdempotencyKey(newIdempotencyKey());
  }

  // The first read, an effect event so that it shows the read as `retry` does.
  const showFirstRead = useEffectEvent(showPageRead);

  useEffect(() => {
    let active = true;
    // Read here, not in the first render: the server renders no storage.
    const saved = readPendingOrder();
    // A change given on the cart page of this tab while the navigation here was on its way is sent by that page after it
    // was left: the cart is read after it, with the page loading till then (docs/features/checkout/spec.md).
    void actionsFinished()
      .then(() => readCheckout(saved?.input.discountCode ?? null))
      .then((read) => {
        if (!active) return;
        showFirstRead(read, saved);
        if (saved !== null) {
          setPending(saved);
          setIdempotencyKey(saved.key);
          moveFocusTo(FAILURE_ID);
        }
      });
    return () => {
      active = false;
    };
  }, []);

  useEffect(() => {
    if (attention) document.getElementById(attention.id)?.focus();
  }, [attention]);

  function moveFocusTo(id: string) {
    setAttention((current) => ({ id, seq: (current?.seq ?? 0) + 1 }));
  }

  /**
   * Shows a read of the whole page: the first one, or one of „Spróbuj ponownie” of its error. With an uncertain attempt
   * the form shows its request; otherwise it keeps what was typed (an empty form gets the name of the account) and the
   * chosen delivery method while the summary offers it, or the only one.
   */
  function showPageRead(read: CheckoutRead, attempt: PendingOrder | null) {
    if (read.status !== "ok") {
      setLoaded({ status: read.status === "unauthorized" ? "unauthorized" : "error" });
      if (read.status === "unauthorized") announceSession(null);
      return;
    }
    const { preview, session } = read;
    setLoaded({ status: "ready", cart: preview.cart, session });
    announceSession(session);
    setAppliedCode(preview.appliedCode);
    setCodeError(preview.codeError);
    if (attempt !== null) {
      showAttempt(attempt);
      return;
    }
    setForm((current) => (current === emptyForm ? prefilled(session) : current));
    const chosen = chosenMethod.current;
    chooseMethod(offers(preview.cart, chosen) ? chosen : onlyMethod(preview.cart));
  }

  /** Puts the request of the attempt in the form: what the customer sent. */
  function showAttempt({ input }: PendingOrder) {
    const { email = "", fullName, phone, street, postalCode, city } = input;
    setForm({ email, fullName, phone, street, postalCode, city });
    setBilling(billingOf(input.billingDetails));
    setProvider(input.provider);
    setCodeInput(input.discountCode ?? "");
    chooseMethod(input.deliveryMethodId);
  }

  async function retry() {
    if (retrying) return;
    setRetrying(true);
    const read = await readCheckout(pending === null ? appliedCode : (pending.input.discountCode ?? null));
    setRetrying(false);
    showPageRead(read, pending);
    moveFocusTo(read.status === "failed" ? RETRY_ID : TITLE_ID);
  }

  /**
   * Shows the summary read again. The chosen delivery method stays only while the new summary offers it (a method that
   * is gone is not chosen again when it comes back), and a changed delivery is announced in the live region. The method
   * of the announcement is the one chosen when the answer comes (`chosenMethod`), the one the summary and the next order
   * have.
   */
  function showCart(next: CartView, session: AccountSession) {
    const chosen = chosenMethod.current;
    if (loaded.status === "ready") setSummaryStatus(deliveryAnnouncement(loaded.cart, next, chosen));
    setLoaded({ status: "ready", cart: next, session });
    chooseMethod(offers(next, chosen) ? chosen : null);
  }

  /** Chooses the delivery method (none: `null`); the only place that changes the choice. */
  function chooseMethod(methodId: string | null) {
    chosenMethod.current = methodId;
    setDeliveryMethodId(methodId);
  }

  /** Whether nothing of the form may change: the order is on its way, or an attempt whose result is uncertain is left. */
  function formLocked() {
    return running.current === "order" || pending !== null;
  }

  function change(name: FieldName, value: string) {
    if (formLocked()) return;
    setForm((current) => ({ ...current, [name]: value }));
    setFieldErrors((current) => ({ ...current, [name]: undefined }));
    renewKey();
  }

  /** Changes the other details for the invoice: whether they are wanted, the type or a text. A new attempt. */
  function changeBilling(patch: Partial<Billing>) {
    if (formLocked()) return;
    setBilling((current) => ({ ...current, ...patch }));
    // A change of the type or of the choice makes the errors of the other fields moot; a text clears its own.
    setBillingErrors((current) => {
      const cleared = { ...current };
      for (const key of Object.keys(patch) as (keyof Billing)[]) {
        if (key === "wanted" || key === "type") return {};
        delete cleared[key];
      }
      return cleared;
    });
    renewKey();
  }

  /** Shows a summary read again and what the API says of its code. */
  function showPreview(preview: PreviewRead, session: AccountSession) {
    showCart(preview.cart, session);
    setAppliedCode(preview.appliedCode);
    setCodeError(preview.codeError);
    // A code that came off the order other than by „Usuń kod” must not stay announced as applied; the message at the
    // field (role="alert") tells why. A read that failed shows nothing and leaves the announcement: the code is still on.
    if (preview.appliedCode === null && appliedCode !== null) setCodeStatus("");
    announceCartChange(preview.cart.totals.itemCount);
  }

  /** Reads the summary again with `code` and shows what the API says of it; answers how the read ended. */
  async function reloadPreview(code: string | null, session: AccountSession): Promise<Preview["status"]> {
    const preview = await loadPreview(code);
    if (preview.status === "unauthorized") {
      showExpired();
      return "unauthorized";
    }
    if (preview.status === "failed") return "failed";
    showPreview(preview, session);
    return "ok";
  }

  /**
   * Shows the expired session: a 401 of the store means it ended the session (the cookie is gone), so the header is
   * told that nobody is signed in, as the message says.
   */
  function showExpired() {
    setFailure({ kind: "unauthorized" });
    announceSession(null);
  }

  /** Ends the lock of the form taken for an order. */
  function unlockOrder() {
    running.current = null;
    setSubmitting(false);
  }

  async function applyCode(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (loaded.status !== "ready" || running.current !== null || pending !== null) return;
    const code = codeInput.trim();
    if (code === "") {
      setCodeError(CODE_BLANK);
      moveFocusTo(CODE_INPUT_ID);
      return;
    }
    running.current = "code";
    setCodeBusy(true);
    setCodeError(null);
    const preview = await loadPreview(code);
    running.current = null;
    setCodeBusy(false);
    let target = CODE_INPUT_ID;
    if (preview.status === "ok") {
      showCart(preview.cart, loaded.session);
      setAppliedCode(preview.appliedCode);
      setCodeError(preview.codeError);
      if (preview.appliedCode !== null) {
        // The request now carries a code and another total; a rejected code leaves it as it was.
        renewKey();
        setCodeStatus(`Zastosowano kod ${preview.cart.discount?.code ?? preview.appliedCode}.`);
        target = CODE_REMOVE_ID;
      }
    } else if (preview.status === "unauthorized") {
      showExpired();
      target = FAILURE_ID;
    } else {
      setCodeError(CODE_NOT_CHECKED);
    }
    if (focusInCode()) moveFocusTo(target);
  }

  async function removeCode() {
    if (loaded.status !== "ready" || running.current !== null || pending !== null) return;
    running.current = "code";
    setCodeBusy(true);
    setCodeError(null);
    const preview = await loadPreview(null);
    running.current = null;
    setCodeBusy(false);
    let target = CODE_REMOVE_ID;
    if (preview.status === "ok") {
      showCart(preview.cart, loaded.session);
      setAppliedCode(null);
      setCodeInput("");
      setCodeStatus("Usunięto kod rabatowy.");
      renewKey();
      target = CODE_INPUT_ID;
    } else if (preview.status === "unauthorized") {
      showExpired();
      target = FAILURE_ID;
    } else {
      setCodeError(CODE_NOT_REMOVED);
    }
    if (focusInCode()) moveFocusTo(target);
  }

  function chooseDelivery(methodId: string) {
    if (formLocked()) return;
    chooseMethod(methodId);
    setDeliveryError(null);
    renewKey();
  }

  function chooseProvider(code: string) {
    if (formLocked()) return;
    setProvider(code);
    setProviderError(null);
  }

  function typeCode(value: string) {
    if (formLocked()) return;
    setCodeInput(value);
    setCodeError(null);
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (loaded.status !== "ready" || running.current !== null || pending !== null || providers === null || providers.length === 0) return;
    if (offersNoMethods(loaded.cart)) return;
    const delivery = chosenOption(loaded.cart, deliveryMethodId);
    // Both missing choices are told at once; the focus goes to the first group with a message.
    if (delivery === null || provider === null) {
      if (delivery === null) setDeliveryError(CHOOSE_DELIVERY);
      if (provider === null) setProviderError(CHOOSE_PROVIDER);
      const first = loaded.cart.delivery?.options[0];
      if (delivery !== null) moveFocusTo(`${PROVIDER_ID_PREFIX}${providers[0].code}`);
      else moveFocusTo(first === undefined ? DELIVERY_ERROR_ID : `${DELIVERY_ID_PREFIX}${first.methodId}`);
      return;
    }
    running.current = "order";
    setSubmitting(true);
    setProviderError(null);
    setFailure(null);
    setFieldErrors({});
    setBillingErrors({});
    const { email, ...contact } = form;
    const billingDetails = billingInput(billing);
    const input: PlaceOrderInput = {
      ...(loaded.session === null ? { email } : {}),
      ...contact,
      expectedTotalGross: delivery.totalGross,
      deliveryMethodId: delivery.methodId,
      // The lines of the summary shown, only compared by the API with the cart.
      expectedLines: loaded.cart.lines.map((line) => ({ variantId: line.variantId, quantity: line.quantity })),
      provider,
      ...(appliedCode === null ? {} : { discountCode: appliedCode }),
      ...(billingDetails === null ? {} : { billingDetails }),
      // The buyer of the render the click came from: the one on the screen, from the last read of the session.
      buyer: loaded.session === null ? GUEST_BUYER : loaded.session.buyer,
    };
    // The key of this request: the one of the render the click came from, which nothing changes while the form is locked.
    const attempt = { key: idempotencyKey, input };
    const result = await placeOrder(attempt.input, attempt.key);
    if (result.status === "ok") {
      leave(result);
      return;
    }
    if (result.status === "failed") {
      // The order may have been placed (the answer was lost): the attempt is kept for its retry with the same key.
      savePendingOrder(attempt);
      setPending(attempt);
      unlockOrder();
      moveFocusTo(FAILURE_ID);
      return;
    }
    const target = await showFailure(result, loaded.session, loaded.cart, delivery.methodId);
    unlockOrder();
    moveFocusTo(target);
  }

  /**
   * Sends the attempt whose result is uncertain again, the same request with the same key: the API answers the order
   * it placed, or places it now. Only an answer that proves the order exists settles the attempt: the order itself, or
   * 409 `IdempotencyKeyReused` (an order with this key was sent with another request). Any other answer may come from
   * the BFF or the limit, which never checked the key, so the attempt stays with that answer next to it.
   */
  async function retryPending() {
    if (pending === null || running.current !== null) return;
    running.current = "order";
    setSubmitting(true);
    setPendingNote(null);
    const result = await placeOrder(pending.input, pending.key);
    const placed = result.status === "ok" || (result.status === "conflict" && result.reason === "key_reused");
    if (!placed) {
      if (result.status === "unauthorized") announceSession(null);
      setPendingNote(noteOf(result));
      unlockOrder();
      moveFocusTo(FAILURE_ID);
      return;
    }
    clearPendingOrder();
    setPending(null);
    // The form keeps the request even when the page could not be read (it then had none).
    showAttempt(pending);
    if (result.status === "ok") {
      leave(result);
      return;
    }
    renewKey();
    setFailure({ kind: "message", text: ATTEMPT_PLACED });
    unlockOrder();
    moveFocusTo(FAILURE_ID);
  }

  /** Starts again knowingly: forgets the attempt whose result is uncertain and unlocks the form with a new key. */
  function startOver() {
    if (pending === null || running.current !== null) return;
    clearPendingOrder();
    setPending(null);
    setPendingNote(null);
    renewKey();
    moveFocusTo(TITLE_ID);
  }

  /** Goes on after a placed order; the form stays locked, as the page of the provider, or the confirmation, is on its way. */
  function leave(result: Extract<PlaceOrderResult, { status: "ok" }>) {
    announceCartChange(0);
    if (result.redirectUrl === null) {
      router.push("/checkout/confirmation");
    } else {
      navigateTo(result.redirectUrl);
    }
  }

  /**
   * Shows why the order was not placed; answers the id of the element that gets the focus. `shown` is the summary the
   * order was sent with (none when the page has none) and `chosenId` its delivery method.
   */
  async function showFailure(
    result: Exclude<PlaceOrderResult, { status: "ok" | "failed" }>,
    session: AccountSession,
    shown: CartView | null,
    chosenId: string,
  ): Promise<string> {
    switch (result.status) {
      case "invalid": {
        const errors: Partial<Record<FieldName, string>> = {};
        const billingFieldErrors: Partial<Record<BillingField, string>> = {};
        const others: string[] = [];
        let providerMessage: string | null = null;
        for (const violation of result.violations) {
          if (violation.propertyPath === "provider") {
            providerMessage ??= violation.title;
            continue;
          }
          const billingField = billingFieldOf(violation.propertyPath, billing);
          if (billingField !== null) {
            billingFieldErrors[billingField] ??= violation.title;
            continue;
          }
          const name = FIELDS.find((candidate) => candidate.name === violation.propertyPath)?.name;
          if (name && (name !== "email" || session === null)) errors[name] ??= violation.title;
          else others.push(violation.title);
        }
        setFieldErrors(errors);
        setBillingErrors(billingFieldErrors);
        setProviderError(providerMessage);
        const hasBillingErrors = Object.keys(billingFieldErrors).length > 0;
        if (others.length > 0 || (Object.keys(errors).length === 0 && !hasBillingErrors && providerMessage === null)) {
          setFailure({ kind: "message", text: others.length > 0 ? others.join(" ") : result.detail || SUBMIT_FAILED });
        }
        const first = FIELDS.find((candidate) => errors[candidate.name]);
        if (first) return `${FIELD_ID_PREFIX}${first.name}`;
        const firstBilling = billingFocusOrder(billing).find((field) => billingFieldErrors[field]);
        if (firstBilling) return billingFieldId(firstBilling, billing.type);
        return providerMessage !== null && providers?.length ? `${PROVIDER_ID_PREFIX}${providers[0].code}` : FAILURE_ID;
      }
      case "conflict": {
        // Told by the type of the problem only. Nothing is ordered again by itself.
        const detail = result.detail || SUBMIT_FAILED;
        if (result.reason === "discount_code_rejected") {
          // The code does not work any more. It comes off, the summary is read without it, and nothing is ordered:
          // the customer sees the new total and clicks again. When the summary cannot be read, the screen stays as it
          // was (the code applied, with its line and total) and the customer can take the code off by hand.
          renewKey();
          const read = await reloadPreview(null, session);
          if (read === "unauthorized") return FAILURE_ID;
          if (read === "ok") {
            setCodeError(detail);
            return CODE_INPUT_ID;
          }
          setCodeError(`${detail} ${CODE_NOT_REMOVED}`);
          return CODE_REMOVE_ID;
        }
        if (result.reason === "too_many_unpaid_orders") {
          // Nothing was placed and the cart is fine: the customer tries again later with the same request.
          setFailure({ kind: "conflict", detail, offersCart: false });
          return FAILURE_ID;
        }
        if (result.reason === "key_reused") {
          // The key belongs to another request: the form is fine, the next click is a new attempt.
          renewKey();
          setFailure({ kind: "conflict", detail, offersCart: false });
          return FAILURE_ID;
        }
        if (result.reason === "cart_changed" || result.reason === "total_changed" || result.reason === "buyer_changed") {
          // This request placed nothing, and the next one carries other lines, another total or another buyer. The form
          // stays locked while the summary and the session are read; then the message tells what changed, with what was
          // read (#852, Z4). A read that fails leaves the error of the page with its „Spróbuj ponownie”.
          renewKey();
          const read = await readCheckout(appliedCode);
          if (read.status === "unauthorized") {
            showExpired();
            return FAILURE_ID;
          }
          if (read.status === "failed") {
            setLoaded({ status: "error" });
            return RETRY_ID;
          }
          showPreview(read.preview, read.session);
          // The header shows the buyer the checkout shows now, without a read of its own.
          announceSession(read.session);
          setFailure(
            result.reason === "buyer_changed"
              ? { kind: "buyer", email: read.session?.email ?? null }
              : { kind: "changed", reason: result.reason, changes: shown === null ? [] : cartChanges(shown, read.preview.cart, chosenId) },
          );
          return FAILURE_ID;
        }
        // Nothing was placed; the summary below has the methods available now (a method that is gone is no longer
        // chosen), so the next click is a new request.
        const fixedInTheCheckout = result.reason === "delivery_method_unavailable";
        if (fixedInTheCheckout) {
          renewKey();
        }
        setFailure({ kind: "conflict", detail, offersCart: !fixedInTheCheckout });
        // The cart as the API sees it now, with the same code; an empty or unorderable one replaces the form.
        await reloadPreview(appliedCode, session);
        return FAILURE_ID;
      }
      case "not_found":
        // The only 404 of the checkout: the guest cart is gone (unknown, expired or merged).
        setFailure({ kind: "not_found" });
        return FAILURE_ID;
      case "unauthorized":
        showExpired();
        return FAILURE_ID;
      case "rate_limited":
        // Nothing was placed: the form stays, and so does the key for the retry in a few minutes.
        setFailure({ kind: "message", text: RATE_LIMITED });
        return FAILURE_ID;
    }
  }

  // The message that replaces the form has its own link to the cart, so a conflict does not add a second one.
  const showsForm = loaded.status === "ready" && loaded.cart.lines.length > 0 && !loaded.cart.hasExcludedLines;
  // The one status region of the screen says what the screen is doing; it is there in every state and only its text
  // changes, so that a screen reader announces the text each time it is set.
  const operation = loaded.status === "loading" || retrying ? LOADING : submitting ? PLACING : "";
  const locked = submitting || pending !== null;

  return (
    <ScreenMain>
      <ScreenTitle id={TITLE_ID} tabIndex={-1}>
        Kasa
      </ScreenTitle>
      {/* An empty region takes no room: the negative margin cancels the gap above it. */}
      <p role="status" data-testid="checkout-status" className="text-muted-foreground empty:-mt-6">
        {operation}
      </p>
      {loaded.status === "unauthorized" ? (
        <Alert variant="destructive">
          <AlertDescription>
            <SessionExpired returnTo="/checkout" />
          </AlertDescription>
        </Alert>
      ) : null}
      {loaded.status === "error" ? (
        <div className="flex flex-col items-start gap-3">
          {retrying ? null : (
            <Alert variant="destructive">
              <AlertDescription>{LOAD_FAILED}</AlertDescription>
            </Alert>
          )}
          {/* A running read blocks with `aria-disabled`, not `disabled`: a disabled button loses the keyboard focus. */}
          <Button
            id={RETRY_ID}
            type="button"
            variant="outline"
            aria-disabled={retrying ? true : undefined}
            className={retrying ? "opacity-50" : undefined}
            onClick={() => void retry()}
          >
            Spróbuj ponownie
          </Button>
        </div>
      ) : null}
      {pending !== null ? (
        <PendingOrderMessage busy={submitting} note={pendingNote} onRetry={() => void retryPending()} onStartOver={startOver} />
      ) : failure !== null ? (
        <FailureMessage failure={failure} cartLinkShown={showsForm} />
      ) : null}
      {loaded.status === "ready" ? (
        <CheckoutContent
          cart={loaded.cart}
          session={loaded.session}
          form={form}
          fieldErrors={fieldErrors}
          billing={billing}
          billingErrors={billingErrors}
          onBillingChange={changeBilling}
          providers={providers}
          provider={provider}
          providerError={providerError}
          deliveryMethodId={deliveryMethodId}
          deliveryError={deliveryError}
          summaryStatus={summaryStatus}
          offersLogin={switchesLoaded && customerAccounts}
          onDeliveryChange={chooseDelivery}
          pendingOrderNumber={pendingOrderNumber}
          locked={locked}
          code={{ input: codeInput, applied: appliedCode !== null, error: codeError, status: codeStatus, busy: codeBusy }}
          onCodeInput={typeCode}
          onApplyCode={(event) => void applyCode(event)}
          onRemoveCode={() => void removeCode()}
          onChange={change}
          onProviderChange={chooseProvider}
          onSubmit={(event) => void submit(event)}
        />
      ) : null}
    </ScreenMain>
  );
}

/**
 * The summary with the preview of `code` (none: the plain summary). A code the API refuses outright (400) leaves the
 * plain summary and the API's text for the field, a 429 of the limit of code checks the plain summary and the text of
 * the limit; a rejected one gives the summary without a discount and its `detail`.
 * Nothing is computed here: whether a code applies, and what it takes off, is the API's.
 */
async function loadPreview(code: string | null): Promise<Preview> {
  const result = await loadCart(...(code === null ? [] : [code]));
  if (result.status === "unauthorized") return { status: "unauthorized" };
  if (result.status === "invalid" || result.status === "rate_limited") {
    const plain = await loadCart();
    if (plain.status === "unauthorized") return { status: "unauthorized" };
    const codeError = result.status === "rate_limited" ? CODE_RATE_LIMITED : (result.detail ?? CODE_NOT_CHECKED);
    return plain.status === "ok" ? { status: "ok", cart: plain.data, appliedCode: null, codeError } : { status: "failed" };
  }
  if (result.status !== "ok") return { status: "failed" };
  if (code === null) return { status: "ok", cart: result.data, appliedCode: null, codeError: null };
  const discount = result.data.discount;
  if (discount?.status === "applied") return { status: "ok", cart: result.data, appliedCode: code, codeError: null };
  return { status: "ok", cart: result.data, appliedCode: null, codeError: discount?.status === "rejected" ? discount.detail : CODE_BLANK };
}

/**
 * Whether the answer of a code check may move the focus: it is still in the code, or it was lost. The other fields stay
 * editable during the check, so a customer who moved to one keeps typing there.
 */
function focusInCode(): boolean {
  const focused = document.activeElement;
  return focused === null || focused === document.body || document.getElementById(CODE_SECTION_ID)?.contains(focused) === true;
}

/** The look of a field or a button blocked with `aria-disabled`: `disabled` would drop the keyboard focus. */
const BLOCKED_FIELD = "aria-disabled:cursor-not-allowed aria-disabled:border-border aria-disabled:bg-muted aria-disabled:text-muted-foreground";
const BLOCKED_BUTTON = "aria-disabled:cursor-not-allowed aria-disabled:opacity-50";
const BLOCKED_CHOICE = "cursor-not-allowed text-muted-foreground";

/**
 * What a radio of a choice gets while the form is locked: `aria-disabled`, not `disabled` (which drops the focus), and
 * no change of the choice by a click, a tap, the arrows or Space. A cancelled click leaves the browser's choice as it
 * was; the handler of the change ignores it too.
 */
function blockedRadio(locked: boolean) {
  if (!locked) return {};
  return {
    "aria-disabled": true,
    onClick: (event: MouseEvent<HTMLInputElement>) => event.preventDefault(),
    onKeyDown: (event: KeyboardEvent<HTMLInputElement>) => {
      if (CHOICE_KEYS.has(event.key)) event.preventDefault();
    },
  } as const;
}

type DeliveryOption = NonNullable<CartView["delivery"]>["options"][number];

/** The option of the chosen method in the summary shown; none without a choice or when the method is not offered. */
function chosenOption(cart: CartView, methodId: string | null): DeliveryOption | null {
  return cart.delivery?.options.find((option) => option.methodId === methodId) ?? null;
}

/** The id of the method when the cart offers exactly one: the only one that is chosen for the customer. */
function onlyMethod(cart: CartView): string | null {
  return cart.delivery?.options.length === 1 ? cart.delivery.options[0].methodId : null;
}

/** Whether the summary offers the method `methodId`. */
function offers(cart: CartView, methodId: string | null): boolean {
  return cart.delivery?.options.some((option) => option.methodId === methodId) ?? false;
}

/** A cart to buy that has no delivery method to choose: none is active, or the API is the one from before the delivery. */
function offersNoMethods(cart: CartView): boolean {
  return cart.delivery === undefined || (cart.delivery !== null && cart.delivery.options.length === 0);
}

/**
 * What the live region says when the summary was read again: a delivery that stopped being free (with what is missing
 * to it) or became free, and a changed amount missing to free delivery. Only the chosen method is told about when one
 * is chosen and still offered, else every method. The amounts are the API's.
 */
function deliveryAnnouncement(before: CartView, after: CartView, chosenId: string | null): string {
  const options = after.delivery?.options ?? [];
  const relevant = options.some((option) => option.methodId === chosenId) ? options.filter((option) => option.methodId === chosenId) : options;
  const currency = after.totals.currency;
  const sentences: string[] = [];
  for (const option of relevant) {
    const was = before.delivery?.options.find((candidate) => candidate.methodId === option.methodId);
    if (was === undefined) continue;
    const missing = option.missingToFreeGross === null ? "" : ` Do darmowej dostawy brakuje ${formatPrice(option.missingToFreeGross, currency)}.`;
    if (was.costGross === 0 && option.costGross > 0) {
      sentences.push(`Dostawa „${option.name}” nie jest już darmowa, kosztuje ${formatPrice(option.costGross, currency)}.${missing}`);
    } else if (was.costGross > 0 && option.costGross === 0) {
      sentences.push(`Dostawa „${option.name}” jest teraz darmowa.`);
    } else if (option.costGross > 0 && was.missingToFreeGross !== option.missingToFreeGross && option.missingToFreeGross !== null) {
      sentences.push(`Dostawa „${option.name}”:${missing}`);
    }
  }
  return sentences.join(" ");
}

/** Reads the summary with `code` and the session together; a 401 of the summary first, then any failure. */
async function readCheckout(code: string | null): Promise<CheckoutRead> {
  const [preview, session] = await Promise.all([loadPreview(code), loadAccountSession()]);
  if (preview.status === "unauthorized") return { status: "unauthorized" };
  if (preview.status === "failed" || session.status !== "ok") return { status: "failed" };
  return { status: "ok", preview, session: session.session };
}

/** A customer's name comes from the account; an account without a name has its e-mail as the name, which is not one. */
function prefilled(session: AccountSession): Form {
  return session === null || session.name === session.email ? emptyForm : { ...emptyForm, fullName: session.name };
}

/** A text, or the expired session with its link to sign in again. */
type PendingNote = string | "unauthorized";

/** Why a retry that did not settle the uncertain attempt failed; nothing for one more uncertain result. */
function noteOf(result: Exclude<PlaceOrderResult, { status: "ok" }>): PendingNote | null {
  switch (result.status) {
    case "failed":
      return null;
    case "unauthorized":
      return "unauthorized";
    case "rate_limited":
      return RATE_LIMITED;
    case "not_found":
      return CART_GONE;
    case "conflict":
      return result.reason === "buyer_changed" ? BUYER_CHANGED_PENDING : result.detail || SUBMIT_FAILED;
    case "invalid":
      return [result.detail, ...result.violations.map((violation) => violation.title)].filter(Boolean).join(" ") || SUBMIT_FAILED;
  }
}

/**
 * The message of an attempt whose result is uncertain, in place of every other message: the retry of the same request
 * with the same key, and the start again, which may place a second order. Its buttons are blocked with `aria-disabled`
 * while the retry is on its way.
 */
function PendingOrderMessage({
  busy,
  note,
  onRetry,
  onStartOver,
}: {
  busy: boolean;
  note: PendingNote | null;
  onRetry: () => void;
  onStartOver: () => void;
}) {
  const blocked = busy ? true : undefined;
  return (
    <Alert id={FAILURE_ID} variant="destructive" tabIndex={-1}>
      <AlertDescription className="wrap-anywhere">
        {note === null ? null : <p>{note === "unauthorized" ? <SessionExpired returnTo="/checkout" /> : note}</p>}
        <p>{UNCERTAIN_RESULT}</p>
        <p>{START_OVER_WARNING}</p>
        <div className="mt-2 flex flex-wrap gap-2">
          <Button type="button" className={BLOCKED_BUTTON} aria-disabled={blocked} onClick={onRetry}>
            Spróbuj ponownie
          </Button>
          <Button type="button" variant="outline" className={BLOCKED_BUTTON} aria-disabled={blocked} onClick={onStartOver}>
            Zacznij od nowa
          </Button>
        </div>
      </AlertDescription>
    </Alert>
  );
}

function FailureMessage({ failure, cartLinkShown }: { failure: Failure; cartLinkShown: boolean }) {
  return (
    <Alert id={FAILURE_ID} variant="destructive" tabIndex={-1}>
      {/* Texts of the data (an address, a product, a variant, a delivery method) can be one word longer than the screen:
          `wrap-anywhere` (not `break-words`) also lets the grid of the alert shrink to a narrow screen, as it counts in
          the width the text needs at least. */}
      <AlertDescription className="wrap-anywhere">
        {failure.kind === "unauthorized" ? (
          <p>
            <SessionExpired returnTo="/checkout" />
          </p>
        ) : failure.kind === "message" ? (
          <p>{failure.text}</p>
        ) : failure.kind === "buyer" ? (
          <p>{failure.email === null ? SIGNED_OUT : SIGNED_IN_AS(failure.email)}</p>
        ) : failure.kind === "changed" ? (
          <>
            <p>{CHANGED[failure.reason]}</p>
            {failure.changes.length > 0 ? (
              <ul className="list-disc pl-5 not-last:mb-4">
                {/* Two lines without a known product can say the same: the position is the key. */}
                {failure.changes.map((change, index) => (
                  <li key={index}>{change}</li>
                ))}
              </ul>
            ) : null}
            {/* Without the form the message of the summary has its own link to the cart: no second one. */}
            {cartLinkShown ? (
              <p>
                {CHANGED_LAST} <Link href="/cart">Przejdź do koszyka</Link>
              </p>
            ) : null}
          </>
        ) : (
          <>
            <p>{failure.kind === "conflict" ? failure.detail : CART_GONE}</p>
            {failure.kind === "not_found" ? (
              <p>
                <Link href="/">Wróć do sklepu</Link>
              </p>
            ) : failure.offersCart && cartLinkShown ? (
              <p>
                <Link href="/cart">Wróć do koszyka</Link>
              </p>
            ) : null}
          </>
        )}
      </AlertDescription>
    </Alert>
  );
}

function CheckoutContent({
  cart,
  session,
  form,
  fieldErrors,
  billing,
  billingErrors,
  onBillingChange,
  providers,
  provider,
  providerError,
  deliveryMethodId,
  deliveryError,
  summaryStatus,
  offersLogin,
  onDeliveryChange,
  pendingOrderNumber,
  locked,
  code,
  onCodeInput,
  onApplyCode,
  onRemoveCode,
  onChange,
  onProviderChange,
  onSubmit,
}: {
  cart: CartView;
  session: AccountSession;
  form: Form;
  fieldErrors: Partial<Record<FieldName, string>>;
  billing: Billing;
  billingErrors: Partial<Record<BillingField, string>>;
  onBillingChange: (patch: Partial<Billing>) => void;
  providers: PaymentProvider[] | null;
  provider: string | null;
  providerError: string | null;
  deliveryMethodId: string | null;
  deliveryError: string | null;
  summaryStatus: string;
  /** Whether a guest is offered the login: the switches are read and the accounts are on. */
  offersLogin: boolean;
  onDeliveryChange: (methodId: string) => void;
  pendingOrderNumber: string | null;
  /** Nothing of the form changes: the order is on its way, or an attempt whose result is uncertain is left. */
  locked: boolean;
  code: CodeState;
  onCodeInput: (value: string) => void;
  onApplyCode: (event: FormEvent<HTMLFormElement>) => void;
  onRemoveCode: () => void;
  onChange: (name: FieldName, value: string) => void;
  onProviderChange: (code: string) => void;
  onSubmit: (event: FormEvent<HTMLFormElement>) => void;
}) {
  if (cart.lines.length === 0 || cart.hasExcludedLines) {
    return (
      <div className="flex flex-col items-start gap-1">
        <p className="text-lg">
          {cart.lines.length === 0
            ? "Twój koszyk jest pusty."
            : "Część pozycji w koszyku nie może zostać kupiona. Usuń albo popraw oznaczone pozycje."}
        </p>
        <Button asChild variant="link" className="px-0 underline">
          <Link href="/cart">Przejdź do koszyka</Link>
        </Button>
        {cart.lines.length === 0 && pendingOrderNumber !== null ? (
          <Button asChild variant="link" className="px-0 underline">
            <Link href="/checkout/confirmation">Opłać zamówienie {pendingOrderNumber}</Link>
          </Button>
        ) : null}
      </div>
    );
  }

  return (
    <>
      <OrderSummary cart={cart} delivery={chosenOption(cart, deliveryMethodId)} status={summaryStatus} />
      <DiscountCode
        state={code}
        locked={locked}
        onInput={onCodeInput}
        onApply={onApplyCode}
        onRemove={onRemoveCode}
      />
      <form noValidate onSubmit={onSubmit} className="flex flex-col gap-5">
        {session === null ? (
          offersLogin ? (
            <p className="text-sm text-muted-foreground">
              Masz konto?{" "}
              <a href={LOGIN_HREF} className="text-link underline underline-offset-4">
                Zaloguj się
              </a>
            </p>
          ) : null
        ) : (
          <p className="text-sm wrap-anywhere">
            Potwierdzenie wyślemy na adres <span data-testid="account-email">{session.email}</span>
          </p>
        )}
        <p data-testid="checkout-privacy-notice" className="text-sm text-muted-foreground">
          To demo: nie podawaj prawdziwych danych.{" "}
          {/* A new tab, so what was typed into the form stays here. */}
          <a href="/polityka-prywatnosci" target="_blank" rel="noopener noreferrer" className="text-link underline underline-offset-4">
            Polityka prywatności<span className="sr-only"> (otwiera się w nowej karcie)</span>
          </a>
        </p>
        {FIELDS.filter((field) => field.name !== "email" || session === null).map((field) => (
          <FormField
            key={field.name}
            {...field}
            value={form[field.name]}
            error={fieldErrors[field.name]}
            locked={locked}
            onChange={onChange}
          />
        ))}
        <BillingDetails billing={billing} errors={billingErrors} locked={locked} onChange={onBillingChange} />
        {offersNoMethods(cart) ? (
          <Alert role="status">
            <AlertDescription>{NO_METHODS}</AlertDescription>
          </Alert>
        ) : cart.delivery ? (
          <DeliveryChoice
            options={cart.delivery.options}
            value={chosenOption(cart, deliveryMethodId)?.methodId ?? null}
            error={deliveryError}
            currency={cart.totals.currency}
            locked={locked}
            onChange={onDeliveryChange}
          />
        ) : null}
        {providers === null || providers.length === 0 ? (
          <Alert role="status">
            <AlertDescription>Płatności są chwilowo niedostępne. Spróbuj za chwilę.</AlertDescription>
          </Alert>
        ) : (
          <>
            <ProviderChoice
              providers={providers}
              value={provider}
              error={providerError}
              locked={locked}
              onChange={onProviderChange}
            />
            {/* A running request blocks with `aria-disabled`, not `disabled`: a disabled button loses the keyboard focus.
                No delivery method to choose is a lasting state, not a request, and keeps `disabled`. */}
            <Button
              type="submit"
              className={cn("self-end", BLOCKED_BUTTON)}
              disabled={offersNoMethods(cart)}
              aria-disabled={locked || code.busy ? true : undefined}
            >
              Zamawiam z obowiązkiem zapłaty
            </Button>
          </>
        )}
      </form>
    </>
  );
}

function ProviderChoice({
  providers,
  value,
  error,
  locked,
  onChange,
}: {
  providers: PaymentProvider[];
  value: string | null;
  error: string | null;
  /** While the form is locked the choice does not change. */
  locked: boolean;
  onChange: (code: string) => void;
}) {
  return (
    <div
      role="radiogroup"
      aria-labelledby="checkout-provider-label"
      aria-required="true"
      aria-invalid={error ? true : undefined}
      aria-describedby={error ? PROVIDER_ERROR_ID : undefined}
      className="flex flex-col gap-1"
    >
      <span id="checkout-provider-label" className="mb-1 text-ui font-semibold">
        Sposób płatności
      </span>
      {providers.map(({ code, name }) => (
        <Label key={code} htmlFor={`${PROVIDER_ID_PREFIX}${code}`} className={cn("min-h-11 gap-3 text-ui font-normal", locked && BLOCKED_CHOICE)}>
          <input
            id={`${PROVIDER_ID_PREFIX}${code}`}
            type="radio"
            name="provider"
            value={code}
            checked={value === code}
            onChange={() => onChange(code)}
            {...blockedRadio(locked)}
            className="size-5 accent-foreground"
          />
          {name}
        </Label>
      ))}
      {error ? (
        <p id={PROVIDER_ERROR_ID} className="text-sm text-destructive">
          {error}
        </p>
      ) : null}
    </div>
  );
}

/**
 * The delivery methods of the cart as the API priced them, in a required group with no default: the name, the
 * description, the cost or „Darmowa”, and what is missing to free delivery (never with „Darmowa”, the API says so).
 */
function DeliveryChoice({
  options,
  value,
  error,
  currency,
  locked,
  onChange,
}: {
  options: DeliveryOption[];
  value: string | null;
  error: string | null;
  currency: string;
  /** While the form is locked the choice does not change. */
  locked: boolean;
  onChange: (methodId: string) => void;
}) {
  return (
    <fieldset
      aria-invalid={error ? true : undefined}
      aria-describedby={error ? DELIVERY_ERROR_ID : undefined}
      className="flex min-w-0 flex-col gap-1"
    >
      <legend className="mb-1 text-ui font-semibold">Sposób dostawy</legend>
      {options.map((option) => (
        <Label
          key={option.methodId}
          htmlFor={`${DELIVERY_ID_PREFIX}${option.methodId}`}
          className={cn("min-h-11 items-start gap-3 py-1 text-ui font-normal", locked && BLOCKED_CHOICE)}
        >
          <input
            id={`${DELIVERY_ID_PREFIX}${option.methodId}`}
            type="radio"
            name="deliveryMethod"
            required
            value={option.methodId}
            checked={value === option.methodId}
            onChange={() => onChange(option.methodId)}
            {...blockedRadio(locked)}
            className="mt-0.5 size-5 shrink-0 accent-foreground"
          />
          <span className="flex min-w-0 flex-1 flex-col gap-0.5">
            <span className="flex flex-wrap justify-between gap-x-4">
              <span className="font-semibold wrap-anywhere">{option.name}</span>
              <span>{option.costGross === 0 ? "Darmowa" : formatPrice(option.costGross, currency)}</span>
            </span>
            {option.description ? <span className="text-sm text-muted-foreground wrap-anywhere">{option.description}</span> : null}
            {option.costGross !== 0 && option.missingToFreeGross !== null ? (
              <span className="text-sm text-muted-foreground">Do darmowej dostawy brakuje {formatPrice(option.missingToFreeGross, currency)}</span>
            ) : null}
          </span>
        </Label>
      ))}
      {error ? (
        <p id={DELIVERY_ERROR_ID} tabIndex={-1} className="text-sm text-destructive">
          {error}
        </p>
      ) : null}
    </fieldset>
  );
}

/**
 * „Inne dane do faktury”: a checkbox that shows the choice of a company or a person and the fields of that type. Without
 * it the invoice names the contact and the address (D2). While the form is locked nothing changes and the focus stays.
 */
function BillingDetails({
  billing,
  errors,
  locked,
  onChange,
}: {
  billing: Billing;
  errors: Partial<Record<BillingField, string>>;
  locked: boolean;
  onChange: (patch: Partial<Billing>) => void;
}) {
  return (
    <div className="flex flex-col gap-4">
      <Label htmlFor={BILLING_WANTED_ID} className={cn("min-h-11 gap-3 text-ui font-normal", locked && BLOCKED_CHOICE)}>
        <input
          id={BILLING_WANTED_ID}
          type="checkbox"
          checked={billing.wanted}
          onChange={(event) => onChange({ wanted: event.target.checked })}
          // Locked: `aria-disabled` keeps the focus; the change is ignored, so the controlled box stays as it was.
          aria-disabled={locked ? true : undefined}
          className="size-5 accent-foreground"
        />
        Inne dane do faktury
      </Label>
      {billing.wanted ? (
        <fieldset
          aria-invalid={errors.type ? true : undefined}
          aria-describedby={errors.type ? BILLING_TYPE_ERROR_ID : undefined}
          className="flex min-w-0 flex-col gap-4"
        >
          <legend className="mb-1 text-ui font-semibold">Dane do faktury</legend>
          <div role="radiogroup" aria-label="Faktura na" className="flex flex-wrap gap-x-6 gap-y-1">
            {BILLING_TYPES.map(({ type, label }) => (
              <Label key={type} htmlFor={`${BILLING_ID_PREFIX}type-${type}`} className={cn("min-h-11 gap-3 text-ui font-normal", locked && BLOCKED_CHOICE)}>
                <input
                  id={`${BILLING_ID_PREFIX}type-${type}`}
                  type="radio"
                  name="billingType"
                  value={type}
                  checked={billing.type === type}
                  onChange={() => onChange({ type })}
                  {...blockedRadio(locked)}
                  className="size-5 accent-foreground"
                />
                {label}
              </Label>
            ))}
          </div>
          {errors.type ? (
            <p id={BILLING_TYPE_ERROR_ID} className="text-sm text-destructive">
              {errors.type}
            </p>
          ) : null}
          {BILLING_FIELDS.filter((field) => field.name !== "nip" || billing.type === "company").map((field) => (
            <TextField
              key={field.name}
              id={billingFieldId(field.name, billing.type)}
              name={`billing-${field.name}`}
              label={field.label(billing.type)}
              type="text"
              autoComplete={field.autoComplete(billing.type)}
              value={billing[field.name]}
              error={errors[field.name]}
              locked={locked}
              onChange={(value) => onChange({ [field.name]: value })}
            />
          ))}
        </fieldset>
      ) : null}
    </div>
  );
}

/** The id of a field of the other details for the invoice, or of the first radio of the type. */
function billingFieldId(field: BillingField, type: Billing["type"]): string {
  return field === "type" ? `${BILLING_ID_PREFIX}type-${type}` : `${BILLING_ID_PREFIX}${field}`;
}

/** The fields of the other details for the invoice in the order of the page, as shown for the type. */
function billingFocusOrder(billing: Billing): BillingField[] {
  return ["type", ...BILLING_FIELDS.map((field) => field.name).filter((name) => name !== "nip" || billing.type === "company")];
}

/** The field of the page a violation of the API belongs to, when it is one of the details for the invoice shown. */
function billingFieldOf(path: string, billing: Billing): BillingField | null {
  if (!billing.wanted || !path.startsWith(BILLING_PATH)) return null;
  const field = path.slice(BILLING_PATH.length);
  return billingFocusOrder(billing).find((candidate) => candidate === field) ?? null;
}

/** What the order sends: nothing when other details are not wanted; a person sends no NIP. Texts as typed. */
function billingInput(billing: Billing): BillingDetailsInput | null {
  if (!billing.wanted) return null;
  const { type, name, nip, street, postalCode, city } = billing;
  return { type, name, ...(type === "company" ? { nip } : {}), street, postalCode, city };
}

/** The form of the details an attempt sent: unchecked without them. */
function billingOf(details: BillingDetailsInput | undefined): Billing {
  if (details === undefined) return emptyBilling;
  return { wanted: true, type: details.type, name: details.name, nip: details.nip ?? "", street: details.street, postalCode: details.postalCode, city: details.city };
}

function FormField({
  name,
  label,
  type,
  autoComplete,
  value,
  error,
  locked,
  onChange,
}: {
  name: FieldName;
  label: string;
  type: string;
  autoComplete: string;
  value: string;
  error?: string;
  /** While the form is locked the field keeps its value: read-only with `aria-disabled`, and it keeps the focus. */
  locked: boolean;
  onChange: (name: FieldName, value: string) => void;
}) {
  return (
    <TextField
      id={`${FIELD_ID_PREFIX}${name}`}
      name={name}
      label={label}
      type={type}
      autoComplete={autoComplete}
      value={value}
      error={error}
      locked={locked}
      onChange={(next) => onChange(name, next)}
    />
  );
}

/** A labelled text field with its error, read-only with `aria-disabled` while the form is locked. */
function TextField({
  id,
  name,
  label,
  type,
  autoComplete,
  value,
  error,
  locked,
  onChange,
}: {
  id: string;
  name: string;
  label: string;
  type: string;
  autoComplete: string;
  value: string;
  error?: string;
  locked: boolean;
  onChange: (value: string) => void;
}) {
  const errorId = `${id}-error`;
  return (
    <div className="flex flex-col gap-1.5">
      <Label htmlFor={id}>{label}</Label>
      <Input
        id={id}
        name={name}
        type={type}
        autoComplete={autoComplete}
        value={value}
        readOnly={locked}
        aria-disabled={locked ? true : undefined}
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? errorId : undefined}
        className={BLOCKED_FIELD}
        onChange={(event) => onChange(event.target.value)}
      />
      {error ? (
        <p id={errorId} className="text-sm text-destructive">
          {error}
        </p>
      ) : null}
    </div>
  );
}

type CodeState = { input: string; applied: boolean; error: string | null; status: string; busy: boolean };

/**
 * The discount code of the checkout, a form of its own so that Enter applies the code and does not order. Applied, it is
 * replaced by the button that removes the code (the line of the code is in the summary); the live region announces
 * what happened to the code.
 */
function DiscountCode({
  state,
  locked,
  onInput,
  onApply,
  onRemove,
}: {
  state: CodeState;
  /** While the form is locked the field keeps its value and the buttons send nothing. */
  locked: boolean;
  onInput: (value: string) => void;
  onApply: (event: FormEvent<HTMLFormElement>) => void;
  onRemove: () => void;
}) {
  // A running request (the order or a check of the code) blocks the buttons with `aria-disabled`, not `disabled`, which
  // would drop the keyboard focus; the handlers send nothing meanwhile.
  const buttonsBlocked = locked || state.busy ? true : undefined;
  return (
    <div id={CODE_SECTION_ID} className="flex flex-col gap-2">
      <div data-testid="checkout-code-status" role="status" className="sr-only">
        {state.status}
      </div>
      {state.applied ? (
        <Button id={CODE_REMOVE_ID} type="button" variant="outline" className={cn("self-start", BLOCKED_BUTTON)} aria-disabled={buttonsBlocked} onClick={onRemove}>
          Usuń kod
        </Button>
      ) : (
        <form noValidate onSubmit={onApply} className="flex flex-col gap-1.5">
          <Label htmlFor={CODE_INPUT_ID}>Kod rabatowy</Label>
          <div className="flex gap-2">
            <Input
              id={CODE_INPUT_ID}
              name="discountCode"
              type="text"
              autoComplete="off"
              autoCapitalize="characters"
              maxLength={CODE_MAX_LENGTH}
              value={state.input}
              readOnly={locked}
              aria-disabled={locked ? true : undefined}
              aria-invalid={state.error ? true : undefined}
              aria-describedby={state.error ? CODE_ERROR_ID : undefined}
              className={BLOCKED_FIELD}
              onChange={(event) => onInput(event.target.value)}
            />
            <Button type="submit" variant="outline" className={BLOCKED_BUTTON} aria-disabled={buttonsBlocked} aria-busy={state.busy || undefined}>
              Zastosuj
            </Button>
          </div>
        </form>
      )}
      {state.error ? (
        <Alert id={CODE_ERROR_ID} variant="destructive">
          <AlertDescription>{state.error}</AlertDescription>
        </Alert>
      ) : null}
    </div>
  );
}

/**
 * Lines, the delivery and the total exactly as the API gave them; nothing is computed here. With delivery methods the
 * total to pay is `totalGross` of the chosen option, and without a choice the summary asks for one instead.
 */
function OrderSummary({ cart, delivery, status }: { cart: CartView; delivery: DeliveryOption | null; status: string }) {
  const offersDelivery = (cart.delivery?.options.length ?? 0) > 0;
  return (
    <section aria-label="Podsumowanie zamówienia">
      <div data-testid="checkout-summary-status" role="status" className="sr-only">
        {status}
      </div>
      <Card>
        <CardContent className="flex flex-col gap-3">
          <ul className="flex flex-col divide-y divide-border">
            {cart.lines.map((line) => (
              <li key={line.variantId} className="flex justify-between gap-4 py-2 first:pt-0">
                {/* A name or a label of the data can be one word longer than the screen: `wrap-anywhere` breaks it. */}
                <div className="flex min-w-0 flex-col wrap-anywhere">
                  <span className="font-semibold">{line.product?.name}</span>
                  {line.product?.variantLabel ? (
                    <span data-testid="checkout-line-variant" className="text-sm text-muted-foreground">
                      {line.product.variantLabel}
                    </span>
                  ) : null}
                  <span data-testid="checkout-line-quantity" className="text-sm text-muted-foreground">
                    {line.quantity} szt.
                  </span>
                </div>
                {line.lineTotal ? (
                  <span data-testid="checkout-line-total" className="shrink-0 font-semibold">
                    {formatPrice(line.lineTotal.gross, line.lineTotal.currency)}
                  </span>
                ) : null}
              </li>
            ))}
          </ul>
          {cart.discount?.status === "applied" ? (
            <p data-testid="checkout-discount" className="flex justify-between text-sm wrap-anywhere">
              Kod {cart.discount.code}: −{formatPrice(cart.discount.amountGross, cart.totals.currency)}
            </p>
          ) : null}
          {offersDelivery ? (
            <p className="flex justify-between gap-4 text-sm">
              <span>Dostawa</span>
              <span data-testid="checkout-delivery">
                {delivery === null ? CHOOSE_DELIVERY_SHORT : delivery.costGross === 0 ? "Darmowa" : formatPrice(delivery.costGross, cart.totals.currency)}
              </span>
            </p>
          ) : null}
          <Separator />
          <p className="flex justify-between gap-4 text-lg font-semibold">
            <span>Do zapłaty (brutto)</span>
            <span data-testid="checkout-total">
              {!offersDelivery
                ? formatPrice(cart.totals.gross, cart.totals.currency)
                : delivery === null
                  ? CHOOSE_DELIVERY_SHORT
                  : formatPrice(delivery.totalGross, cart.totals.currency)}
            </span>
          </p>
        </CardContent>
      </Card>
    </section>
  );
}

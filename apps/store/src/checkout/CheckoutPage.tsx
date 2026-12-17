"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { type FormEvent, type ReactNode, useEffect, useLayoutEffect, useEffectEvent, useRef, useState } from "react";
import {
  type AccountSession,
  type BillingDetailsInput,
  type CartView,
  loadAccountSession,
  loadAddresses,
  loadBillingDetails,
  loadCart,
  type PickupPoint,
  type PlaceOrderInput,
  type PlaceOrderResult,
  placeOrder,
  type SavedAddress,
  searchPickupPoints,
} from "@/api/client";
import { announceSession } from "@/account/session-events";
import { actionsFinished } from "@/cart/cart-actions";
import { announceCartChange } from "@/cart/events";
import { SessionExpired } from "@/cart/messages";
import { formatPrice } from "@/catalog/format-price";
import { ProductPhoto } from "@/catalog/ProductPhoto";
import { Panel, PanelTitle, ScreenBody, ScreenHead, ScreenMain, ScreenTitle } from "@/components/ScreenLayout";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { BLOCKED_CHOICE, BLOCKED_FIELD, blockedLink, blockedRadio, RADIO, RADIO_CARD, TextField } from "@/components/LockableFields";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { cn } from "@/lib/utils";
import { CircleUser, Lock } from "lucide-react";
import { BillingFields, type BillingField, billingFieldId, billingFocusOrder, type BillingForm, billingFormOf, billingInputOf, emptyBillingForm, errorsAfterChange } from "./BillingFields";
import { GUEST_BUYER } from "./buyer";
import { type CartChange, cartChanges } from "./cart-changes";
import { navigateTo } from "./navigate";
import type { PaymentProvider } from "./payment-api";
import { type PendingNote, type Stale, useOrderAttempt } from "./order-attempt";
import { type PendingOrder, readPendingOrder } from "./pending-order";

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
type Billing = BillingForm & { wanted: boolean };

/** The refusals after which the checkout reads the cart and tells what changed (#852). */
type ChangeReason = "cart_changed" | "total_changed" | "refreshed";

/** Why the last order was not placed; each is shown above the form (the UI table of the checkout spec). */
type Failure =
  | { kind: "conflict"; detail: string; offersCart: boolean }
  | { kind: "changed"; reason: ChangeReason; changes: CartChange[] }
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

/** The messages of the API for an empty field (`PlaceGuestOrderRequest`), told before it when the order stops at a choice. */
const REQUIRED: Record<FieldName, string> = {
  email: "Adres e-mail jest wymagany.",
  fullName: "Imię i nazwisko są wymagane.",
  phone: "Numer telefonu jest wymagany.",
  street: "Ulica i numer są wymagane.",
  postalCode: "Kod pocztowy jest wymagany.",
  city: "Miejscowość jest wymagana.",
};

/** The fields left empty (only white space counts as empty), with the message of the API; the e-mail only of a guest. */
function blankFields(form: Form, guest: boolean, toPoint: boolean): Partial<Record<FieldName, string>> {
  const blank: Partial<Record<FieldName, string>> = {};
  for (const field of shownFields(guest, toPoint)) {
    if (field.name === "email" && !guest) continue;
    if (form[field.name].trim() === "") blank[field.name] = REQUIRED[field.name];
  }
  return blank;
}

/** The address fields: none with a pickup point, where the parcel is collected (docs/features/checkout-delivery/spec.md). */
const ADDRESS_FIELDS: readonly FieldName[] = ["street", "postalCode", "city"];

/** The fields of the form shown: the e-mail only of a guest, the address only without a pickup point. */
function shownFields(guest: boolean, toPoint: boolean) {
  return FIELDS.filter((field) => (field.name !== "email" || guest) && !(toPoint && ADDRESS_FIELDS.includes(field.name)));
}

const POINT_QUERY_ID = "checkout-pickup-query";
const POINT_ERROR_ID = "checkout-pickup-error";
const POINT_CHOSEN_ID = "checkout-pickup-chosen";
const CHOOSE_POINT = "Wybierz punkt odbioru.";
const SAVED_ADDRESS_ID = "checkout-saved-address";
const SAVE_ADDRESS_ID = "checkout-save-address";
const BILLING_ID_PREFIX = "checkout-billing-";
const BILLING_WANTED_ID = "checkout-billing-wanted";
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
// The limit of the attempts of a discount code refused the order: it passes without the code.
const CODE_ATTEMPTS_LIMITED = "Zbyt wiele prób użycia kodu rabatowego. Usuń kod albo spróbuj ponownie za kilka minut.";
// The same limit on a retry of an attempt with an unknown result: the retry has to be the same request, so the code stays.
const CODE_ATTEMPTS_LIMITED_RETRY = "Zbyt wiele prób użycia kodu rabatowego. Odczekaj kilka minut i ponów próbę.";
const CART_GONE = "Koszyk nie jest już dostępny.";
const ATTEMPT_PLACED =
  "Wcześniejsza próba złożyła zamówienie: potwierdzenie jest w poczcie. Zamów ponownie tylko wtedy, gdy chcesz złożyć drugie zamówienie.";
const BUYER_CHANGED_PENDING = "Od wczytania kasy zmieniło się konto. Wróć na konto, z którego zamawiałeś, i spróbuj ponownie.";
/** The first paragraph of the message of a changed cart or total; the API's `detail` is not shown. */
const CHANGED: Record<ChangeReason, string> = {
  cart_changed: "Zawartość koszyka zmieniła się od wczytania kasy. Nie złożyliśmy zamówienia.",
  total_changed: "Kwota zamówienia zmieniła się od wczytania kasy. Nie złożyliśmy zamówienia.",
  refreshed: "Podsumowanie zmieniło się od ostatniego odczytu. Nie złożyliśmy zamówienia.",
};
/** The summary may not be the one of the API (K8): a read after a refusal failed, so the order waits for a new one. */
const STALE = "Podsumowanie może być nieaktualne: nie udało się go odczytać. Odśwież je, zanim złożysz zamówienie.";
const STALE_AGAIN = "Nie udało się odświeżyć podsumowania. Spróbuj ponownie za chwilę.";
const SUMMARY_CURRENT = "Podsumowanie jest aktualne.";
const REFRESH_ID = "checkout-refresh-summary";
const SUBMIT_ID = "checkout-submit";
const CHANGED_LAST = "Sprawdź podsumowanie i zamów ponownie.";
/** A refusal after which the summary read is the one shown: the change went back before the read. */
const NO_DIFFERENCE = "Teraz koszyk i kwoty są takie same jak w podsumowaniu, które widziałeś.";
const SIGNED_IN_AS = (email: string) =>
  `Od wczytania kasy zmieniło się konto: teraz to ${email}. Nie złożyliśmy zamówienia. Zamówienie będzie zamówieniem tego konta: sprawdź dane i podsumowanie, potem zamów ponownie.`;
const SIGNED_OUT = "Od wczytania kasy nastąpiło wylogowanie. Nie złożyliśmy zamówienia. Podaj adres e-mail, sprawdź dane i podsumowanie, potem zamów ponownie.";
const FIELD_ID_PREFIX = "checkout-";
/** The form of the contact; the radios and the button of the order in the summary belong to it through `form`. */
const FORM_ID = "checkout-form";
const PHOTO_SIZES = "64px";

/** The width of each field in the six columns of the template's contact form. */
const FIELD_SPANS: Record<FieldName, string> = {
  email: "sm:col-span-6",
  fullName: "sm:col-span-3",
  phone: "sm:col-span-3",
  street: "sm:col-span-6",
  postalCode: "sm:col-span-2",
  city: "sm:col-span-4",
};
const FAILURE_ID = "checkout-failure";
const TITLE_ID = "checkout-title";
const RETRY_ID = "checkout-retry";
const LOAD_FAILED = "Nie udało się wczytać kasy";
/** What the status region says while the checkout is read. */
const LOADING = "Wczytywanie…";
/** What the status region says from the order being sent to its refusal, or to leaving the page after a success. */
const PLACING = "Składamy zamówienie…";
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
const CODE_NOT_REMOVED = "Nie udało się odświeżyć podsumowania: kwoty mogą być nieaktualne. Naciśnij „Usuń kod”, aby spróbować ponownie.";

/** What the summary of the cart says about the code asked for: applied (the code), or the text of its rejection. */
type Preview =
  | { status: "ok"; cart: CartView; appliedCode: string | null; codeError: string | null }
  | { status: "unauthorized" }
  | { status: "failed" };
type PreviewRead = Extract<Preview, { status: "ok" }>;

/** One read of the whole checkout: the summary with a code and the session, both or nothing. */
type CheckoutRead = { status: "ok"; preview: PreviewRead; session: AccountSession } | { status: "unauthorized" } | { status: "failed" };

const emptyForm: Form = { email: "", fullName: "", phone: "", street: "", postalCode: "", city: "" };
const emptyBilling: Billing = { wanted: false, ...emptyBillingForm };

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
  // The saved addresses of the account offered in the form, and whether the address of this order is saved there
  // (unchecked by default, D3 of docs/features/checkout-delivery/spec.md).
  const [addresses, setAddresses] = useState<SavedAddress[]>([]);
  const [saveToAccount, setSaveToAccount] = useState(false);
  // The chosen pickup point of a method of the kind `pickup_point`; kept when the method changes, sent only with one.
  const [pickupPoint, setPickupPoint] = useState<PickupPoint | null>(null);
  const [pointError, setPointError] = useState<string | null>(null);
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
  /** The details for the invoice a pickup point filled (D12), cleared when the customer goes back to a courier untouched. */
  const pointBilling = useRef<Billing | null>(null);
  // False once this page is gone: a late answer of an order then touches neither the attempt kept in the tab (the
  // next page shows it as uncertain) nor the state, nor the location (K12).
  const mounted = useRef(false);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);
  // Where the focus goes after an answer: the message, a field, the code.
  const [attention, setAttention] = useState<{ id: string; seq: number } | null>(null);
  // The order attempt: what is on its way, its key, the uncertain attempt and the stale summary (`order-attempt.ts`).
  const attempt = useOrderAttempt();
  const { pending, renewKey, restore, begin, finish } = attempt;

  // The first read, an effect event so that it shows the read as `retry` does.
  const showFirstRead = useEffectEvent(showPageRead);

  // The remembered billing details fill the other details for the invoice, checked, only while the customer has not
  // touched them (those a pickup point filled are not touched): a new attempt, with a new key. They come while the
  // form is locked for the customer only (`reading-buyer`): no order is on its way then. They stay when the customer
  // goes back to a courier.
  const offerBilling = useEffectEvent((remembered: BillingForm) => {
    if (billing !== emptyBilling && billing !== pointBilling.current) return;
    pointBilling.current = null;
    setBilling({ wanted: true, ...remembered });
    renewKey();
  });

  const offerAddresses = useEffectEvent((items: SavedAddress[]) => {
    setAddresses(items);
    const preferred = items.find((address) => address.isDefault);
    // Only into a form the customer has not typed in: the name may be the one of the session, nothing else.
    const sessionName = loaded.status === "ready" ? prefilled(loaded.session).fullName : "";
    const typed = [...ADDRESS_FIELDS, "phone" as const].some((name) => form[name] !== "") || (form.fullName !== "" && form.fullName !== sessionName);
    if (preferred === undefined || typed) return;
    fillAddress(preferred);
  });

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
          restore(saved);
          moveFocusTo(FAILURE_ID);
        } else if (read.status === "ok" && read.session !== null) {
          // The remembered billing details of the account (docs/features/invoicing/spec.md, F3); without them, or when
          // they cannot be read, the checkout stays as it is.
          const billingRead = loadBillingDetails().then((result) => {
            if (active && result.status === "ok") offerBilling(billingFormOf(result.data));
          });
          // The saved addresses; the default one fills an address nobody typed yet. Without them the form stays.
          const addressesRead = loadAddresses().then((result) => {
            if (active && result.status === "ok") offerAddresses(result.data.items);
          });
          // The form is locked until both have come, or failed: what the customer types is not mixed with what they fill.
          begin("reading-buyer");
          void Promise.allSettled([billingRead, addressesRead]).then(() => {
            if (active) finish();
          });
        }
      });
    return () => {
      active = false;
    };
  }, [restore, begin, finish]);

  useLayoutEffect(() => {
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
    const shownForm = form === emptyForm ? prefilled(session) : form;
    setForm((current) => (current === emptyForm ? prefilled(session) : current));
    const chosen = chosenMethod.current;
    const methodId = offers(preview.cart, chosen) ? chosen : onlyMethod(preview.cart);
    chooseMethod(methodId);
    fillPointBilling(chosenOption(preview.cart, methodId), shownForm);
  }

  /** Puts the request of the attempt in the form: what the customer sent. */
  function showAttempt({ input, pickupPoint: point }: PendingOrder) {
    const { email = "", fullName, phone, street = "", postalCode = "", city = "" } = input;
    setForm({ email, fullName, phone, street, postalCode, city });
    setBilling(billingOf(input.billingDetails));
    setSaveToAccount(input.saveAddress === true);
    if (point !== undefined) setPickupPoint(point);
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
    attempt.markStale(null);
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

  /** Puts a saved address in the form: the name, the phone and the address. A new attempt. */
  /** "Inny adres": the address of a saved one is cleared for typing; the name and the phone stay. */
  function clearAddress() {
    if (attempt.formLocked) return;
    setForm((current) => ({ ...current, street: "", postalCode: "", city: "" }));
    renewKey();
    moveFocusTo(`${FIELD_ID_PREFIX}street`);
  }

  function fillAddress(address: SavedAddress) {
    const { fullName, phone, street, postalCode, city } = address;
    setForm((current) => ({ ...current, fullName, phone, street, postalCode, city }));
    setFieldErrors((current) => ({ ...current, fullName: undefined, phone: undefined, street: undefined, postalCode: undefined, city: undefined }));
    followPointBilling({ fullName, street, postalCode, city });
    renewKey();
  }

  function changeSaveToAccount(checked: boolean) {
    if (attempt.formLocked) return;
    setSaveToAccount(checked);
    renewKey();
  }

  function choosePoint(point: PickupPoint) {
    if (attempt.formLocked) return;
    setPickupPoint(point);
    setPointError(null);
    renewKey();
  }

  function change(name: FieldName, value: string) {
    if (attempt.formLocked) return;
    setForm((current) => ({ ...current, [name]: value }));
    setFieldErrors((current) => ({ ...current, [name]: undefined }));
    followPointBilling({ [name]: value });
    renewKey();
  }

  /** Changes the other details for the invoice: whether they are wanted, the type or a text. A new attempt. */
  function changeBilling(patch: Partial<Billing>) {
    if (attempt.formLocked) return;
    setBilling((current) => ({ ...current, ...patch }));
    setBillingErrors((current) => errorsAfterChange(current, Object.keys(patch)));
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

  async function applyCode(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (loaded.status !== "ready" || !attempt.free || pending !== null) return;
    const code = codeInput.trim();
    if (code === "") {
      setCodeError(CODE_BLANK);
      moveFocusTo(CODE_INPUT_ID);
      return;
    }
    if (!attempt.begin("checking-code")) return;
    setCodeError(null);
    const preview = await loadPreview(code);
    attempt.finish();
    let target = CODE_INPUT_ID;
    if (preview.status === "ok") {
      showCart(preview.cart, loaded.session);
      setAppliedCode(preview.appliedCode);
      setCodeError(preview.codeError);
      if (preview.appliedCode !== null) {
        // The request now carries a code and another total; a rejected code leaves it as it was.
        renewKey();
        const shownCode = preview.cart.discount?.code ?? preview.appliedCode;
        const option = chosenOption(preview.cart, deliveryMethodId);
        // The same words as the summary: a kept code that this method does not use is announced as such.
        setCodeStatus(
          (option === null ? preview.cart.discount?.status === "applied" : option.codeDiscountGross !== null)
            ? `Zastosowano kod ${shownCode}.`
            : unusedCodeText(shownCode, option),
        );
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
    if (loaded.status !== "ready" || !attempt.free || pending !== null) return;
    if (!attempt.begin("checking-code")) return;
    setCodeError(null);
    const preview = await loadPreview(null);
    attempt.finish();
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
    if (attempt.formLocked) return;
    chooseMethod(methodId);
    setDeliveryError(null);
    renewKey();
    fillPointBilling(loaded.status === "ready" ? chosenOption(loaded.cart, methodId) : null, form);
  }

  /**
   * A pickup point needs the details for the invoice (D12): empty ones get what the form has, so nothing is typed twice;
   * remembered or typed details stay. Back to a courier, the details the point filled and nobody touched go.
   */
  function fillPointBilling(option: DeliveryOption | null, from: Form) {
    if (option?.kind === "pickup_point" && billing === emptyBilling) {
      const filled: Billing = { ...emptyBilling, wanted: true, type: "person", name: from.fullName, street: from.street, postalCode: from.postalCode, city: from.city };
      pointBilling.current = filled;
      setBilling(filled);
    } else if (option?.kind !== "pickup_point" && pointBilling.current !== null && billing === pointBilling.current) {
      pointBilling.current = null;
      setBilling(emptyBilling);
    }
  }

  /** The details a pickup point filled follow what the customer gives in the form later, until they are touched. */
  function followPointBilling(patch: Partial<Form>) {
    if (pointBilling.current === null || billing !== pointBilling.current) return;
    const { fullName: name = billing.name, street = billing.street, postalCode = billing.postalCode, city = billing.city } = patch;
    const filled: Billing = { ...billing, name, street, postalCode, city };
    pointBilling.current = filled;
    setBilling(filled);
  }

  function chooseProvider(code: string) {
    if (attempt.formLocked) return;
    setProvider(code);
    setProviderError(null);
  }

  function typeCode(value: string) {
    if (attempt.formLocked) return;
    setCodeInput(value);
    setCodeError(null);
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (loaded.status !== "ready" || !attempt.free || pending !== null || providers === null || providers.length === 0) return;
    if (offersNoMethods(loaded.cart)) return;
    if (attempt.stale !== null) {
      // The order waits for the summary to be read (K8): the customer orders only what an answer of the API showed.
      moveFocusTo(REFRESH_ID);
      return;
    }
    const delivery = chosenOption(loaded.cart, deliveryMethodId);
    const toPoint = delivery?.kind === "pickup_point";
    if (toPoint && pickupPoint === null && provider !== null) {
      const blank = blankFields(form, loaded.session === null, true);
      setFieldErrors(blank);
      setPointError(CHOOSE_POINT);
      // The first message in the order of the screen: a field of the contact, then the point.
      const firstBlank = FIELDS.find((field) => blank[field.name] !== undefined);
      moveFocusTo(firstBlank === undefined ? POINT_QUERY_ID : `${FIELD_ID_PREFIX}${firstBlank.name}`);
      return;
    }
    // A missing choice stops the order before the API, so the empty fields are told with it (#345), all at once; the
    // focus goes to the first message in the order of the screen: a field, the delivery, the payment.
    if (delivery === null || provider === null) {
      const blank = blankFields(form, loaded.session === null, toPoint);
      if (toPoint && pickupPoint === null) setPointError(CHOOSE_POINT);
      setFieldErrors(blank);
      if (delivery === null) setDeliveryError(CHOOSE_DELIVERY);
      if (provider === null) setProviderError(CHOOSE_PROVIDER);
      const firstBlank = FIELDS.find((field) => blank[field.name] !== undefined);
      const first = loaded.cart.delivery?.options[0];
      if (firstBlank !== undefined) moveFocusTo(`${FIELD_ID_PREFIX}${firstBlank.name}`);
      else if (delivery !== null) moveFocusTo(`${PROVIDER_ID_PREFIX}${providers[0].code}`);
      else moveFocusTo(first === undefined ? DELIVERY_ERROR_ID : `${DELIVERY_ID_PREFIX}${first.methodId}`);
      return;
    }
    if (!attempt.begin("placing")) return;
    setProviderError(null);
    setFailure(null);
    setFieldErrors({});
    setBillingErrors({});
    const { email, fullName, phone, street, postalCode, city } = form;
    const billingDetails = billingInput(billing, toPoint);
    const point = toPoint ? pickupPoint : null;
    const input: PlaceOrderInput = {
      ...(loaded.session === null ? { email } : {}),
      fullName,
      phone,
      ...(point === null ? { street, postalCode, city } : { pickupPointId: point.id }),
      // The box is hidden while the form holds a saved address: nothing to save.
      ...(point === null && loaded.session !== null && saveToAccount && savedAddressOf(addresses, form) === undefined ? { saveAddress: true } : {}),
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
    const request: PendingOrder = point === null ? { key: attempt.key, input } : { key: attempt.key, input, pickupPoint: point };
    // Kept before it is sent: a reload while it is on its way finds it as an uncertain attempt (K12).
    attempt.sending(request);
    const result = await placeOrder(request.input, request.key);
    if (!mounted.current) return;
    if (result.status === "ok") {
      attempt.forget();
      leave(result);
      return;
    }
    if (result.status === "failed") {
      // The order may have been placed (the answer was lost): the attempt is kept for its retry with the same key.
      attempt.keepUncertain(request);
      moveFocusTo(FAILURE_ID);
      return;
    }
    // This request's own refusal: it placed nothing.
    attempt.forget();
    const target = await showFailure(result, loaded.session, loaded.cart, delivery.methodId);
    attempt.finish();
    moveFocusTo(target);
  }

  /**
   * Reads the summary marked stale again (K8). A summary that differs from the one shown is told as a change, and the
   * next order is a new attempt the customer gives knowingly after seeing it; the same one is told as current.
   */
  async function refreshSummary() {
    const stale = attempt.stale;
    if (loaded.status !== "ready" || stale === null || !attempt.free) return;
    if (!attempt.begin("refreshing")) return;
    // The statuses empty while the summary is read, so that the same text set again is announced again.
    setSummaryStatus("");
    if (stale.refreshFailed) attempt.markStale({ ...stale, refreshFailed: false });
    const preview = await loadPreview(stale.code);
    attempt.finish();
    if (preview.status === "unauthorized") {
      showExpired();
      moveFocusTo(FAILURE_ID);
      return;
    }
    if (preview.status === "failed") {
      attempt.markStale({ ...stale, refreshFailed: true });
      return;
    }
    const changes = cartChanges(loaded.cart, preview.cart, chosenMethod.current);
    showPreview(preview, loaded.session);
    if (changes.length > 0) {
      renewKey();
      setFailure({ kind: "changed", reason: "refreshed", changes });
      moveFocusTo(FAILURE_ID);
      return;
    }
    setSummaryStatus(SUMMARY_CURRENT);
    moveFocusTo(SUBMIT_ID);
  }

  /**
   * Sends the attempt whose result is uncertain again, the same request with the same key: the API answers the order
   * it placed, or places it now. An answer that proves the order exists settles the attempt: the order itself, or 409
   * `IdempotencyKeyReused` (an order with this key was sent with another request). No refusal settles it (K12): the first
   * request may still reach the API or finish there after the refusal, so the attempt stays with the answer next to it,
   * and only "Zacznij od nowa" leaves it knowingly.
   */
  async function retryPending() {
    if (pending === null || !attempt.free) return;
    if (!attempt.begin("placing")) return;
    const result = await placeOrder(pending.input, pending.key);
    if (!mounted.current) return;
    const placed = result.status === "ok" || (result.status === "conflict" && result.reason === "key_reused");
    if (!placed) {
      if (result.status === "unauthorized") announceSession(null);
      attempt.unsettled(noteOf(result));
      moveFocusTo(FAILURE_ID);
      return;
    }
    attempt.settle();
    // The form keeps the request even when the page could not be read (it then had none).
    showAttempt(pending);
    if (result.status === "ok") {
      leave(result);
      return;
    }
    renewKey();
    setFailure({ kind: "message", text: ATTEMPT_PLACED });
    attempt.finish();
    moveFocusTo(FAILURE_ID);
  }

  /** Starts again knowingly: forgets the attempt whose result is uncertain and unlocks the form with a new key. */
  function startOver() {
    if (pending === null || !attempt.free) return;
    attempt.startOver();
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
   * order was sent with and `chosenId` its delivery method.
   */
  async function showFailure(
    result: Refusal,
    session: AccountSession,
    shown: CartView,
    chosenId: string,
  ): Promise<string> {
    switch (result.status) {
      case "invalid": {
        const errors: Partial<Record<FieldName, string>> = {};
        const billingFieldErrors: Partial<Record<BillingField, string>> = {};
        const others: string[] = [];
        let providerMessage: string | null = null;
        let pointMessage: string | null = null;
        for (const violation of result.violations) {
          if (violation.propertyPath === "provider") {
            providerMessage ??= violation.title;
            continue;
          }
          if (violation.propertyPath === "pickupPointId") {
            pointMessage ??= violation.title;
            continue;
          }
          const billingField = billingFieldOf(violation.propertyPath, billing, chosenOption(shown, chosenId)?.kind === "pickup_point");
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
        setPointError(pointMessage);
        const hasBillingErrors = Object.keys(billingFieldErrors).length > 0;
        if (others.length > 0 || (Object.keys(errors).length === 0 && !hasBillingErrors && providerMessage === null && pointMessage === null)) {
          setFailure({ kind: "message", text: others.length > 0 ? others.join(" ") : result.detail || SUBMIT_FAILED });
        }
        const first = FIELDS.find((candidate) => errors[candidate.name]);
        if (first) return `${FIELD_ID_PREFIX}${first.name}`;
        if (pointMessage !== null) return POINT_QUERY_ID;
        const firstBilling = billingFocusOrder(billing).find((field) => billingFieldErrors[field]);
        if (firstBilling) return billingFieldId(BILLING_ID_PREFIX, firstBilling, billing.type);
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
          attempt.enter("reading-changes");
          const read = await reloadPreview(null, session);
          if (read === "unauthorized") return FAILURE_ID;
          if (read === "ok") {
            setCodeError(detail);
            return CODE_INPUT_ID;
          }
          attempt.markStale({ code: null, refreshFailed: false });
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
          attempt.enter("reading-changes");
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
              : { kind: "changed", reason: result.reason, changes: cartChanges(shown, read.preview.cart, chosenId) },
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
        // The cart as the API sees it now, with the same code; an empty or unorderable one replaces the form. A read that
        // fails leaves the summary marked stale, and the order waits for it to be read (K8).
        attempt.enter("reading-changes");
        if ((await reloadPreview(appliedCode, session)) === "failed") attempt.markStale({ code: appliedCode, refreshFailed: false });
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
        setFailure({ kind: "message", text: result.discountCode ? CODE_ATTEMPTS_LIMITED : RATE_LIMITED });
        return FAILURE_ID;
    }
  }

  // The message that replaces the form has its own link to the cart, so a conflict does not add a second one.
  const showsForm = loaded.status === "ready" && loaded.cart.lines.length > 0 && !loaded.cart.hasExcludedLines;
  // The one status region of the screen says what the screen is doing; it is there in every state and only its text
  // changes, so that a screen reader announces the text each time it is set.
  const operation = loaded.status === "loading" || retrying || attempt.phase === "reading-buyer" || attempt.phase === "refreshing" ? LOADING : attempt.placing ? PLACING : "";
  const locked = attempt.formLocked;

  return (
    <ScreenMain>
      <ScreenHead crumbs={[{ name: "Koszyk", href: "/cart" }, { name: "Kasa" }]} step={2} locked={attempt.placing}>
        <ScreenTitle id={TITLE_ID} tabIndex={-1}>
          Kasa
        </ScreenTitle>
      </ScreenHead>
      <ScreenBody className="flex flex-col gap-6">
        {/* An empty region takes no room: the negative margin cancels the gap below it. */}
        <p role="status" data-testid="checkout-status" className="text-muted-foreground empty:-mb-6">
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
              onClick={() => void retry()}
            >
              Spróbuj ponownie
            </Button>
          </div>
        ) : null}
        {pending !== null ? (
          <PendingOrderMessage busy={attempt.placing} note={attempt.note} onRetry={() => void retryPending()} onStartOver={startOver} />
        ) : failure !== null ? (
          <FailureMessage failure={failure} cartLinkShown={showsForm} />
        ) : null}
        {/* An ended session leaves only its message with the login: the form would answer every order with it (#902). */}
        {loaded.status === "ready" && !(pending === null && failure?.kind === "unauthorized") ? (
          <CheckoutContent
            cart={loaded.cart}
            session={loaded.session}
            form={form}
            fieldErrors={fieldErrors}
            billing={billing}
            billingErrors={billingErrors}
            onBillingChange={changeBilling}
            addresses={addresses}
            onUseAddress={(address) => {
              if (!attempt.formLocked) fillAddress(address);
            }}
            onOtherAddress={clearAddress}
            saveToAccount={saveToAccount}
            onSaveToAccountChange={changeSaveToAccount}
            pickupPoint={pickupPoint}
            pointError={pointError}
            onChoosePoint={choosePoint}
            onMoveFocus={moveFocusTo}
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
            exitLocked={attempt.placing}
            stale={attempt.stale}
            refreshing={attempt.phase === "refreshing"}
            onRefresh={() => void refreshSummary()}
            code={{ input: codeInput, applied: appliedCode !== null, error: codeError, status: codeStatus, busy: attempt.phase === "checking-code" }}
            onCodeInput={typeCode}
            onApplyCode={(event) => void applyCode(event)}
            onRemoveCode={() => void removeCode()}
            onChange={change}
            onProviderChange={chooseProvider}
            onSubmit={(event) => void submit(event)}
          />
        ) : null}
      </ScreenBody>
    </ScreenMain>
  );
}

/**
 * The summary with the preview of `code` (none: the plain summary). A code the API refuses outright (400) leaves the
 * plain summary and the API's text for the field, a 429 of the limit of code checks the plain summary and the text of
 * the limit; a rejected one gives the summary without a discount and its `detail`, unless some delivery method applies
 * it (R13): the API gives a method a code discount only for a valid code that wins with that method.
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
  // A valid code that loses with the cheapest method may win with another one (R13): the API priced each method on
  // its own, so the code stays applied (the order sends it and the API redeems it only with a method that uses it).
  if (result.data.delivery?.options.some((option) => option.codeDiscountGross !== null) === true) {
    return { status: "ok", cart: result.data, appliedCode: code, codeError: null };
  }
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

type DeliveryOption = NonNullable<CartView["delivery"]>["options"][number];

/** The note on a kept code that does not lower the price: without a chosen method, or with the chosen one. */
function unusedCodeText(code: string, delivery: DeliveryOption | null): string {
  return delivery === null
    ? `Kod ${code} obniża cenę tylko z niektórymi metodami dostawy.`
    : `Kod ${code} nie obniża ceny z tą metodą dostawy: korzystniejsze są promocje bez niego.`;
}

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

/** A refusal of the order: an answer of the API or the BFF that placed nothing. */
type Refusal = Exclude<PlaceOrderResult, { status: "ok" | "failed" }>;


/** Why a retry that did not settle the uncertain attempt failed; nothing for one more uncertain result. */
function noteOf(result: Exclude<PlaceOrderResult, { status: "ok" }>): PendingNote | null {
  switch (result.status) {
    case "failed":
      return null;
    case "unauthorized":
      return "unauthorized";
    case "rate_limited":
      return result.discountCode ? CODE_ATTEMPTS_LIMITED_RETRY : RATE_LIMITED;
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
          <Button type="button" aria-disabled={blocked} onClick={onRetry}>
            Spróbuj ponownie
          </Button>
          <Button type="button" variant="outline" aria-disabled={blocked} onClick={onStartOver}>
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
                {failure.changes.map(({ subject, change }, index) => (
                  <li key={index}>
                    <strong className="font-semibold">{subject}</strong>: {change}
                  </li>
                ))}
              </ul>
            ) : (
              <p>{NO_DIFFERENCE}</p>
            )}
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
  addresses,
  onUseAddress,
  onOtherAddress,
  saveToAccount,
  onSaveToAccountChange,
  pickupPoint,
  pointError,
  onChoosePoint,
  onMoveFocus,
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
  exitLocked,
  stale,
  refreshing,
  onRefresh,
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
  addresses: SavedAddress[];
  onUseAddress: (address: SavedAddress) => void;
  onOtherAddress: () => void;
  saveToAccount: boolean;
  onSaveToAccountChange: (checked: boolean) => void;
  pickupPoint: PickupPoint | null;
  pointError: string | null;
  onChoosePoint: (point: PickupPoint) => void;
  onMoveFocus: (id: string) => void;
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
  /** The order is on its way: the links out of the checkout are blocked, so the customer sees its result (K2). */
  exitLocked: boolean;
  /** The summary may not be the one of the API: the order waits for it to be read again (K8). */
  stale: Stale | null;
  refreshing: boolean;
  onRefresh: () => void;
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
      <div className="rounded-xl bg-card px-6 py-14 text-center shadow-card">
        <p className="mx-auto max-w-md text-lg">
          {cart.lines.length === 0
            ? "Twój koszyk jest pusty."
            : "Część pozycji w koszyku nie może zostać kupiona. Usuń albo popraw oznaczone pozycje."}
        </p>
        <div className="mt-6 flex flex-wrap justify-center gap-3">
          {/* An empty cart has nothing to fix: back to the shop, as the empty cart says; lines to fix: the cart. */}
          <Button asChild>
            {cart.lines.length === 0 ? <Link href="/">Wróć do sklepu</Link> : <Link href="/cart">Przejdź do koszyka</Link>}
          </Button>
          {cart.lines.length === 0 && pendingOrderNumber !== null ? (
            <Button asChild variant="outline">
              <Link href="/checkout/confirmation">Opłać zamówienie {pendingOrderNumber}</Link>
            </Button>
          ) : null}
        </div>
      </div>
    );
  }

  const noProviders = providers === null || providers.length === 0;
  const toPoint = chosenOption(cart, deliveryMethodId)?.kind === "pickup_point";
  return (
    <div className="grid gap-6 lg:grid-cols-12 lg:gap-8">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-7">
        <Panel className="flex flex-col gap-2 py-5 text-ui">
          {session === null ? (
            offersLogin ? (
              <p className="flex flex-wrap items-center gap-x-2 gap-y-1">
                <CircleUser aria-hidden className="size-5 text-primary" strokeWidth={1.75} />
                <span>Masz konto?</span>
                {/* eslint-disable-next-line @next/next/no-html-link-for-pages -- route handler, not a page: the catch-all app/[...path] matches every path, and /auth/* needs a full load */}
                <a href={LOGIN_HREF} {...blockedLink(exitLocked)} className={cn("font-semibold text-link underline underline-offset-4", exitLocked && "cursor-not-allowed")}>
                  Zaloguj się
                </a>
              </p>
            ) : null
          ) : (
            <p className="flex items-center gap-2 wrap-anywhere">
              <CircleUser aria-hidden className="size-5 shrink-0 text-primary" strokeWidth={1.75} />
              <span>
                Potwierdzenie wyślemy na adres <span data-testid="account-email">{session.email}</span>
              </span>
            </p>
          )}
          <p data-testid="checkout-privacy-notice" className="text-sm text-muted-foreground">
            To demo: nie podawaj prawdziwych danych.{" "}
            {/* A new tab, so what was typed into the form stays here. */}
            <a href="/polityka-prywatnosci" target="_blank" rel="noopener noreferrer" className="text-link underline underline-offset-4">
              Polityka prywatności<span className="sr-only"> (otwiera się w nowej karcie)</span>
            </a>
          </p>
        </Panel>
        <form id={FORM_ID} noValidate onSubmit={onSubmit} className="flex flex-col gap-11 rounded-xl bg-card p-panel shadow-card">
          {/* The method first: the fields below depend on it (an address or a pickup point, the invoice). */}
          <div className="min-w-0">
            <SectionTitle id="checkout-delivery-title" number={1}>
              Dostawa
            </SectionTitle>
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
          </div>
          <fieldset aria-labelledby="checkout-contact-title" className="min-w-0">
            <SectionTitle id="checkout-contact-title" number={2}>
              {toPoint ? "Dane kontaktowe i punkt odbioru" : "Dane kontaktowe i adres"}
            </SectionTitle>
            {addresses.length > 0 && !toPoint ? <SavedAddressChoice addresses={addresses} form={form} locked={locked} onChoose={onUseAddress} onOther={onOtherAddress} /> : null}
            <div className="grid gap-x-4 gap-y-5 sm:grid-cols-6">
              {shownFields(session === null, toPoint).map((field) => (
                <div key={field.name} className={FIELD_SPANS[field.name]}>
                  <FormField
                    {...field}
                    value={form[field.name]}
                    error={fieldErrors[field.name]}
                    locked={locked}
                    onChange={onChange}
                  />
                </div>
              ))}
            </div>
            {toPoint ? <PickupPointChoice point={pickupPoint} error={pointError} locked={locked} onChoose={onChoosePoint} moveFocusTo={onMoveFocus} /> : null}
            {session !== null && !toPoint && savedAddressOf(addresses, form) === undefined ? (
              <Label htmlFor={SAVE_ADDRESS_ID} className={cn("mt-4 min-h-11 cursor-pointer gap-2.5 text-ui font-normal", locked && BLOCKED_CHOICE)}>
                <input
                  id={SAVE_ADDRESS_ID}
                  type="checkbox"
                  checked={saveToAccount}
                  onChange={(event) => onSaveToAccountChange(event.target.checked)}
                  aria-disabled={locked ? true : undefined}
                  className="size-[1.125rem] shrink-0 accent-primary"
                />
                Zapisz adres na koncie
              </Label>
            ) : null}
          </fieldset>
          <div className="min-w-0">
            <SectionTitle id="checkout-billing-title" number={3}>
              Faktura
            </SectionTitle>
            <BillingDetails billing={billing} required={toPoint} errors={billingErrors} locked={locked} onChange={onBillingChange} />
          </div>
        </form>
      </div>
      <aside aria-labelledby="checkout-review-title" className="flex min-w-0 flex-col gap-6 lg:col-span-5">
        <Panel>
          <div className="flex items-baseline justify-between gap-4">
            <PanelTitle id="checkout-review-title">Twoje zamówienie</PanelTitle>
            <Link
              href="/cart"
              {...blockedLink(exitLocked)}
              className={cn("text-xs font-medium text-muted-foreground underline underline-offset-4 hover:text-foreground", exitLocked && "cursor-not-allowed")}
            >
              Edytuj koszyk
            </Link>
          </div>
          {stale === null ? null : (
            <Alert role="note" className="mt-5">
              <AlertDescription className="flex flex-col items-start gap-3">
                <p>{STALE}</p>
                {/* The answer of a second read is told where the customer pressed. */}
                <p role="status" className="empty:hidden">
                  {stale.refreshFailed ? STALE_AGAIN : ""}
                </p>
                {/* A running read blocks with `aria-disabled`, not `disabled`: a disabled button loses the keyboard focus. */}
                <Button id={REFRESH_ID} type="button" variant="outline" aria-disabled={refreshing ? true : undefined} onClick={onRefresh}>
                  Odśwież podsumowanie
                </Button>
              </AlertDescription>
            </Alert>
          )}
          <OrderSummary cart={cart} codeApplied={code.applied} delivery={chosenOption(cart, deliveryMethodId)} status={summaryStatus}>
            <DiscountCode state={code} locked={locked} onInput={onCodeInput} onApply={onApplyCode} onRemove={onRemoveCode} />
          </OrderSummary>
        </Panel>
        <Panel>
          <SectionTitle id="checkout-payment-title" number={4}>
            Płatność
          </SectionTitle>
          {noProviders ? (
            <Alert role="status">
              <AlertDescription>Płatności są chwilowo niedostępne. Spróbuj za chwilę.</AlertDescription>
            </Alert>
          ) : (
            <>
              <ProviderChoice providers={providers} value={provider} error={providerError} locked={locked} onChange={onProviderChange} />
              {/* A running request blocks with `aria-disabled`, not `disabled`: a disabled button loses the keyboard focus.
                  No delivery method to choose is a lasting state, not a request, and keeps `disabled`. The button submits
                  the form of the contact through `form`, after the summary and the payment like in the template. */}
              <Button
                id={SUBMIT_ID}
                type="submit"
                form={FORM_ID}
                size="lg"
                className="mt-6 w-full"
                disabled={offersNoMethods(cart)}
                aria-disabled={locked || code.busy || stale !== null ? true : undefined}
              >
                <Lock aria-hidden strokeWidth={1.75} />
                Zamawiam z obowiązkiem zapłaty
              </Button>
            </>
          )}
        </Panel>
      </aside>
    </div>
  );
}

/** The title of a step of the checkout as the template: the number in a marker, then the title (22/600). */
function SectionTitle({ id, number, children }: { id: string; number: number; children: ReactNode }) {
  return (
    <div className="mb-5 flex items-center gap-3">
      <span aria-hidden className="inline-flex size-8 shrink-0 items-center justify-center rounded-full bg-muted text-sm leading-none font-bold text-soft-foreground">
        {number}
      </span>
      <h2 id={id} className="text-[1.375rem] leading-[1.25] font-semibold tracking-[-0.02em]">
        {children}
      </h2>
    </div>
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
      className="flex flex-col gap-2.5"
    >
      <span id="checkout-provider-label" className="sr-only">
        Sposób płatności
      </span>
      {providers.map(({ code, name }) => (
        <Label key={code} htmlFor={`${PROVIDER_ID_PREFIX}${code}`} className={cn(RADIO_CARD, locked && BLOCKED_CHOICE)}>
          <input
            id={`${PROVIDER_ID_PREFIX}${code}`}
            type="radio"
            form={FORM_ID}
            name="provider"
            value={code}
            checked={value === code}
            onChange={() => onChange(code)}
            {...blockedRadio(locked)}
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
      className="flex min-w-0 flex-col gap-3"
    >
      <legend className="sr-only">Sposób dostawy</legend>
      {options.map((option) => (
        <Label
          key={option.methodId}
          htmlFor={`${DELIVERY_ID_PREFIX}${option.methodId}`}
          className={cn(RADIO_CARD, "items-start", locked && BLOCKED_CHOICE)}
        >
          <input
            id={`${DELIVERY_ID_PREFIX}${option.methodId}`}
            type="radio"
            form={FORM_ID}
            name="deliveryMethod"
            required
            value={option.methodId}
            checked={value === option.methodId}
            onChange={() => onChange(option.methodId)}
            {...blockedRadio(locked)}
            className={cn(RADIO, "mt-0.5")}
          />
          <span className="flex min-w-0 flex-1 flex-col gap-0.5">
            <span className="flex flex-wrap justify-between gap-x-4">
              <span className="wrap-anywhere">{option.name}</span>
              <span className="font-medium tabular-nums">{option.costGross === 0 ? "Darmowa" : formatPrice(option.costGross, currency)}</span>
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
  required,
  errors,
  locked,
  onChange,
}: {
  billing: Billing;
  /** A pickup point: the details are required, without the checkbox (D12). */
  required: boolean;
  errors: Partial<Record<BillingField, string>>;
  locked: boolean;
  onChange: (patch: Partial<Billing>) => void;
}) {
  if (required) {
    return (
      <div className="flex flex-col gap-4">
        <p className="text-sm text-muted-foreground">Przy odbiorze w punkcie podaj dane do faktury.</p>
        <BillingFields idPrefix={BILLING_ID_PREFIX} billing={billing} errors={errors} locked={locked} onChange={onChange} />
      </div>
    );
  }
  return (
    <div className="flex flex-col gap-4">
      <Label htmlFor={BILLING_WANTED_ID} className={cn("min-h-11 cursor-pointer gap-2.5 text-ui font-normal", locked && BLOCKED_CHOICE)}>
        <input
          id={BILLING_WANTED_ID}
          type="checkbox"
          checked={billing.wanted}
          onChange={(event) => onChange({ wanted: event.target.checked })}
          // Locked: `aria-disabled` keeps the focus; the change is ignored, so the controlled box stays as it was.
          aria-disabled={locked ? true : undefined}
          className="size-[1.125rem] shrink-0 accent-primary"
        />
        Inne dane do faktury
      </Label>
      {billing.wanted ? <BillingFields idPrefix={BILLING_ID_PREFIX} billing={billing} errors={errors} locked={locked} onChange={onChange} /> : null}
    </div>
  );
}

/** The field of the page a violation of the API belongs to, when it is one of the details for the invoice shown. */
function billingFieldOf(path: string, billing: Billing, required: boolean): BillingField | null {
  if (!(billing.wanted || required) || !path.startsWith(BILLING_PATH)) return null;
  const field = path.slice(BILLING_PATH.length);
  return billingFocusOrder(billing).find((candidate) => candidate === field) ?? null;
}

/** What the order sends: nothing when other details are not wanted; a person sends no NIP. Texts as typed. */
function billingInput(billing: Billing, required: boolean): BillingDetailsInput | null {
  return billing.wanted || required ? billingInputOf(billing) : null;
}

/** The saved addresses of the account: choosing one fills the name, the phone and the address. */
/** The saved address the form holds unchanged, if any. */
function savedAddressOf(addresses: SavedAddress[], form: Form): SavedAddress | undefined {
  return addresses.find(
    (address) => address.fullName === form.fullName && address.phone === form.phone && address.street === form.street && address.postalCode === form.postalCode && address.city === form.city,
  );
}

function SavedAddressChoice({ addresses, form, locked, onChoose, onOther }: { addresses: SavedAddress[]; form: Form; locked: boolean; onChoose: (address: SavedAddress) => void; onOther: () => void }) {
  const current = savedAddressOf(addresses, form);
  return (
    <div className="mb-5 flex flex-col gap-1.5">
      <Label htmlFor={SAVED_ADDRESS_ID}>Zapisany adres</Label>
      <select
        id={SAVED_ADDRESS_ID}
        value={current?.id ?? ""}
        aria-disabled={locked ? true : undefined}
        onChange={(event) => {
          const chosen = addresses.find((address) => address.id === event.target.value);
          if (chosen) onChoose(chosen);
          else onOther();
        }}
        className={cn("h-12 w-full rounded-md border border-input bg-card px-3.5 text-ui", BLOCKED_FIELD)}
      >
        <option value="">Inny adres</option>
        {addresses.map((address) => (
          <option key={address.id} value={address.id}>
            {address.street}, {address.city}
          </option>
        ))}
      </select>
    </div>
  );
}

/**
 * The pickup point of the order: a search by the postal code or the city (`GET /api/pickup-points`) and the found points
 * as buttons. A chosen point folds the search into its summary with „Zmień punkt”, which opens the search again. Enter
 * in the search searches instead of placing the order.
 */
function PickupPointChoice({
  point,
  error,
  locked,
  onChoose,
  moveFocusTo,
}: {
  point: PickupPoint | null;
  error: string | null;
  locked: boolean;
  onChoose: (point: PickupPoint) => void;
  moveFocusTo: (id: string) => void;
}) {
  const [query, setQuery] = useState("");
  const [found, setFound] = useState<PickupPoint[] | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [changing, setChanging] = useState(false);

  async function search() {
    if (busy || locked) return;
    setBusy(true);
    setMessage(null);
    const result = await searchPickupPoints(query.trim());
    setBusy(false);
    if (result.status === "ok") {
      setFound(result.items);
      setMessage(result.items.length === 0 ? "Nie znaleźliśmy punktów. Sprawdź kod pocztowy albo miejscowość." : `Znaleziono punktów: ${result.items.length}.`);
    } else {
      setFound(null);
      setMessage(result.status === "invalid" ? result.message : "Nie udało się wyszukać punktów. Spróbuj ponownie.");
    }
  }

  function choose(candidate: PickupPoint) {
    if (locked) return;
    onChoose(candidate);
    setChanging(false);
    moveFocusTo(POINT_CHOSEN_ID);
  }

  function change() {
    if (locked) return;
    setChanging(true);
    moveFocusTo(POINT_QUERY_ID);
  }

  const shownError = error ?? null;
  const searching = point === null || changing;
  return (
    <div className="mt-5 flex flex-col gap-4">
      {point !== null ? (
        <div className="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-border p-4 text-ui">
          <div id={POINT_CHOSEN_ID} tabIndex={-1} className="min-w-0 wrap-anywhere" data-testid="checkout-pickup-chosen">
            <p className="font-semibold">Wybrany punkt: {point.name}</p>
            <p className="text-muted-foreground">
              {point.street}, {point.postalCode} {point.city}
            </p>
            <p className="text-sm text-muted-foreground">{point.openingHours}</p>
          </div>
          {searching ? null : (
            <Button type="button" variant="outline" size="sm" aria-disabled={locked ? true : undefined} onClick={change}>
              Zmień punkt
            </Button>
          )}
        </div>
      ) : null}
      {searching ? (
        <>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor={POINT_QUERY_ID}>Punkt odbioru: kod pocztowy albo miejscowość</Label>
            <div className="flex gap-2">
              <Input
                id={POINT_QUERY_ID}
                value={query}
                readOnly={locked}
                aria-disabled={locked ? true : undefined}
                aria-invalid={shownError ? true : undefined}
                aria-describedby={shownError ? POINT_ERROR_ID : undefined}
                className={BLOCKED_FIELD}
                onChange={(event) => setQuery(event.target.value)}
                onKeyDown={(event) => {
                  if (event.key === "Enter") {
                    event.preventDefault();
                    void search();
                  }
                }}
              />
              <Button type="button" variant="outline" aria-label="Szukaj punktów odbioru" aria-disabled={busy || locked ? true : undefined} onClick={() => void search()}>
                Szukaj
              </Button>
            </div>
            {shownError ? (
              <p id={POINT_ERROR_ID} className="text-sm text-destructive">
                {shownError}
              </p>
            ) : null}
          </div>
          <p role="status" className="text-sm text-muted-foreground empty:hidden">
            {busy ? "Szukamy punktów…" : (message ?? "")}
          </p>
          {found !== null && found.length > 0 ? (
            <ul aria-label="Znalezione punkty odbioru" className="flex min-w-0 flex-col gap-2.5">
              {found.map((candidate) => (
                <li key={candidate.id}>
                  <button
                    type="button"
                    aria-disabled={locked ? true : undefined}
                    aria-current={point?.id === candidate.id ? true : undefined}
                    onClick={() => choose(candidate)}
                    className={cn(RADIO_CARD, "w-full flex-col items-start gap-0.5 text-left", locked && BLOCKED_CHOICE)}
                  >
                    {/* The name of a demo point may carry its code already: the code is not said twice. */}
                    <span className="font-semibold wrap-anywhere">{candidate.name.includes(candidate.code) ? candidate.name : `${candidate.name} (${candidate.code})`}</span>{" "}
                    <span className="text-sm font-normal text-muted-foreground wrap-anywhere">
                      {candidate.street}, {candidate.postalCode} {candidate.city} · {candidate.openingHours}
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          ) : null}
        </>
      ) : null}
    </div>
  );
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
    <div id={CODE_SECTION_ID} className="mt-5 flex flex-col gap-2">
      <div data-testid="checkout-code-status" role="status" className="sr-only">
        {state.status}
      </div>
      {state.applied ? (
        <Button id={CODE_REMOVE_ID} type="button" variant="outline" className="self-start" aria-disabled={buttonsBlocked} onClick={onRemove}>
          Usuń kod
        </Button>
      ) : (
        <form noValidate onSubmit={onApply} className="flex flex-col">
          <Label htmlFor={CODE_INPUT_ID} className="mb-2 text-sm font-normal text-muted-foreground">
            Kod rabatowy
          </Label>
          {/* The template's `input-group`: the field and the dark button joined. */}
          <div className="flex items-stretch">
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
              className={cn("h-10 min-w-0 flex-1 rounded-r-none focus-visible:relative focus-visible:z-10", BLOCKED_FIELD)}
              onChange={(event) => onInput(event.target.value)}
            />
            <Button type="submit" variant="dark" size="sm" className="rounded-l-none" aria-disabled={buttonsBlocked} aria-busy={state.busy || undefined}>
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
 * total to pay is `totalGross` of the chosen option, and without a choice the summary asks for one instead. With the
 * chosen method another combination of the cart promotions and the code may win (R13): the rows of the cart discount,
 * the code and the free delivery are those of the chosen option, before a choice those of the cart.
 */
function OrderSummary({
  cart,
  codeApplied,
  delivery,
  status,
  children,
}: {
  cart: CartView;
  /** Whether the summary was priced with a code the customer keeps (applied, or valid and used by another method). */
  codeApplied: boolean;
  delivery: DeliveryOption | null;
  status: string;
  /** The code and the choice of the delivery, between the lines and the rows of the totals as in the template. */
  children: ReactNode;
}) {
  const offersDelivery = (cart.delivery?.options.length ?? 0) > 0;
  const cartPromotion = delivery === null ? cart.cartPromotion : delivery.cartPromotion;
  const freeDelivery = delivery === null ? cart.freeDelivery : delivery.freeDelivery;
  const code = cart.discount?.status === "applied" || codeApplied ? (cart.discount?.code ?? null) : null;
  const codeDiscountGross = code === null ? null : delivery !== null ? delivery.codeDiscountGross : cart.discount?.status === "applied" ? cart.discount.amountGross : null;
  return (
    <section aria-label="Podsumowanie zamówienia">
      <div data-testid="checkout-summary-status" role="status" className="sr-only">
        {status}
      </div>
      <ul className="mt-5 flex flex-col">
        {cart.lines.map((line) => (
          <li key={line.variantId} className="grid grid-cols-[4rem_minmax(0,1fr)_auto] items-center gap-4 py-3.5 first:pt-0">
            <span className="relative block aspect-square rounded-md bg-product">
              {line.product ? <ProductPhoto image={line.product.image} sizes={PHOTO_SIZES} className="rounded-[inherit] mix-blend-multiply" /> : null}
              <span
                data-testid="checkout-line-quantity"
                className="absolute -top-1.5 -right-1.5 grid h-[1.375rem] min-w-[1.375rem] place-items-center rounded-full bg-foreground px-[0.3125rem] text-xs font-semibold text-primary-foreground ring-2 ring-soft"
              >
                {line.quantity}
                <span className="sr-only"> szt.</span>
              </span>
            </span>
            {/* A name or a label of the data can be one word longer than the screen: `wrap-anywhere` breaks it. */}
            <div className="flex min-w-0 flex-col wrap-anywhere">
              <span className="leading-[1.35] font-semibold">{line.product?.name}</span>
              {line.product?.variantLabel ? (
                <span data-testid="checkout-line-variant" className="text-sm text-muted-foreground">
                  {line.product.variantLabel}
                </span>
              ) : null}
            </div>
            {line.lineTotal ? (
              <span data-testid="checkout-line-total" className="shrink-0 font-semibold tabular-nums">
                {formatPrice(line.lineTotal.gross, line.lineTotal.currency)}
              </span>
            ) : null}
          </li>
        ))}
      </ul>
      {children}
      <div className="mt-3 text-[0.9375rem]">
        {cartPromotion?.amountGross != null ? (
          <p data-testid="checkout-cart-promotion" className="flex justify-between gap-4 border-b border-border py-3.5 wrap-anywhere">
            <span className="min-w-0">{cartPromotion.name}</span>
            <span className="shrink-0 tabular-nums">−{formatPrice(cartPromotion.amountGross, cart.totals.currency)}</span>
          </p>
        ) : null}
        {code !== null && codeDiscountGross !== null ? (
          <p data-testid="checkout-discount" className="flex justify-between gap-4 border-b border-border py-3.5 wrap-anywhere">
            Kod {code}: −{formatPrice(codeDiscountGross, cart.totals.currency)}
          </p>
        ) : null}
        {code !== null && codeDiscountGross === null ? (
          <p data-testid="checkout-code-unused" className="border-b border-border py-3.5 text-sm text-muted-foreground wrap-anywhere">
            {unusedCodeText(code, delivery)}
          </p>
        ) : null}
        {offersDelivery ? (
          <p className="flex justify-between gap-4 border-b border-border py-3.5">
            <span>
              Dostawa
              {freeDelivery !== null && delivery !== null && delivery.costGross === 0 ? (
                <span data-testid="checkout-free-delivery" className="block text-sm text-muted-foreground wrap-anywhere">
                  {freeDelivery.name}
                </span>
              ) : null}
            </span>
            <span data-testid="checkout-delivery" className="font-semibold">
              {delivery === null ? CHOOSE_DELIVERY_SHORT : delivery.costGross === 0 ? "Darmowa" : formatPrice(delivery.costGross, cart.totals.currency)}
            </span>
          </p>
        ) : null}
        <p className="flex items-baseline justify-between gap-4 pt-3.5 text-ui">
          <span className="font-semibold">Do zapłaty (brutto)</span>
          {/* Until a method is chosen the total is a request, in the size of the rows, not an amount. */}
          <span data-testid="checkout-total" className={cn("text-right text-2xl font-bold tracking-[-0.03em] tabular-nums", offersDelivery && delivery === null && "text-[0.9375rem] font-semibold text-muted-foreground")}>
            {!offersDelivery
              ? formatPrice(cart.totals.gross, cart.totals.currency)
              : delivery === null
                ? CHOOSE_DELIVERY_SHORT
                : formatPrice(delivery.totalGross, cart.totals.currency)}
          </span>
        </p>
      </div>
    </section>
  );
}

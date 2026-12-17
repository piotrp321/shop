// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { subscribeToSession } from "@/account/session-events";
import { type CartView, loadAccountSession, loadAddresses, loadBillingDetails, loadCart, type PickupPoint, type PlaceOrderResult, placeOrder, searchPickupPoints } from "@/api/client";
import { runActions } from "@/cart/cart-actions";
import { subscribeToCartChanges } from "@/cart/events";
import { formatPrice } from "@/catalog/format-price";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { CheckoutPage } from "./CheckoutPage";
import { navigateTo } from "./navigate";
import type { PaymentProvider } from "./payment-api";

vi.mock("@/api/client", () => ({
  loadCart: vi.fn(),
  loadAccountSession: vi.fn(),
  loadBillingDetails: vi.fn(),
  loadAddresses: vi.fn(),
  searchPickupPoints: vi.fn(),
  placeOrder: vi.fn(),
}));
vi.mock("./navigate", () => ({ navigateTo: vi.fn() }));
// The switches are read by the provider of the layout, which is not rendered here; a test sets what it says.
vi.mock("@/components/SiteSwitches", () => ({ useSiteSwitches: vi.fn() }));

const push = vi.fn();
vi.mock("next/navigation", () => ({ useRouter: () => ({ push }) }));

const A = "00000000-0000-4000-8000-00000000000a";
const B = "00000000-0000-4000-8000-00000000000b";
const PRODUCT = "00000000-0000-4000-8000-0000000000f1";
const price = (gross: number) => formatPrice(gross, "PLN");

type Line = CartView["lines"][number];

const line = (variantId: string, name: string, variantLabel: string, quantity: number, lineGross: number, overrides: Partial<Line> = {}): Line => ({
  variantId,
  product: { productId: PRODUCT, name, variantLabel, image: null },
  quantity,
  unitPrice: { gross: lineGross / quantity, currency: "PLN" },
  lineTotal: { gross: lineGross, currency: "PLN" },
  state: "purchasable",
  ...overrides,
});

type DeliveryOption = NonNullable<CartView["delivery"]>["options"][number];

const STANDARD = "00000000-0000-4000-8000-0000000000d1";
const EXPRESS = "00000000-0000-4000-8000-0000000000d2";

/** A delivery option of the API; its `totalGross` is the API's, the page never adds it up. */
const option = (methodId: string, name: string, costGross: number, totalGross: number, overrides: Partial<DeliveryOption> = {}): DeliveryOption => ({
  kind: "courier",
  methodId,
  name,
  description: "Dostawa w 2–3 dni robocze",
  costGross,
  freeFromGross: null,
  missingToFreeGross: null,
  totalGross,
  cartPromotion: null,
  codeDiscountGross: null,
  freeDelivery: null,
  ...overrides,
});

const delivery = (options: DeliveryOption[]): NonNullable<CartView["delivery"]> => ({
  fromGross: options.length === 0 ? null : Math.min(...options.map((o) => o.costGross)),
  missingToFreeGross: null,
  options,
});

/**
 * The view as the API gives it when no method changes the combination of the cart promotions and the code (R13): every
 * option carries the cart discount, the code and the free delivery of the cart.
 */
const asQuoted = (view: CartView): CartView => ({
  ...view,
  delivery: view.delivery && {
    ...view.delivery,
    options: view.delivery.options.map((o) => ({ ...o, cartPromotion: view.cartPromotion, codeDiscountGross: view.discount?.status === "applied" ? view.discount.amountGross : null, freeDelivery: view.freeDelivery })),
  },
});

/**
 * A cart of the API. With a line to buy it has one free delivery method (so the total to pay is `gross`), without one
 * no delivery (`null`), as the API answers.
 */
const cart = (gross = 39998, lines: Line[] = [line(A, "Buty trailowe", "czarne, 42", 2, 39998)], hasExcludedLines = false): CartView => ({
  id: "c1",
  lines,
  totals: { subtotalGross: gross, discountGross: 0, gross, currency: "PLN", itemCount: lines.reduce((sum, l) => sum + l.quantity, 0) },
  hasExcludedLines,
  discount: null,
  cartPromotion: null,
  freeDelivery: null,
  delivery: lines.some((l) => l.state === "purchasable") ? delivery([option(STANDARD, "Kurier standardowy", 0, gross)]) : null,
});

const PROVIDERS: PaymentProvider[] = [
  { code: "demo-transfer", name: "Szybki przelew (demo)" },
  { code: "demo-card", name: "Karta płatnicza (demo)" },
];
const REDIRECT_URL = "http://localhost:8000/payment-simulator/demo-transfer/pay/7d3f0a8e-4a1b-4c55-9f1e-2b3c4d5e6f70";

const SWITCHES_ON = { demoNotice: false, customerAccounts: true, loaded: true };

const JAN = { name: "Jan Kowalski", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" };

const announced: number[] = [];
let unsubscribe: () => void;
let keys: number;

beforeEach(() => {
  vi.mocked(loadCart).mockReset();
  vi.mocked(loadAccountSession).mockReset();
  vi.mocked(loadBillingDetails).mockReset();
  vi.mocked(loadBillingDetails).mockResolvedValue({ status: "not_found" });
  vi.mocked(loadAddresses).mockReset();
  vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [] } });
  vi.mocked(searchPickupPoints).mockReset();
  vi.mocked(placeOrder).mockReset();
  vi.mocked(navigateTo).mockReset();
  vi.mocked(useSiteSwitches).mockReset();
  sessionStorage.clear();
  vi.mocked(useSiteSwitches).mockReturnValue(SWITCHES_ON);
  push.mockReset();
  keys = 0;
  vi.spyOn(crypto, "randomUUID").mockImplementation(() => `00000000-0000-4000-8000-${String(++keys).padStart(12, "0")}` as `${string}-${string}-${string}-${string}-${string}`);
  announced.length = 0;
  unsubscribe = subscribeToCartChanges((count) => announced.push(count));
});

afterEach(() => {
  unsubscribe();
  cleanup();
  vi.restoreAllMocks();
});

const key = (n: number) => `00000000-0000-4000-8000-${String(n).padStart(12, "0")}`;

type PageProps = Parameters<typeof CheckoutPage>[0];

/**
 * Renders the checkout of `view`. Unless `chooseDelivery` is false, the customer then chooses the first delivery method
 * of the cart, as every order needs one.
 */
async function renderCheckout(
  view: CartView = cart(),
  session: { name: string; email: string; buyer: string } | null = null,
  props: PageProps = { providers: PROVIDERS, pendingOrderNumber: null },
  chooseDelivery = true,
) {
  vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: view });
  vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session });
  render(<CheckoutPage {...props} />);
  await readFinished();
  const first = view.delivery?.options[0];
  if (chooseDelivery && first !== undefined && view.lines.length > 0 && !view.hasExcludedLines) {
    fireEvent.click(deliveryRadio(first.name));
  }
}

/**
 * Lets the read of the page finish inside `act`, so that it renders with its effects before the test goes on. The mocked
 * answers settle in microtasks, all before a timer. Not `findBy` of the heading „Kasa”: the page shows it while it loads
 * too, and a read that settles during `findBy` (outside `act`) renders in a task of the React scheduler, which may come
 * after the test reads the page.
 */
const readFinished = () => act(() => new Promise<void>((resolve) => setTimeout(resolve, 0)));

const deliveryGroup = () => screen.getByRole("group", { name: "Sposób dostawy" });
/** The radio of a delivery method; its label starts with the name of the method. */
const deliveryRadio = (name: string) => within(deliveryGroup()).getByRole("radio", { name: new RegExp(`^${name}`) }) as HTMLInputElement;

const field = (label: string) => screen.getByLabelText(label) as HTMLInputElement;
const type = (label: string, value: string) => fireEvent.change(field(label), { target: { value } });
const submitButton = () => screen.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" }) as HTMLButtonElement;

const choose = (name: string) => fireEvent.click(screen.getByRole("radio", { name }));

function fillGuestForm() {
  type("E-mail", "anna.nowak@example.com");
  fillContact("Anna Nowak");
}

function fillContact(fullName?: string) {
  if (fullName !== undefined) type("Imię i nazwisko", fullName);
  type("Telefon", "600 100 200");
  type("Ulica i numer", "ul. Długa 5/3");
  type("Kod pocztowy", "00-950");
  type("Miejscowość", "Warszawa");
  choose("Szybki przelew (demo)");
}

const GUEST_INPUT = {
  email: "anna.nowak@example.com",
  fullName: "Anna Nowak",
  phone: "600 100 200",
  street: "ul. Długa 5/3",
  postalCode: "00-950",
  city: "Warszawa",
  expectedTotalGross: 39998,
  provider: "demo-transfer",
  deliveryMethodId: STANDARD,
  expectedLines: [{ variantId: A, quantity: 2 }],
  buyer: "guest",
};

async function submit(result: PlaceOrderResult) {
  vi.mocked(placeOrder).mockResolvedValueOnce(result);
  await act(async () => {
    fireEvent.click(submitButton());
  });
}

const SUBMIT_FAILED = "Nie udało się złożyć zamówienia. Spróbuj ponownie.";
/** The message of an uncertain result (a network error, 403, 5xx, 503): the order may have been placed. */
const UNCERTAIN_RESULT = "Nie wiemy, czy zamówienie zostało złożone. „Spróbuj ponownie” wyśle to samo zamówienie: jeśli zostało złożone, nie złożymy go drugi raz.";
/** What the same message says of starting again: it may place a second order. */
const START_OVER_WARNING = "„Zacznij od nowa” zaczyna nowe zamówienie: jeśli wcześniejsza próba je złożyła, będzie to drugie zamówienie. Zanim zaczniesz od nowa, sprawdź, czy w poczcie jest potwierdzenie zamówienia.";
/** The texts of the paragraphs of the message above the form. */
const failureParagraphs = () => Array.from(document.getElementById("checkout-failure")?.querySelectorAll("p") ?? [], (node) => node.textContent);
/** A button of the message above the form. */
const inMessage = (name: string) => within(document.getElementById("checkout-failure") ?? document.body).getByRole("button", { name }) as HTMLButtonElement;

/** Clicks a button of the message above the form, the next order answered with `result`. */
async function clickInMessage(name: string, result?: PlaceOrderResult) {
  if (result !== undefined) vi.mocked(placeOrder).mockResolvedValueOnce(result);
  await act(async () => {
    fireEvent.click(inMessage(name));
  });
}

describe("CheckoutPage loading", () => {
  it("says it is loading until the cart and the session arrive", async () => {
    vi.mocked(loadCart).mockReturnValue(new Promise(() => {}));
    vi.mocked(loadAccountSession).mockReturnValue(new Promise(() => {}));
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);

    expect(await screen.findByText("Wczytywanie…")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
  });

  it("has one status region from the first render, the same node through loading and content", async () => {
    let answer: (result: Awaited<ReturnType<typeof loadCart>>) => void = () => {};
    vi.mocked(loadCart).mockReturnValue(new Promise((resolve) => (answer = resolve)));
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);

    const region = screen.getByTestId("checkout-status");
    expect(region.getAttribute("role")).toBe("status");
    expect(region.textContent).toBe("Wczytywanie…");
    expect(screen.getAllByText("Wczytywanie…")).toHaveLength(1);

    await act(async () => answer({ status: "ok", data: cart(0, []) }));

    expect(screen.getByText("Twój koszyk jest pusty.")).toBeTruthy();
    expect(screen.getByTestId("checkout-status")).toBe(region);
    expect(region.isConnected).toBe(true);
    expect(region.textContent).toBe("");
  });

  it("reads the cart only after the actions given on a cart page of the tab are sent, loading till then", async () => {
    // A change given on the cart page while the navigation to the checkout was on its way (the loop of that page goes on
    // after it is left).
    let sent: () => void = () => {};
    runActions(() => new Promise<void>((resolve) => (sent = resolve)));
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: cart() });
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    await act(async () => {});

    expect(loadCart).not.toHaveBeenCalled();
    expect(screen.getByTestId("checkout-status").textContent).toBe("Wczytywanie…");
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();

    await act(async () => sent());

    expect(loadCart).toHaveBeenCalledTimes(1);
    expect(screen.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeTruthy();
  });

  it("reads the cart at once when the actions of the cart page were dropped or failed", async () => {
    runActions(() => Promise.reject(new Error("the session expired")));
    vi.mocked(loadCart).mockResolvedValue({ status: "unauthorized" });
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    await act(async () => {});

    expect(loadCart).toHaveBeenCalledTimes(1);
    expect(screen.getByText(/Twoja sesja wygasła/)).toBeTruthy();
  });

  it("reads the cart at once without actions of a cart page", async () => {
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: cart() });
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    await act(async () => {});

    expect(loadCart).toHaveBeenCalledTimes(1);
    expect(screen.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeTruthy();
  });

  it.each([
    ["the cart", () => vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" })],
    ["the session", () => vi.mocked(loadAccountSession).mockResolvedValueOnce({ status: "unavailable" })],
  ])("keeps the retry button on the screen while it reads again when %s cannot be loaded", async (_name, fail) => {
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: cart() });
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
    fail();
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    expect(await screen.findByRole("alert")).toBeTruthy();
    expect(screen.getByRole("alert").textContent).toBe("Nie udało się wczytać kasy");
    const region = screen.getByTestId("checkout-status");
    expect(region.textContent).toBe("");

    // The second read is held back.
    let answer: (result: Awaited<ReturnType<typeof loadCart>>) => void = () => {};
    vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    const button = screen.getByRole("button", { name: "Spróbuj ponownie" });
    button.focus();
    fireEvent.click(button);
    await act(async () => {});

    expect(button.isConnected).toBe(true);
    expect(button.getAttribute("aria-disabled")).toBe("true");
    expect((button as HTMLButtonElement).disabled).toBe(false);
    expect(document.activeElement).toBe(button);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(region.textContent).toBe("Wczytywanie…");
    const reads = vi.mocked(loadCart).mock.calls.length;
    fireEvent.click(button);
    await act(async () => {});
    expect(vi.mocked(loadCart).mock.calls.length).toBe(reads);

    await act(async () => answer({ status: "ok", data: cart() }));

    expect(screen.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeTruthy();
    expect(screen.getByTestId("checkout-status")).toBe(region);
    expect(region.textContent).toBe("");
    expect(document.activeElement).toBe(screen.getByRole("heading", { level: 1, name: "Kasa" }));
  });

  it("shows the message again and keeps the focus on the button when the second read fails too", async () => {
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" });
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    await screen.findByRole("alert");

    let answer: (result: Awaited<ReturnType<typeof loadCart>>) => void = () => {};
    vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    const button = screen.getByRole("button", { name: "Spróbuj ponownie" });
    button.focus();
    fireEvent.click(button);
    await act(async () => {});
    expect(screen.queryByRole("alert")).toBeNull();

    await act(async () => answer({ status: "failed" }));

    expect(screen.getByRole("alert").textContent).toBe("Nie udało się wczytać kasy");
    expect(screen.getByTestId("checkout-status").textContent).toBe("");
    expect(button.isConnected).toBe(true);
    expect(button.getAttribute("aria-disabled")).toBeNull();
    expect(document.activeElement).toBe(button);
  });

  it("puts the focus back on the retry button when it was lost during the failed read", async () => {
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" });
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    await screen.findByRole("alert");

    let answer: (result: Awaited<ReturnType<typeof loadCart>>) => void = () => {};
    vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    const button = screen.getByRole("button", { name: "Spróbuj ponownie" });
    button.focus();
    fireEvent.click(button);
    await act(async () => {});
    button.blur();
    expect(document.activeElement).toBe(document.body);

    await act(async () => answer({ status: "failed" }));

    expect(document.activeElement).toBe(button);
  });

  it("says the session expired when the cart answers 401", async () => {
    vi.mocked(loadCart).mockResolvedValue({ status: "unauthorized" });
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: JAN });
    render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);

    expect(await screen.findByText(/Twoja sesja wygasła\. Zaloguj się ponownie\./)).toBeTruthy();
    expect(screen.getByRole("link", { name: "Zaloguj się" }).getAttribute("href")).toBe("/auth/login?returnTo=%2Fcheckout");
  });
});

describe("CheckoutPage content", () => {
  it("shows the summary of the API: lines with name, variant, quantity and value, and the gross total", async () => {
    await renderCheckout(
      cart(12345, [line(A, "Buty trailowe", "czarne, 42", 2, 39998), line(B, "Baton energetyczny", "", 1, 899)]),
    );

    const summary = screen.getByRole("region", { name: "Podsumowanie zamówienia" });
    const rows = within(summary).getAllByRole("listitem");
    expect(rows).toHaveLength(2);
    expect(within(rows[0]).getByText("Buty trailowe")).toBeTruthy();
    expect(within(rows[0]).getByText("czarne, 42")).toBeTruthy();
    expect(within(rows[0]).getByTestId("checkout-line-quantity").textContent).toBe("2 szt.");
    expect(within(rows[0]).getByTestId("checkout-line-total").textContent).toBe(price(39998));
    expect(within(rows[1]).getByText("Baton energetyczny")).toBeTruthy();
    expect(within(rows[1]).queryByTestId("checkout-line-variant")).toBeNull();
    // Nothing is computed: the total is the one of the API, even when it is not the sum of the lines.
    expect(screen.getByTestId("checkout-total").textContent).toBe(price(12345));
  });

  it("asks a guest for the e-mail and offers the login that comes back to the checkout", async () => {
    await renderCheckout();

    expect(field("E-mail").value).toBe("");
    expect(field("Imię i nazwisko").value).toBe("");
    for (const label of ["Telefon", "Ulica i numer", "Kod pocztowy", "Miejscowość"]) {
      expect(field(label)).toBeTruthy();
    }
    expect(screen.getByRole("link", { name: "Zaloguj się" }).getAttribute("href")).toBe("/auth/login?returnTo=%2Fcheckout");
    expect(submitButton().disabled).toBe(false);
  });

  it("offers the login of a guest only after the switches are read, and only with the accounts on", async () => {
    // The read of /api/site is under way.
    vi.mocked(useSiteSwitches).mockReturnValue({ demoNotice: false, customerAccounts: true, loaded: false });
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: cart() });
    vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
    const { rerender } = render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    await readFinished();
    expect(field("E-mail")).toBeTruthy();
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();

    // The answer: the accounts are off.
    vi.mocked(useSiteSwitches).mockReturnValue({ demoNotice: false, customerAccounts: false, loaded: true });
    rerender(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    expect(field("E-mail")).toBeTruthy();
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();
    expect(screen.queryByText("Masz konto?")).toBeNull();

    // The accounts are on.
    vi.mocked(useSiteSwitches).mockReturnValue(SWITCHES_ON);
    rerender(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
    expect(screen.getByRole("link", { name: "Zaloguj się" }).getAttribute("href")).toBe("/auth/login?returnTo=%2Fcheckout");
  });

  it("shows a customer the e-mail of the account as text and fills the name in from the account", async () => {
    await renderCheckout(cart(), JAN);

    expect(screen.queryByLabelText("E-mail")).toBeNull();
    expect(screen.getByTestId("account-email").textContent).toBe("jan.kowalski@example.com");
    expect(field("Imię i nazwisko").value).toBe("Jan Kowalski");
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();
  });

  it.each([
    ["a guest", null],
    ["a customer", JAN],
  ])("tells %s not to give real data, linking the privacy policy in a new tab", async (_who, session) => {
    await renderCheckout(cart(), session);

    const notice = screen.getByTestId("checkout-privacy-notice");
    expect(notice.textContent).toContain("To demo: nie podawaj prawdziwych danych.");
    const link = within(notice).getByRole("link", { name: /^Polityka prywatności\s*\(otwiera się w nowej karcie\)$/ });
    expect(link.getAttribute("href")).toBe("/polityka-prywatnosci");
    expect(link.getAttribute("target")).toBe("_blank");
    expect(link.getAttribute("rel")).toBe("noopener noreferrer");
    // Above the personal data: before the first field of the form.
    const firstField = field("Imię i nazwisko");
    expect(notice.compareDocumentPosition(firstField) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it("does not fill the name in with the e-mail of an account without a name", async () => {
    await renderCheckout(cart(), { ...JAN, name: JAN.email });

    expect(field("Imię i nazwisko").value).toBe("");
  });

  it("shows an empty cart with a link back to the shop instead of the form", async () => {
    await renderCheckout(cart(0, []));

    expect(screen.getByText("Twój koszyk jest pusty.")).toBeTruthy();
    expect(screen.getByRole("link", { name: "Wróć do sklepu" }).getAttribute("href")).toBe("/");
    expect(screen.queryByRole("link", { name: "Przejdź do koszyka" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
    expect(screen.queryByLabelText("Telefon")).toBeNull();
  });

  it("shows a cart with lines that cannot be bought with a link to the cart instead of the form", async () => {
    await renderCheckout(
      cart(1000, [line(A, "Buty trailowe", "", 1, 1000), line(B, "Baton", "", 1, 0, { state: "no_price", unitPrice: null, lineTotal: null })], true),
    );

    expect(screen.getByText("Część pozycji w koszyku nie może zostać kupiona. Usuń albo popraw oznaczone pozycje.")).toBeTruthy();
    expect(screen.getByRole("link", { name: "Przejdź do koszyka" }).getAttribute("href")).toBe("/cart");
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
  });
});

describe("CheckoutPage placing the order", () => {
  it("sends the form of a guest with the total it showed and the key made on entry, then goes to the confirmation", async () => {
    await renderCheckout();
    fillGuestForm();
    const current = key(keys);
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });

    expect(placeOrder).toHaveBeenCalledWith(GUEST_INPUT, current);
    expect(announced).toEqual([0]);
    expect(push).toHaveBeenCalledWith("/checkout/confirmation");
  });

  it("sends a customer's form without an e-mail", async () => {
    await renderCheckout(cart(), JAN);
    fillContact();
    await submit({ status: "ok", number: "R-100002", redirectUrl: null });

    expect(placeOrder).toHaveBeenCalledWith(
      {
        fullName: "Jan Kowalski",
        phone: "600 100 200",
        street: "ul. Długa 5/3",
        postalCode: "00-950",
        city: "Warszawa",
        expectedTotalGross: 39998,
        provider: "demo-transfer",
        deliveryMethodId: STANDARD,
        expectedLines: [{ variantId: A, quantity: 2 }],
        buyer: JAN.buyer,
      },
      expect.any(String),
    );
    expect(push).toHaveBeenCalledWith("/checkout/confirmation");
  });

  it("sends the lines of the summary it showed as the expected lines, in the order of the summary, and nothing else of them", async () => {
    const lines = [line(B, "Czapka", "", 1, 4999), line(A, "Buty trailowe", "czarne, 42", 2, 39998)];
    await renderCheckout(cart(44997, lines));
    fillGuestForm();
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });

    expect(vi.mocked(placeOrder).mock.calls[0][0].expectedLines).toEqual([
      { variantId: B, quantity: 1 },
      { variantId: A, quantity: 2 },
    ]);
  });

  it("locks the button while the request runs: aria-disabled, not disabled, and a second click orders nothing", async () => {
    await renderCheckout();
    fillGuestForm();
    let answer: (result: PlaceOrderResult) => void = () => {};
    vi.mocked(placeOrder).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    await act(async () => {
      fireEvent.click(submitButton());
    });

    expect(submitButton().getAttribute("aria-disabled")).toBe("true");
    expect(submitButton().disabled).toBe(false);
    fireEvent.click(submitButton());
    expect(placeOrder).toHaveBeenCalledTimes(1);

    await act(async () => answer({ status: "rate_limited" }));
    expect(submitButton().getAttribute("aria-disabled")).toBeNull();
    expect(submitButton().disabled).toBe(false);
  });

  it("uses the key made on entry and the same key again on a retry after an uncertain result", async () => {
    await renderCheckout();
    const entryKey = key(keys);
    fillGuestForm();
    const formKey = key(keys);
    expect(formKey).not.toBe(entryKey);

    await submit({ status: "failed" });
    expect(failureParagraphs()[0]).toBe(UNCERTAIN_RESULT);
    await clickInMessage("Spróbuj ponownie", { status: "ok", number: "R-100001", redirectUrl: null });

    const used = vi.mocked(placeOrder).mock.calls.map((call) => call[1]);
    expect(used).toEqual([formKey, formKey]);
  });

  it("makes a new key when the form changes", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({ status: "rate_limited" });
    type("Telefon", "600 100 201");
    await submit({ status: "rate_limited" });

    const [first, second] = vi.mocked(placeOrder).mock.calls.map((call) => call[1]);
    expect(second).not.toBe(first);
    expect(vi.mocked(placeOrder).mock.calls[1][0].phone).toBe("600 100 201");
  });

  it("shows the messages of a 422 at their fields and keeps the key", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({
      status: "invalid",
      violations: [
        { propertyPath: "phone", title: "Podaj 9-cyfrowy numer telefonu." },
        { propertyPath: "postalCode", title: "Podaj kod pocztowy w formacie 00-000." },
      ],
    });

    expect(field("Telefon").getAttribute("aria-invalid")).toBe("true");
    expect(screen.getByText("Podaj 9-cyfrowy numer telefonu.").id).toBe(field("Telefon").getAttribute("aria-describedby"));
    expect(field("Kod pocztowy").getAttribute("aria-invalid")).toBe("true");
    expect(screen.getByText("Podaj kod pocztowy w formacie 00-000.")).toBeTruthy();
    expect(field("Miejscowość").getAttribute("aria-invalid")).toBeNull();
    expect(field("Telefon").value).toBe("600 100 200");
  });

  it("moves the focus to the first wrong field, in the order of the form, after a 422 of fields", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({
      status: "invalid",
      violations: [
        { propertyPath: "postalCode", title: "Podaj kod pocztowy w formacie 00-000." },
        { propertyPath: "phone", title: "Podaj 9-cyfrowy numer telefonu." },
      ],
    });

    expect(document.activeElement).toBe(field("Telefon"));
  });

  it.each<[string, PlaceOrderResult]>([
    ["a 422 that names no field", { status: "invalid", detail: "Nieprawidłowe dane.", violations: [] }],
    ["a 409", { status: "conflict", reason: "cart_empty", detail: "Koszyk jest pusty." }],
    ["a 404", { status: "not_found" }],
    ["a 401", { status: "unauthorized" }],
    ["a failure", { status: "failed" }],
  ])("moves the focus from the button to the message after %s", async (_name, result) => {
    await renderCheckout();
    fillGuestForm();
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: cart() });
    submitButton().focus();
    await submit(result);

    const alert = screen.getByRole("alert");
    expect(alert.getAttribute("tabindex")).toBe("-1");
    expect(document.activeElement).toBe(alert);
  });

  it("shows a 422 that names no field of the form in the message", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({ status: "invalid", detail: "Nieprawidłowe dane.", violations: [] });

    expect(screen.getByRole("alert").textContent).toContain("Nieprawidłowe dane.");
  });

  it.each<[string, "cart_empty" | "guest_order_too_large" | "cart_not_orderable" | "insufficient_stock", string]>([
    ["CartEmpty", "cart_empty", "Koszyk jest pusty."],
    ["GuestOrderTooLarge", "guest_order_too_large", "Zamówienie bez konta może mieć najwyżej 10 różnych produktów, po 10 sztuk każdego. Zmniejsz ilości w koszyku."],
    ["CartNotOrderable", "cart_not_orderable", "Część pozycji w koszyku nie może zostać kupiona. Sprawdź koszyk."],
    ["InsufficientStockForOrder", "insufficient_stock", "Nie mamy już tylu sztuk części produktów. Sprawdź koszyk."],
  ])("on a 409 %s shows the detail with a link back to the cart, keeps the form and the key, and does not order again by itself", async (_name, reason, detail) => {
    await renderCheckout();
    fillGuestForm();
    const used = key(keys);
    await submit({ status: "conflict", reason, detail });
    await act(async () => {});

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain(detail);
    expect(within(alert).getByRole("link", { name: "Wróć do koszyka" }).getAttribute("href")).toBe("/cart");
    expect(field("Telefon").value).toBe("600 100 200");
    expect(push).not.toHaveBeenCalled();
    expect(placeOrder).toHaveBeenCalledTimes(1);

    await submit({ status: "rate_limited" });
    expect(vi.mocked(placeOrder).mock.calls.map((call) => call[1])).toEqual([used, used]);
  });

  it("on a 409 that empties the cart shows the detail and the message of the summary instead of the form, with one link back to the shop", async () => {
    await renderCheckout();
    fillGuestForm();
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: cart(0, []) });
    await submit({ status: "conflict", reason: "cart_empty", detail: "Koszyk jest pusty." });

    expect(screen.getByRole("alert").textContent).toBe("Koszyk jest pusty.");
    expect(screen.getByText("Twój koszyk jest pusty.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
    expect(screen.queryAllByRole("link", { name: /koszyka/ })).toHaveLength(0);
    expect(screen.getAllByRole("link", { name: "Wróć do sklepu" })).toHaveLength(1);
    expect(announced).toEqual([0]);
  });

  it.each<["cart_not_orderable" | "insufficient_stock", string]>([
    ["cart_not_orderable", "Część pozycji w koszyku nie może zostać kupiona. Sprawdź koszyk."],
    ["insufficient_stock", "Nie mamy już tylu sztuk części produktów. Sprawdź koszyk."],
  ])("on a 409 %s whose reloaded cart has excluded lines shows the detail and the message of the summary instead of the form, with one link to the cart", async (reason, detail) => {
    await renderCheckout();
    fillGuestForm();
    const excluded = cart(1000, [line(A, "Buty", "", 1, 1000), line(B, "Baton", "", 1, 0, { state: "no_price", unitPrice: null, lineTotal: null })], true);
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: excluded });
    await submit({ status: "conflict", reason, detail });
    await act(async () => {});

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toBe(detail);
    expect(within(alert).queryByRole("link")).toBeNull();
    expect(screen.getByText("Część pozycji w koszyku nie może zostać kupiona. Usuń albo popraw oznaczone pozycje.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
    expect(screen.getAllByRole("link", { name: /koszyka/ })).toHaveLength(1);
  });

  it("on a 409 of a reused key shows the detail without a link, keeps the form and orders with a new key on the next click", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({ status: "conflict", reason: "key_reused", detail: "Ten klucz żądania był już użyty dla innego zamówienia." });
    await act(async () => {});

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain("Ten klucz żądania był już użyty dla innego zamówienia.");
    expect(within(alert).queryByRole("link")).toBeNull();
    expect(field("E-mail").value).toBe("anna.nowak@example.com");
    expect(placeOrder).toHaveBeenCalledTimes(1);

    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const [first, second] = vi.mocked(placeOrder).mock.calls;
    expect(second[1]).not.toBe(first[1]);
    expect(second[0]).toEqual(first[0]);
    expect(push).toHaveBeenCalledWith("/checkout/confirmation");
  });

  it("on a 409 of too many unpaid orders shows the detail without a link, keeps the form and the key, and does not order again by itself", async () => {
    const detail = "Nie możemy teraz przyjąć kolejnego zamówienia, bo z tych danych albo z tej sieci czeka już kilka nieopłaconych. Spróbuj ponownie za ok. 35 minut.";
    await renderCheckout();
    fillGuestForm();
    const used = key(keys);
    const reads = vi.mocked(loadCart).mock.calls.length;
    await submit({ status: "conflict", reason: "too_many_unpaid_orders", detail });
    await act(async () => {});

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toBe(detail);
    expect(within(alert).queryByRole("link")).toBeNull();
    expect(document.activeElement).toBe(alert);
    expect(field("E-mail").value).toBe("anna.nowak@example.com");
    expect(screen.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeTruthy();
    expect(vi.mocked(loadCart).mock.calls.length).toBe(reads);
    expect(push).not.toHaveBeenCalled();
    expect(placeOrder).toHaveBeenCalledTimes(1);

    await submit({ status: "rate_limited" });
    expect(vi.mocked(placeOrder).mock.calls.map((call) => call[1])).toEqual([used, used]);
  });

  it.each<[string, string | undefined, string]>([
    ["with a detail", "Coś poszło nie tak.", "Coś poszło nie tak."],
    ["without a detail", undefined, SUBMIT_FAILED],
  ])("on a 409 the cart has to fix (insufficient stock) %s shows the text with a link back to the cart and keeps the key; it does not order again by itself", async (_name, detail, shown) => {
    await renderCheckout();
    fillGuestForm();
    const used = key(keys);
    await submit({ status: "conflict", reason: "insufficient_stock", detail });
    await act(async () => {});

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain(shown);
    expect(within(alert).getByRole("link", { name: "Wróć do koszyka" }).getAttribute("href")).toBe("/cart");
    expect(field("Telefon").value).toBe("600 100 200");
    expect(placeOrder).toHaveBeenCalledTimes(1);

    await submit({ status: "rate_limited" });
    expect(vi.mocked(placeOrder).mock.calls.map((call) => call[1])).toEqual([used, used]);
  });

  it("on a 404 says the cart is gone, with a link to the store", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({ status: "not_found", detail: "Koszyk nie jest już dostępny." });

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain("Koszyk nie jest już dostępny.");
    expect(within(alert).getByRole("link", { name: "Wróć do sklepu" }).getAttribute("href")).toBe("/");
  });

  it("on a 401 says the session expired, with a login that comes back to the checkout, instead of the form (#902)", async () => {
    await renderCheckout(cart(), JAN);
    fillContact();
    await submit({ status: "unauthorized" });

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain("Twoja sesja wygasła. Zaloguj się ponownie.");
    expect(within(alert).getByRole("link", { name: "Zaloguj się" }).getAttribute("href")).toBe("/auth/login?returnTo=%2Fcheckout");
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
    expect(screen.queryByTestId("account-email")).toBeNull();
  });

  it("on a 429 of the limit of the code attempts says the order passes without the code", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({ status: "rate_limited", discountCode: true });

    expect(screen.getByRole("alert").textContent).toBe("Zbyt wiele prób użycia kodu rabatowego. Usuń kod albo spróbuj ponownie za kilka minut.");
    expect(submitButton().disabled).toBe(false);
  });

  it("on a 429 says there were too many attempts, keeps the form and orders with the same key on the next click", async () => {
    await renderCheckout();
    fillGuestForm();
    const formKey = key(keys);
    await submit({ status: "rate_limited" });

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toBe("Zbyt wiele prób złożenia zamówienia. Spróbuj ponownie za kilka minut.");
    expect(document.activeElement).toBe(alert);
    expect(field("E-mail").value).toBe("anna.nowak@example.com");
    expect(field("Telefon").value).toBe("600 100 200");
    expect((screen.getByRole("radio", { name: "Szybki przelew (demo)" }) as HTMLInputElement).checked).toBe(true);
    expect(submitButton().disabled).toBe(false);
    expect(push).not.toHaveBeenCalled();
    expect(announced).toEqual([]);

    await submit({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });
    expect(vi.mocked(placeOrder).mock.calls.map((call) => call[1])).toEqual([formKey, formKey]);
    expect(vi.mocked(placeOrder).mock.calls[1][0]).toEqual(GUEST_INPUT);
  });
});

// An attempt whose result is uncertain (the answer lost: a network error, 403, 5xx) may have placed the order. It is
// kept, also over a reload of the page, until an answer for its key settles it or the customer starts again knowingly;
// meanwhile the form is locked and only the retry of the same request with the same key, or the start again, is offered.
describe("CheckoutPage with an order attempt whose result is uncertain", () => {
  const STORAGE_KEY = "store-checkout-pending-order";
  const message = () => {
    const node = document.getElementById("checkout-failure");
    if (node === null) throw new Error("no message above the form");
    return node;
  };
  const stored = () => sessionStorage.getItem(STORAGE_KEY);
  const providerRadio = (name: string) => screen.getByRole("radio", { name }) as HTMLInputElement;

  /** A guest's order sent once with an uncertain result; answers the key it was sent with. */
  async function guestUncertain(): Promise<string> {
    await renderCheckout();
    fillGuestForm();
    const sent = key(keys);
    submitButton().focus();
    await submit({ status: "failed" });
    return sent;
  }

  it("says it does not know whether the order was placed, focused, and offers the retry and the start again", async () => {
    await guestUncertain();

    expect(message().getAttribute("role")).toBe("alert");
    expect(message().getAttribute("tabindex")).toBe("-1");
    expect(document.activeElement).toBe(message());
    expect(failureParagraphs()).toEqual([UNCERTAIN_RESULT, START_OVER_WARNING]);
    expect(inMessage("Spróbuj ponownie")).toBeTruthy();
    expect(inMessage("Zacznij od nowa")).toBeTruthy();
    expect(push).not.toHaveBeenCalled();
    expect(announced).toEqual([]);
  });

  it("keeps the exact request and its key in the session storage of the tab", async () => {
    const sent = await guestUncertain();

    expect(JSON.parse(stored() ?? "null")).toEqual({ key: sent, input: GUEST_INPUT });
  });

  it("locks the whole form: the fields, the choices, the code and the order button change and send nothing", async () => {
    await guestUncertain();

    for (const label of ["E-mail", "Imię i nazwisko", "Telefon", "Ulica i numer", "Kod pocztowy", "Miejscowość", "Kod rabatowy"]) {
      expect(field(label).readOnly).toBe(true);
      expect(field(label).getAttribute("aria-disabled")).toBe("true");
    }
    for (const radio of [deliveryRadio("Kurier standardowy"), providerRadio("Szybki przelew (demo)"), providerRadio("Karta płatnicza (demo)")]) {
      expect(radio.getAttribute("aria-disabled")).toBe("true");
    }
    for (const button of [submitButton(), screen.getByRole("button", { name: "Zastosuj" }) as HTMLButtonElement]) {
      expect(button.getAttribute("aria-disabled")).toBe("true");
      expect(button.disabled).toBe(false);
    }

    type("Telefon", "600 100 201");
    fireEvent.change(field("Kod rabatowy"), { target: { value: "LATO15" } });
    fireEvent.click(providerRadio("Karta płatnicza (demo)"));
    const reads = vi.mocked(loadCart).mock.calls.length;
    await act(async () => {
      fireEvent.click(submitButton());
      fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
    });

    expect(field("Telefon").value).toBe("600 100 200");
    expect(field("Kod rabatowy").value).toBe("");
    expect(providerRadio("Szybki przelew (demo)").checked).toBe(true);
    expect(placeOrder).toHaveBeenCalledTimes(1);
    expect(vi.mocked(loadCart).mock.calls.length).toBe(reads);
  });

  it("retries with the same request and the same key; a success goes on and forgets the attempt", async () => {
    const sent = await guestUncertain();
    await clickInMessage("Spróbuj ponownie", { status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });

    expect(vi.mocked(placeOrder).mock.calls).toEqual([
      [GUEST_INPUT, sent],
      [GUEST_INPUT, sent],
    ]);
    expect(navigateTo).toHaveBeenCalledWith(REDIRECT_URL);
    expect(announced).toEqual([0]);
    expect(stored()).toBeNull();
  });

  it("locks its buttons with aria-disabled while the retry is on its way, says it is placing the order and sends one request", async () => {
    await guestUncertain();
    let answer: (result: PlaceOrderResult) => void = () => {};
    vi.mocked(placeOrder).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    inMessage("Spróbuj ponownie").focus();
    await act(async () => {
      fireEvent.click(inMessage("Spróbuj ponownie"));
    });

    for (const name of ["Spróbuj ponownie", "Zacznij od nowa"]) {
      expect(inMessage(name).getAttribute("aria-disabled")).toBe("true");
      expect(inMessage(name).disabled).toBe(false);
    }
    expect(document.activeElement).toBe(inMessage("Spróbuj ponownie"));
    expect(screen.getByTestId("checkout-status").textContent).toBe("Składamy zamówienie…");
    await act(async () => {
      fireEvent.click(inMessage("Spróbuj ponownie"));
      fireEvent.click(inMessage("Zacznij od nowa"));
    });
    expect(placeOrder).toHaveBeenCalledTimes(2);
    expect(stored()).not.toBeNull();

    await act(async () => answer({ status: "failed" }));
  });

  it("keeps the attempt when the retry is uncertain too: the same message, focused, and the same key next", async () => {
    const sent = await guestUncertain();
    await clickInMessage("Spróbuj ponownie", { status: "failed" });

    expect(failureParagraphs()).toEqual([UNCERTAIN_RESULT, START_OVER_WARNING]);
    expect(document.activeElement).toBe(message());
    expect(JSON.parse(stored() ?? "null")).toEqual({ key: sent, input: GUEST_INPUT });
    await clickInMessage("Spróbuj ponownie", { status: "ok", number: "R-100001", redirectUrl: null });
    expect(vi.mocked(placeOrder).mock.calls.map(([, used]) => used)).toEqual([sent, sent, sent]);
  });

  it.each<[string, PlaceOrderResult, string]>([
    ["a 404 of the cart", { status: "not_found", detail: "Koszyk nie jest już dostępny." }, "Koszyk nie jest już dostępny."],
    ["a 401", { status: "unauthorized" }, "Twoja sesja wygasła. Zaloguj się ponownie."],
    ["a 429", { status: "rate_limited" }, "Zbyt wiele prób złożenia zamówienia. Spróbuj ponownie za kilka minut."],
    // The retry is the same request, so the note does not say to remove the code.
    ["a 429 of the code attempts", { status: "rate_limited", discountCode: true }, "Zbyt wiele prób użycia kodu rabatowego. Odczekaj kilka minut i ponów próbę."],
    [
      "a changed buyer",
      { status: "conflict", reason: "buyer_changed", detail: "Kupujący się zmienił." },
      "Od wczytania kasy zmieniło się konto. Wróć na konto, z którego zamawiałeś, i spróbuj ponownie.",
    ],
  ])("keeps the attempt on %s, which may not have checked its key, and says why next to it", async (_name, result, text) => {
    const sent = await guestUncertain();
    await clickInMessage("Spróbuj ponownie", result);
    await act(async () => {});

    expect(JSON.parse(stored() ?? "null")).toEqual({ key: sent, input: GUEST_INPUT });
    expect(message().textContent).toContain(text);
    expect(message().textContent).toContain(UNCERTAIN_RESULT);
    expect(document.activeElement).toBe(message());
    expect(field("Telefon").getAttribute("aria-disabled")).toBe("true");
    await clickInMessage("Spróbuj ponownie", { status: "ok", number: "R-100001", redirectUrl: null });
    expect(vi.mocked(placeOrder).mock.calls.map(([, used]) => used)).toEqual([sent, sent, sent]);
  });

  it.each<[string, PlaceOrderResult, string]>([
    ["an empty cart", { status: "conflict", reason: "cart_empty", detail: "Koszyk jest pusty." }, "Koszyk jest pusty."],
    ["a 422", { status: "invalid", detail: "Nieprawidłowe dane.", violations: [] }, "Nieprawidłowe dane."],
    ["insufficient stock", { status: "conflict", reason: "insufficient_stock", detail: "Brak wystarczającej liczby sztuk." }, "Brak wystarczającej liczby sztuk."],
    ["a changed total", { status: "conflict", reason: "total_changed", detail: "Kwota się zmieniła." }, "Kwota się zmieniła."],
  ])("keeps the attempt on %s, which does not prove the first request placed nothing, and shows the answer next to it (K12)", async (_name, result, text) => {
    await guestUncertain();
    await clickInMessage("Spróbuj ponownie", result);
    await act(async () => {});

    expect(stored()).not.toBeNull();
    expect(message().textContent).toContain(text);
    expect(message().textContent).toContain(UNCERTAIN_RESULT);
    expect(document.activeElement).toBe(message());
    expect(inMessage("Zacznij od nowa")).toBeTruthy();
  });


  it("changes neither the delivery method nor the code after an uncertain result; the retry sends the request kept (K13)", async () => {
    await renderCheckout({ ...cart(), delivery: delivery([option(STANDARD, "Kurier standardowy", 0, 39998), option(EXPRESS, "Kurier ekspresowy", 1999, 41997)]) });
    fillGuestForm();
    const sent = key(keys);
    await submit({ status: "failed" });
    const reads = vi.mocked(loadCart).mock.calls.length;

    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    fireEvent.change(field("Kod rabatowy"), { target: { value: "LATO15" } });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
    });

    expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
    expect(vi.mocked(loadCart).mock.calls.length).toBe(reads);
    await clickInMessage("Spróbuj ponownie", { status: "ok", number: "R-100001", redirectUrl: null });
    expect(vi.mocked(placeOrder).mock.calls).toEqual([
      [GUEST_INPUT, sent],
      [GUEST_INPUT, sent],
    ]);
  });

  it("keeps a field as it was after two uncertain results; only a start again lets it change, with a new key (K13)", async () => {
    const sent = await guestUncertain();
    await clickInMessage("Spróbuj ponownie", { status: "failed" });

    type("Telefon", "600 100 201");
    expect(field("Telefon").value).toBe(GUEST_INPUT.phone);
    await clickInMessage("Spróbuj ponownie", { status: "failed" });
    expect(vi.mocked(placeOrder).mock.calls).toEqual([
      [GUEST_INPUT, sent],
      [GUEST_INPUT, sent],
      [GUEST_INPUT, sent],
    ]);

    await clickInMessage("Zacznij od nowa");
    type("Telefon", "600 100 201");
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const [input, used] = vi.mocked(placeOrder).mock.calls[3];
    expect(input).toEqual({ ...GUEST_INPUT, phone: "600 100 201" });
    expect(used).not.toBe(sent);
  });

  it("on a 409 of a reused key, which proves an order with the key exists, says the attempt placed it and orders anew only with a new key", async () => {
    const sent = await guestUncertain();
    await clickInMessage("Spróbuj ponownie", { status: "conflict", reason: "key_reused", detail: "Ten klucz żądania był już użyty dla innego zamówienia." });

    expect(stored()).toBeNull();
    expect(message().textContent).toBe(
      "Wcześniejsza próba złożyła zamówienie: potwierdzenie jest w poczcie. Zamów ponownie tylko wtedy, gdy chcesz złożyć drugie zamówienie.",
    );
    expect(document.activeElement).toBe(message());
    expect(field("Telefon").readOnly).toBe(false);
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    expect(vi.mocked(placeOrder).mock.calls[2][1]).not.toBe(sent);
  });

  it("starts again: forgets the attempt, unlocks the form, and the next order has a new key", async () => {
    const sent = await guestUncertain();
    await clickInMessage("Zacznij od nowa");

    expect(stored()).toBeNull();
    expect(document.getElementById("checkout-failure")).toBeNull();
    expect(field("Telefon").readOnly).toBe(false);
    expect(submitButton().getAttribute("aria-disabled")).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole("heading", { level: 1, name: "Kasa" }));
    expect(field("Telefon").value).toBe("600 100 200");

    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const [first, second] = vi.mocked(placeOrder).mock.calls;
    expect(second[1]).not.toBe(sent);
    expect(second[0]).toEqual(first[0]);
  });

  describe("over a reload of the page", () => {
    const SAVED_KEY = "00000000-0000-4000-8000-00000000aaaa";
    const SAVED = { ...GUEST_INPUT, provider: "demo-card", phone: "600 999 999" };

    beforeEach(() => sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ key: SAVED_KEY, input: SAVED })));

    it("shows the attempt with the form filled in from it and locked", async () => {
      await renderCheckout(cart(), null, { providers: PROVIDERS, pendingOrderNumber: null }, false);

      expect(failureParagraphs()).toEqual([UNCERTAIN_RESULT, START_OVER_WARNING]);
      expect(document.activeElement).toBe(document.getElementById("checkout-failure"));
      for (const [label, value] of [["E-mail", SAVED.email], ["Imię i nazwisko", SAVED.fullName], ["Telefon", SAVED.phone], ["Miejscowość", SAVED.city]]) {
        expect(field(label).value).toBe(value);
        expect(field(label).getAttribute("aria-disabled")).toBe("true");
      }
      expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
      expect(providerRadio("Karta płatnicza (demo)").checked).toBe(true);
      expect(submitButton().getAttribute("aria-disabled")).toBe("true");
    });

    it.each<[string, PlaceOrderResult]>([
      ["a refusal", { status: "conflict", reason: "insufficient_stock", detail: "Brak wystarczającej liczby sztuk." }],
      ["the order", { status: "ok", number: "R-100001", redirectUrl: null }],
    ])("ignores %s that comes to a page already gone: the attempt kept stays for the next page, which nothing changes or leaves (K12)", async (_name, late) => {
      sessionStorage.clear();
      await renderCheckout();
      fillGuestForm();
      const sent = key(keys);
      let answer: (result: PlaceOrderResult) => void = () => {};
      vi.mocked(placeOrder).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
      await act(async () => {
        fireEvent.click(submitButton());
      });

      cleanup();
      await renderCheckout(cart(), null, { providers: PROVIDERS, pendingOrderNumber: null }, false);
      await act(async () => answer(late));

      expect(JSON.parse(stored() ?? "null")).toEqual({ key: sent, input: GUEST_INPUT });
      expect(failureParagraphs()).toEqual([UNCERTAIN_RESULT, START_OVER_WARNING]);
      expect(push).not.toHaveBeenCalled();
    });

    it("keeps the request before it is sent: a reload while it is on its way shows it as uncertain, and a refusal of its own forgets it", async () => {
      sessionStorage.clear();
      await renderCheckout();
      fillGuestForm();
      const sent = key(keys);
      vi.mocked(placeOrder).mockReturnValueOnce(new Promise(() => {}));
      await act(async () => {
        fireEvent.click(submitButton());
      });
      expect(JSON.parse(stored() ?? "null")).toEqual({ key: sent, input: GUEST_INPUT });

      cleanup();
      await renderCheckout(cart(), null, { providers: PROVIDERS, pendingOrderNumber: null }, false);
      expect(failureParagraphs()).toEqual([UNCERTAIN_RESULT, START_OVER_WARNING]);
      await clickInMessage("Spróbuj ponownie", { status: "ok", number: "R-100001", redirectUrl: null });
      expect(vi.mocked(placeOrder).mock.calls.map(([, used]) => used)).toEqual([sent, sent]);
      expect(stored()).toBeNull();

      cleanup();
      await renderCheckout();
      fillGuestForm();
      await submit({ status: "conflict", reason: "insufficient_stock", detail: "Brak wystarczającej liczby sztuk." });
      expect(stored()).toBeNull();
    });

    it("retries the request kept with its key", async () => {
      await renderCheckout(cart(), null, { providers: PROVIDERS, pendingOrderNumber: null }, false);
      await clickInMessage("Spróbuj ponownie", { status: "ok", number: "R-100001", redirectUrl: null });

      expect(placeOrder).toHaveBeenCalledWith(SAVED, SAVED_KEY);
      expect(push).toHaveBeenCalledWith("/checkout/confirmation");
      expect(stored()).toBeNull();
    });

    it("reads the summary with the code of the request kept, and shows the code", async () => {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ key: SAVED_KEY, input: { ...SAVED, discountCode: "witaj10" } }));
      const discounted: CartView = asQuoted({
        ...cart(35998),
        totals: { subtotalGross: 39998, discountGross: 4000, gross: 35998, currency: "PLN", itemCount: 2 },
        discount: { status: "applied", code: "WITAJ10", amountGross: 4000, kind: "percent", value: 10 },
      });
      await renderCheckout(discounted, null, { providers: PROVIDERS, pendingOrderNumber: null }, false);

      expect(loadCart).toHaveBeenCalledWith("witaj10");
      expect(screen.getByTestId("checkout-discount").textContent).toContain("WITAJ10");
      expect(screen.getByRole("button", { name: "Usuń kod" }).getAttribute("aria-disabled")).toBe("true");
    });

    it("shows the attempt over an empty cart, next to the order to pay, and still retries it", async () => {
      await renderCheckout(cart(0, []), null, { providers: PROVIDERS, pendingOrderNumber: "R-100001" });

      expect(failureParagraphs()).toEqual([UNCERTAIN_RESULT, START_OVER_WARNING]);
      expect(screen.getByText("Twój koszyk jest pusty.")).toBeTruthy();
      expect(screen.getByRole("link", { name: "Opłać zamówienie R-100001" })).toBeTruthy();
      await clickInMessage("Spróbuj ponownie", { status: "ok", number: "R-100001", redirectUrl: null });

      expect(placeOrder).toHaveBeenCalledWith(SAVED, SAVED_KEY);
    });

    it("keeps the data of the attempt in the form when its retry settles it while the page could not be read", async () => {
      vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" });
      await renderCheckout(cart(), null, { providers: PROVIDERS, pendingOrderNumber: null }, false);
      await clickInMessage("Spróbuj ponownie", { status: "conflict", reason: "key_reused", detail: "Ten klucz żądania był już użyty dla innego zamówienia." });
      await act(async () => {
        fireEvent.click(screen.getByRole("button", { name: "Spróbuj ponownie" }));
      });

      expect(stored()).toBeNull();
      expect(field("Telefon").value).toBe(SAVED.phone);
      expect(field("E-mail").value).toBe(SAVED.email);
      expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
    });

    it("starts again with a new key and the data of the attempt in the form", async () => {
      await renderCheckout(cart(), null, { providers: PROVIDERS, pendingOrderNumber: null }, false);
      await clickInMessage("Zacznij od nowa");
      await submit({ status: "ok", number: "R-100001", redirectUrl: null });

      const [input, used] = vi.mocked(placeOrder).mock.calls[0];
      expect(used).not.toBe(SAVED_KEY);
      expect(input).toEqual(SAVED);
      expect(stored()).toBeNull();
    });

    it.each([
      ["not JSON", "{not json"],
      ["an attempt without the fields of the form", JSON.stringify({ key: SAVED_KEY, input: { phone: "500600700" } })],
    ])("ignores an entry that is %s", async (_name, entry) => {
      sessionStorage.setItem(STORAGE_KEY, entry);
      await renderCheckout();

      expect(document.getElementById("checkout-failure")).toBeNull();
      expect(field("Telefon").readOnly).toBe(false);
    });
  });

  it("works without the session storage: the attempt is kept by the page, retried with its key and started again", async () => {
    const blocked = () => {
      throw new DOMException("blocked", "SecurityError");
    };
    vi.spyOn(Storage.prototype, "getItem").mockImplementation(blocked);
    vi.spyOn(Storage.prototype, "setItem").mockImplementation(blocked);
    vi.spyOn(Storage.prototype, "removeItem").mockImplementation(blocked);
    const sent = await guestUncertain();

    expect(failureParagraphs()).toEqual([UNCERTAIN_RESULT, START_OVER_WARNING]);
    expect(field("Telefon").readOnly).toBe(true);
    await clickInMessage("Spróbuj ponownie", { status: "failed" });
    expect(vi.mocked(placeOrder).mock.calls.map(([, used]) => used)).toEqual([sent, sent]);

    await clickInMessage("Zacznij od nowa");
    expect(field("Telefon").readOnly).toBe(false);
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    expect(vi.mocked(placeOrder).mock.calls[2][1]).not.toBe(sent);
    expect(push).toHaveBeenCalledWith("/checkout/confirmation");
  });
});

describe("CheckoutPage after a 409 of a changed cart or total (#852)", () => {
  const PLACING = "Składamy zamówienie…";
  const FIRST = {
    cart_changed: "Zawartość koszyka zmieniła się od wczytania kasy. Nie złożyliśmy zamówienia.",
    total_changed: "Kwota zamówienia zmieniła się od wczytania kasy. Nie złożyliśmy zamówienia.",
  } as const;
  const DETAIL = {
    cart_changed: "Zawartość koszyka się zmieniła. Sprawdź podsumowanie.",
    total_changed: "Kwota zamówienia się zmieniła. Sprawdź podsumowanie.",
  } as const;
  const LAST = "Sprawdź podsumowanie i zamów ponownie.";
  type Reason = keyof typeof FIRST;
  type Read = Awaited<ReturnType<typeof loadCart>>;

  /** The cart after the change in another tab: three pairs instead of two, the total of the API. */
  const three = (): CartView => cart(59997, [line(A, "Buty trailowe", "czarne, 42", 3, 59997)]);
  const conflict = (reason: Reason): PlaceOrderResult => ({ status: "conflict", reason, detail: DETAIL[reason] });
  /** The message above the form (the code may have an alert of its own). */
  const alert = () => {
    const message = screen.getAllByRole("alert").find((node) => node.id === "checkout-failure");
    if (message === undefined) throw new Error("no message above the form");
    return message;
  };
  const items = () => within(alert()).queryAllByRole("listitem").map((item) => item.textContent);
  const providerRadio = (name: string) => screen.getByRole("radio", { name }) as HTMLInputElement;
  const codeField = () => screen.getByLabelText("Kod rabatowy") as HTMLInputElement;
  const status = () => screen.getByTestId("checkout-status").textContent;

  /** Holds the next read of the cart; the returned function gives its answer. */
  function holdRead(): (answer: Read) => Promise<void> {
    let release: (answer: Read) => void = () => {};
    vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (release = resolve)));
    return (answer) => act(async () => release(answer));
  }

  /**
   * Notes what the summary shows when the message first appears in the DOM: the message and the summary come with one
   * render, so the first frame of the message already has the summary of the read.
   */
  function watchFirstMessage(): () => { quantities: string[]; total: string | null } | null {
    let seen: { quantities: string[]; total: string | null } | null = null;
    const observer = new MutationObserver(() => {
      if (seen !== null || document.getElementById("checkout-failure") === null) return;
      seen = {
        quantities: Array.from(document.querySelectorAll('[data-testid="checkout-line-quantity"]'), (node) => node.textContent ?? ""),
        total: document.querySelector('[data-testid="checkout-total"]')?.textContent ?? null,
      };
    });
    observer.observe(document.body, { subtree: true, childList: true, characterData: true });
    return () => {
      observer.disconnect();
      return seen;
    };
  }

  /** A guest's form filled in, a code typed but not applied, and the order sent from the focused button, refused. */
  async function refuseHeld(reason: Reason, view: CartView = cart()): Promise<(answer: Read) => Promise<void>> {
    await renderCheckout(view);
    fillGuestForm();
    fireEvent.change(codeField(), { target: { value: "LATO15" } });
    const release = holdRead();
    submitButton().focus();
    await submit(conflict(reason));
    return release;
  }

  it.each<Reason>(["cart_changed", "total_changed"])("after %s keeps the form locked and shows no message until the cart is read", async (reason) => {
    await refuseHeld(reason);

    expect(screen.queryByRole("alert")).toBeNull();
    expect(status()).toBe(PLACING);
    expect(loadCart).toHaveBeenLastCalledWith();
    for (const label of ["E-mail", "Imię i nazwisko", "Telefon", "Ulica i numer", "Kod pocztowy", "Miejscowość", "Kod rabatowy"]) {
      expect(field(label).getAttribute("aria-disabled")).toBe("true");
      expect(field(label).readOnly).toBe(true);
    }
    for (const radio of [deliveryRadio("Kurier standardowy"), providerRadio("Szybki przelew (demo)"), providerRadio("Karta płatnicza (demo)")]) {
      expect(radio.getAttribute("aria-disabled")).toBe("true");
    }
    expect(submitButton().getAttribute("aria-disabled")).toBe("true");
    expect(screen.getByRole("button", { name: "Zastosuj" }).getAttribute("aria-disabled")).toBe("true");

    // Nothing the customer does meanwhile changes the form or sends anything.
    type("Telefon", "600 100 201");
    fireEvent.change(codeField(), { target: { value: "LATO20" } });
    fireEvent.click(providerRadio("Karta płatnicza (demo)"));
    await act(async () => {
      fireEvent.click(submitButton());
      fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
    });
    expect(field("Telefon").value).toBe("600 100 200");
    expect(codeField().value).toBe("LATO15");
    expect(providerRadio("Szybki przelew (demo)").checked).toBe(true);
    expect(placeOrder).toHaveBeenCalledTimes(1);
    expect(vi.mocked(loadCart).mock.calls.filter((call) => call.length > 0)).toEqual([]);
    expect(screen.getAllByTestId("checkout-line-quantity").map((node) => node.textContent)).toEqual(["2 szt."]);
  });

  it.each<Reason>(["cart_changed", "total_changed"])("after %s shows the message with the changes and the summary of the read in one render, and unlocks the form with its data", async (reason) => {
    const release = await refuseHeld(reason);
    const firstMessage = watchFirstMessage();
    await release({ status: "ok", data: three() });

    expect(firstMessage()).toEqual({ quantities: ["3 szt."], total: price(59997) });
    const paragraphs = Array.from(alert().querySelectorAll("p"), (node) => node.textContent);
    expect(paragraphs[0]).toBe(FIRST[reason]);
    expect(items()).toEqual(["Buty trailowe, czarne, 42: było 2 szt., jest 3 szt.", `Do zapłaty: było ${price(39998)}, jest ${price(59997)}`]);
    expect(paragraphs.at(-1)).toBe(`${LAST} Przejdź do koszyka`);
    expect(within(alert()).getByRole("link", { name: "Przejdź do koszyka" }).getAttribute("href")).toBe("/cart");
    expect(alert().textContent).not.toContain(DETAIL[reason]);
    expect(document.activeElement).toBe(alert());
    expect(status()).toBe("");
    expect(submitButton().getAttribute("aria-disabled")).toBeNull();
    for (const [label, value] of [["E-mail", "anna.nowak@example.com"], ["Telefon", "600 100 200"], ["Miejscowość", "Warszawa"], ["Kod rabatowy", "LATO15"]]) {
      expect(field(label).readOnly).toBe(false);
      expect(field(label).value).toBe(value);
    }
    expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
    expect(providerRadio("Szybki przelew (demo)").checked).toBe(true);
    expect(placeOrder).toHaveBeenCalledTimes(1);

    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const [first, second] = vi.mocked(placeOrder).mock.calls;
    expect(second[1]).not.toBe(first[1]);
    expect(second[0]).toMatchObject({ expectedTotalGross: 59997, expectedLines: [{ variantId: A, quantity: 3 }] });
  });

  it("says that nothing was ordered and that nothing differs now when the read finds the summary that was shown (#902)", async () => {
    const release = await refuseHeld("cart_changed");
    await release({ status: "ok", data: cart() });

    expect(Array.from(alert().querySelectorAll("p"), (node) => node.textContent)).toEqual([
      FIRST.cart_changed,
      "Teraz koszyk i kwoty są takie same jak w podsumowaniu, które widziałeś.",
      `${LAST} Przejdź do koszyka`,
    ]);
    expect(items()).toEqual([]);
    expect(alert().querySelector("ul")).toBeNull();
  });

  it("shows the empty cart instead of the form, with the changes and one link back to the shop", async () => {
    const release = await refuseHeld("cart_changed");
    await release({ status: "ok", data: cart(0, []) });

    expect(alert().textContent).toContain(FIRST.cart_changed);
    expect(items()).toEqual(["Buty trailowe, czarne, 42: usunięto z koszyka"]);
    expect(screen.getByText("Twój koszyk jest pusty.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
    expect(screen.queryAllByRole("link", { name: /koszyka/ })).toHaveLength(0);
    expect(screen.getAllByRole("link", { name: "Wróć do sklepu" })).toHaveLength(1);
    expect(status()).toBe("");
  });

  it("shows the lines that cannot be bought instead of the form, with one link to the cart", async () => {
    const release = await refuseHeld("total_changed");
    const excluded = cart(39998, [line(A, "Buty trailowe", "czarne, 42", 2, 39998), line(B, "Baton", "", 1, 0, { state: "no_price", unitPrice: null, lineTotal: null })], true);
    await release({ status: "ok", data: excluded });

    expect(alert().textContent).toContain(FIRST.total_changed);
    expect(items()).toEqual(["Baton: dodano, 1 szt."]);
    expect(screen.getByText("Część pozycji w koszyku nie może zostać kupiona. Usuń albo popraw oznaczone pozycje.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
    expect(screen.getAllByRole("link", { name: /koszyka/ })).toHaveLength(1);
  });

  it("says the session expired when the read answers 401", async () => {
    const release = await refuseHeld("cart_changed");
    await release({ status: "unauthorized" });

    expect(alert().textContent).toContain("Twoja sesja wygasła. Zaloguj się ponownie.");
    expect(alert().textContent).not.toContain(FIRST.cart_changed);
    expect(status()).toBe("");
  });

  it("shows the code rejected after the change at its field, and the lost discount in the list", async () => {
    await renderCheckout();
    const discounted: CartView = asQuoted({
      ...cart(35998),
      totals: { subtotalGross: 39998, discountGross: 4000, gross: 35998, currency: "PLN", itemCount: 2 },
      discount: { status: "applied", code: "WITAJ10", amountGross: 4000, kind: "percent", value: 10 },
    });
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: discounted });
    fireEvent.change(codeField(), { target: { value: "witaj10" } });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
    });
    fillGuestForm();
    const below = "Ten kod działa przy zamówieniu od 300,00 zł.";
    const one: CartView = {
      ...cart(19999, [line(A, "Buty trailowe", "czarne, 42", 1, 19999)]),
      discount: { status: "rejected", code: "WITAJ10", reason: "below_minimum", detail: below, minimumOrderGross: 30000 },
    };
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: one });
    await submit(conflict("cart_changed"));

    expect(loadCart).toHaveBeenLastCalledWith("witaj10");
    const messages = screen.getAllByRole("alert");
    expect(messages.map((node) => node.textContent)).toContain(below);
    expect(codeField().getAttribute("aria-describedby")).toBe(messages.find((node) => node.textContent === below)?.id);
    expect(items()).toEqual([
      "Buty trailowe, czarne, 42: było 2 szt., jest 1 szt.",
      `Rabat: był ${price(4000)}, jest ${price(0)}`,
      `Do zapłaty: było ${price(35998)}, jest ${price(19999)}`,
    ]);
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
  });

  it("lists the chosen delivery method that is gone and drops the choice", async () => {
    const twoMethods: CartView = { ...cart(), delivery: delivery([option(STANDARD, "Kurier standardowy", 0, 39998), option(EXPRESS, "Kurier ekspresowy", 1999, 41997)]) };
    const release = await refuseHeld("total_changed", twoMethods);
    await release({ status: "ok", data: { ...cart(), delivery: delivery([option(EXPRESS, "Kurier ekspresowy", 1999, 41997)]) } });

    expect(items()).toEqual(["Dostawa „Kurier standardowy”: nie jest już dostępna. Wybierz sposób dostawy."]);
    expect(deliveryRadio("Kurier ekspresowy").checked).toBe(false);
    expect(screen.getByTestId("checkout-total").textContent).toBe("Wybierz sposób dostawy");
  });

  it("announces a changed delivery in the live region of the summary, as after every read", async () => {
    const paid = (gross: number, cost: number): CartView => ({ ...cart(gross), delivery: delivery([option(STANDARD, "Kurier standardowy", cost, gross + cost, { freeFromGross: 30000, missingToFreeGross: cost === 0 ? null : 30000 - gross })]) });
    const release = await refuseHeld("cart_changed", paid(39998, 0));
    await release({ status: "ok", data: { ...paid(19999, 1499), lines: [line(A, "Buty trailowe", "czarne, 42", 1, 19999)] } });

    expect(screen.getByTestId("checkout-summary-status").textContent).toBe(
      `Dostawa „Kurier standardowy” nie jest już darmowa, kosztuje ${price(1499)}. Do darmowej dostawy brakuje ${price(10001)}.`,
    );
  });

  describe("when the checkout cannot be read after the refusal", () => {
    const LOAD_FAILED = "Nie udało się wczytać kasy";
    const retryButton = () => screen.getByRole("button", { name: "Spróbuj ponownie" });

    it.each<[string, () => void]>([
      ["the cart", () => vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" })],
      ["the session", () => vi.mocked(loadAccountSession).mockResolvedValueOnce({ status: "unavailable" })],
    ])("shows the error of the page with the focus on „Spróbuj ponownie” when %s cannot be read", async (_name, fail) => {
      await renderCheckout();
      fillGuestForm();
      fail();
      await submit(conflict("total_changed"));

      expect(screen.getByRole("alert").textContent).toBe(LOAD_FAILED);
      expect(document.activeElement).toBe(retryButton());
      expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
      expect(status()).toBe("");
      expect(placeOrder).toHaveBeenCalledTimes(1);
    });

    it("reads the checkout again with the applied code by „Spróbuj ponownie”, keeps the data, and the next click orders the summary read", async () => {
      await renderCheckout();
      const discounted = (view: CartView): CartView => ({
        ...view,
        totals: { ...view.totals, discountGross: 4000, gross: view.totals.gross - 4000 },
        discount: { status: "applied", code: "WITAJ10", amountGross: 4000, kind: "percent", value: 10 },
        delivery: view.delivery && { ...view.delivery, options: view.delivery.options.map((o) => ({ ...o, totalGross: o.totalGross - 4000, codeDiscountGross: 4000 })) },
      });
      vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: discounted(cart()) });
      fireEvent.change(codeField(), { target: { value: "witaj10" } });
      await act(async () => {
        fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
      });
      fillGuestForm();
      vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" });
      await submit(conflict("cart_changed"));

      vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: discounted(three()) });
      await act(async () => {
        fireEvent.click(retryButton());
      });

      expect(loadCart).toHaveBeenLastCalledWith("witaj10");
      expect(document.activeElement).toBe(screen.getByRole("heading", { level: 1, name: "Kasa" }));
      expect(screen.getAllByTestId("checkout-line-quantity").map((node) => node.textContent)).toEqual(["3 szt."]);
      expect(screen.getByTestId("checkout-discount").textContent).toContain("WITAJ10");
      expect(field("Telefon").value).toBe("600 100 200");
      expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
      expect(providerRadio("Szybki przelew (demo)").checked).toBe(true);

      await submit({ status: "ok", number: "R-100001", redirectUrl: null });
      const [first, second] = vi.mocked(placeOrder).mock.calls;
      expect(second[1]).not.toBe(first[1]);
      expect(second[0]).toMatchObject({ discountCode: "witaj10", expectedTotalGross: 55997, expectedLines: [{ variantId: A, quantity: 3 }] });
    });
  });

  it("announces the delivery of the method chosen while a code was checked, not of the one chosen before", async () => {
    // Standard is free and express paid; with the code the goods are below the threshold: standard is paid, express free.
    await renderCheckout(withDeliveries(0, 1999, 39998));
    const release = holdRead();
    fireEvent.change(codeField(), { target: { value: "witaj10" } });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
    });
    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    await release({ status: "ok", data: withDeliveries(1999, 0, 35998) });

    expect(deliveryRadio("Kurier ekspresowy").checked).toBe(true);
    expect(screen.getByTestId("checkout-summary-status").textContent).toBe("Dostawa „Kurier ekspresowy” jest teraz darmowa.");
  });
});

/** A cart of the goods `gross` with the standard and the express method at the given costs; the totals are the API's. */
function withDeliveries(standard: number, express: number, gross: number): CartView {
  return {
    ...cart(gross),
    delivery: delivery([option(STANDARD, "Kurier standardowy", standard, gross + standard), option(EXPRESS, "Kurier ekspresowy", express, gross + express)]),
  };
}

// docs/features/cart-order-consistency/spec.md, Z4, „Kasa po checkout-buyer-changed”.
describe("CheckoutPage after a 409 of a changed buyer", () => {
  const PLACING = "Składamy zamówienie…";
  const ANNA = { name: "Anna Nowak", email: "anna.nowak@example.com", buyer: "buyer-tag-of-anna" };
  const SIGNED_IN_AS = (email: string) =>
    `Od wczytania kasy zmieniło się konto: teraz to ${email}. Nie złożyliśmy zamówienia. Zamówienie będzie zamówieniem tego konta: sprawdź dane i podsumowanie, potem zamów ponownie.`;
  const SIGNED_OUT = "Od wczytania kasy nastąpiło wylogowanie. Nie złożyliśmy zamówienia. Podaj adres e-mail, sprawdź dane i podsumowanie, potem zamów ponownie.";
  type CartRead = Awaited<ReturnType<typeof loadCart>>;
  type SessionRead = Awaited<ReturnType<typeof loadAccountSession>>;

  const buyerChanged: PlaceOrderResult = { status: "conflict", reason: "buyer_changed", detail: "Od wczytania kasy zmienił się kupujący. Nie złożyliśmy zamówienia." };
  /** The cart of the account after the change: one pair, the total of the API. */
  const one = (): CartView => cart(19999, [line(A, "Buty trailowe", "czarne, 42", 1, 19999)]);
  const alert = () => {
    const message = document.getElementById("checkout-failure");
    if (message === null) throw new Error("no message above the form");
    return message;
  };
  const status = () => screen.getByTestId("checkout-status").textContent;
  const providerRadio = (name: string) => screen.getByRole("radio", { name }) as HTMLInputElement;

  /** Holds the next read of the cart; the returned function gives its answer. */
  function holdCart(): (answer: CartRead) => Promise<void> {
    let release: (answer: CartRead) => void = () => {};
    vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (release = resolve)));
    return (answer) => act(async () => release(answer));
  }

  /** Holds the next read of the session; the returned function gives its answer. */
  function holdSession(): (answer: SessionRead) => Promise<void> {
    let release: (answer: SessionRead) => void = () => {};
    vi.mocked(loadAccountSession).mockReturnValueOnce(new Promise((resolve) => (release = resolve)));
    return (answer) => act(async () => release(answer));
  }

  /** Notes the buyer and the summary shown when the message first appears in the DOM. */
  function watchFirstMessage(): () => { account: string | null; emailField: boolean; quantities: string[] } | null {
    let seen: { account: string | null; emailField: boolean; quantities: string[] } | null = null;
    const observer = new MutationObserver(() => {
      if (seen !== null || document.getElementById("checkout-failure") === null) return;
      seen = {
        account: document.querySelector('[data-testid="account-email"]')?.textContent ?? null,
        emailField: document.getElementById("checkout-email") !== null,
        quantities: Array.from(document.querySelectorAll('[data-testid="checkout-line-quantity"]'), (node) => node.textContent ?? ""),
      };
    });
    observer.observe(document.body, { subtree: true, childList: true, characterData: true });
    return () => {
      observer.disconnect();
      return seen;
    };
  }

  /** The guest's form filled in and the order sent from the focused button, refused for a changed buyer, both reads held. */
  async function refuseGuestHeld() {
    await renderCheckout();
    fillGuestForm();
    const session = holdSession();
    const read = holdCart();
    submitButton().focus();
    await submit(buyerChanged);
    return { session, read };
  }

  it("keeps the form locked and shows no message until both the session and the cart are read again", async () => {
    const { session } = await refuseGuestHeld();

    expect(document.getElementById("checkout-failure")).toBeNull();
    expect(status()).toBe(PLACING);
    expect(loadAccountSession).toHaveBeenCalledTimes(2);
    expect(loadCart).toHaveBeenLastCalledWith();
    for (const label of ["E-mail", "Imię i nazwisko", "Telefon", "Ulica i numer", "Kod pocztowy", "Miejscowość", "Kod rabatowy"]) {
      expect(field(label).getAttribute("aria-disabled")).toBe("true");
    }
    expect(deliveryRadio("Kurier standardowy").getAttribute("aria-disabled")).toBe("true");
    expect(providerRadio("Karta płatnicza (demo)").getAttribute("aria-disabled")).toBe("true");
    expect(submitButton().getAttribute("aria-disabled")).toBe("true");

    // Nothing the customer does meanwhile changes the form or sends anything.
    type("Telefon", "600 100 201");
    fireEvent.click(providerRadio("Karta płatnicza (demo)"));
    await act(async () => {
      fireEvent.click(submitButton());
    });
    expect(field("Telefon").value).toBe("600 100 200");
    expect(providerRadio("Szybki przelew (demo)").checked).toBe(true);
    expect(placeOrder).toHaveBeenCalledTimes(1);

    // The session alone is not shown: the buyer and the summary come together.
    await session({ status: "ok", session: JAN });
    expect(document.getElementById("checkout-failure")).toBeNull();
    expect(screen.queryByTestId("account-email")).toBeNull();
    expect(field("E-mail").value).toBe("anna.nowak@example.com");
    expect(status()).toBe(PLACING);
  });

  it("shows the message with the account, the buyer and the summary of the read in one render, keeps the data, and the next click orders for that buyer with a new key", async () => {
    const { session, read } = await refuseGuestHeld();
    const firstMessage = watchFirstMessage();
    await session({ status: "ok", session: JAN });
    await read({ status: "ok", data: one() });

    expect(firstMessage()).toEqual({ account: JAN.email, emailField: false, quantities: ["1 szt."] });
    expect(alert().getAttribute("role")).toBe("alert");
    expect(alert().textContent).toBe(SIGNED_IN_AS(JAN.email));
    expect(document.activeElement).toBe(alert());
    expect(status()).toBe("");
    expect(screen.queryByLabelText("E-mail")).toBeNull();
    for (const [label, value] of [["Imię i nazwisko", "Anna Nowak"], ["Telefon", "600 100 200"], ["Ulica i numer", "ul. Długa 5/3"], ["Kod pocztowy", "00-950"], ["Miejscowość", "Warszawa"]]) {
      expect(field(label).value).toBe(value);
      expect(field(label).readOnly).toBe(false);
    }
    expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
    expect(providerRadio("Szybki przelew (demo)").checked).toBe(true);
    expect(submitButton().getAttribute("aria-disabled")).toBeNull();
    expect(placeOrder).toHaveBeenCalledTimes(1);

    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const [first, second] = vi.mocked(placeOrder).mock.calls;
    expect(first[0].buyer).toBe("guest");
    expect(second[1]).not.toBe(first[1]);
    expect(second[0]).not.toHaveProperty("email");
    expect(second[0]).toEqual({ ...GUEST_INPUT, email: undefined, buyer: JAN.buyer, expectedTotalGross: 19999, expectedLines: [{ variantId: A, quantity: 1 }] });
  });

  it("names account B after the checkout of account A, and the next click carries the tag of B", async () => {
    await renderCheckout(cart(), JAN);
    fillContact();
    vi.mocked(loadAccountSession).mockResolvedValueOnce({ status: "ok", session: ANNA });
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: cart() });
    await submit(buyerChanged);

    expect(alert().textContent).toBe(SIGNED_IN_AS(ANNA.email));
    expect(screen.getByTestId("account-email").textContent).toBe(ANNA.email);
    // The name typed for the order stays; it is not taken again from the other account.
    expect(field("Imię i nazwisko").value).toBe("Jan Kowalski");

    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const [first, second] = vi.mocked(placeOrder).mock.calls;
    expect(first[0].buyer).toBe(JAN.buyer);
    expect(second[0].buyer).toBe(ANNA.buyer);
    expect(second[0]).not.toHaveProperty("email");
    expect(second[1]).not.toBe(first[1]);
  });

  it("tells the logout after the checkout of an account, shows the e-mail field, and the next click orders as the guest", async () => {
    await renderCheckout(cart(), JAN);
    fillContact();
    vi.mocked(loadAccountSession).mockResolvedValueOnce({ status: "ok", session: null });
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: cart() });
    await submit(buyerChanged);

    expect(alert().textContent).toBe(SIGNED_OUT);
    expect(screen.queryByTestId("account-email")).toBeNull();
    expect(field("E-mail").value).toBe("");
    expect(field("Telefon").value).toBe("600 100 200");
    type("E-mail", "jan.prywatny@example.com");

    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const second = vi.mocked(placeOrder).mock.calls[1][0];
    expect(second.buyer).toBe("guest");
    expect(second.email).toBe("jan.prywatny@example.com");
  });

  it("gives a second 409 and a second read when the account changes again between the read and the next click", async () => {
    await renderCheckout(cart(), JAN);
    fillContact();
    vi.mocked(loadAccountSession).mockResolvedValueOnce({ status: "ok", session: ANNA });
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: cart() });
    await submit(buyerChanged);
    vi.mocked(loadAccountSession).mockResolvedValueOnce({ status: "ok", session: JAN });
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: one() });
    await submit(buyerChanged);

    expect(loadAccountSession).toHaveBeenCalledTimes(3);
    expect(placeOrder).toHaveBeenCalledTimes(2);
    expect(vi.mocked(placeOrder).mock.calls.map(([input]) => input.buyer)).toEqual([JAN.buyer, ANNA.buyer]);
    expect(alert().textContent).toBe(SIGNED_IN_AS(JAN.email));
    expect(screen.getAllByTestId("checkout-line-quantity").map((node) => node.textContent)).toEqual(["1 szt."]);

    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const third = vi.mocked(placeOrder).mock.calls[2];
    expect(third[0]).toMatchObject({ buyer: JAN.buyer, expectedTotalGross: 19999, expectedLines: [{ variantId: A, quantity: 1 }] });
    expect(new Set(vi.mocked(placeOrder).mock.calls.map(([, key]) => key)).size).toBe(3);
  });

  it("reads the cart with the applied code", async () => {
    await renderCheckout();
    const discounted: CartView = asQuoted({
      ...cart(35998),
      totals: { subtotalGross: 39998, discountGross: 4000, gross: 35998, currency: "PLN", itemCount: 2 },
      discount: { status: "applied", code: "WITAJ10", amountGross: 4000, kind: "percent", value: 10 },
    });
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: discounted });
    fireEvent.change(field("Kod rabatowy"), { target: { value: "witaj10" } });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
    });
    fillGuestForm();
    vi.mocked(loadAccountSession).mockResolvedValueOnce({ status: "ok", session: JAN });
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: discounted });
    await submit(buyerChanged);

    expect(loadCart).toHaveBeenLastCalledWith("witaj10");
    expect(screen.getByTestId("checkout-discount").textContent).toContain("WITAJ10");
    expect(alert().textContent).toBe(SIGNED_IN_AS(JAN.email));
  });

  it("shows the empty cart of the account instead of the form, with the message", async () => {
    const { session, read } = await refuseGuestHeld();
    await session({ status: "ok", session: JAN });
    await read({ status: "ok", data: cart(0, []) });

    expect(alert().textContent).toBe(SIGNED_IN_AS(JAN.email));
    expect(screen.getByText("Twój koszyk jest pusty.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
  });

  // The header shows the session the checkout read, without a request of its own (U3).
  describe("the session told to the header", () => {
    let told: unknown[];
    let stop: () => void;
    // The first read of the checkout tells its session too; the tests below clear it after the render.
    beforeEach(() => {
      told = [];
      stop = subscribeToSession((session) => told.push(session));
    });
    afterEach(() => stop());

    it("tells the account read after the refusal, with the message and not before", async () => {
      const { session, read } = await refuseGuestHeld();
      told.length = 0;
      await session({ status: "ok", session: JAN });
      expect(told).toEqual([]);
      await read({ status: "ok", data: one() });

      expect(told).toEqual([JAN]);
      expect(loadAccountSession).toHaveBeenCalledTimes(2);
    });

    it("tells nobody after a logout", async () => {
      await renderCheckout(cart(), JAN);
      told.length = 0;
      fillContact();
      vi.mocked(loadAccountSession).mockResolvedValueOnce({ status: "ok", session: null });
      vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: cart() });
      await submit(buyerChanged);

      expect(told).toEqual([null]);
    });

    it("tells nothing and shows the error of the page when the session or the cart cannot be read", async () => {
      const { session, read } = await refuseGuestHeld();
      told.length = 0;
      await session({ status: "ok", session: JAN });
      await read({ status: "failed" });

      expect(screen.getByRole("alert").textContent).toBe("Nie udało się wczytać kasy");
      expect(told).toEqual([]);
    });

    it("tells nobody with the expired session after a 401 of the read of the cart", async () => {
      const { session, read } = await refuseGuestHeld();
      told.length = 0;
      await session({ status: "ok", session: JAN });
      await read({ status: "unauthorized" });

      expect(told).toEqual([null]);
    });

    it("tells nobody with the expired session after a 401 of the order", async () => {
      await renderCheckout(cart(), JAN);
      told.length = 0;
      fillContact();
      await submit({ status: "unauthorized" });

      expect(alert().textContent).toContain("Twoja sesja wygasła. Zaloguj się ponownie.");
      expect(told).toEqual([null]);
    });

    it("tells the session of the first read of the checkout, and of „Spróbuj ponownie”", async () => {
      vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" });
      vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: JAN });
      render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
      await screen.findByRole("button", { name: "Spróbuj ponownie" });
      expect(told).toEqual([]);

      vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: cart() });
      await act(async () => {
        fireEvent.click(screen.getByRole("button", { name: "Spróbuj ponownie" }));
      });
      expect(told).toEqual([JAN]);

      cleanup();
      told.length = 0;
      vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: null });
      render(<CheckoutPage providers={PROVIDERS} pendingOrderNumber={null} />);
      await screen.findByLabelText("E-mail");
      expect(told).toEqual([null]);
    });

  });
});

describe("CheckoutPage while the order is being placed", () => {
  const PLACING = "Składamy zamówienie…";
  /** The text fields of a guest's form with what `fillGuestForm` types in them. */
  const GUEST_FIELDS: [string, string][] = [
    ["E-mail", GUEST_INPUT.email],
    ["Imię i nazwisko", GUEST_INPUT.fullName],
    ["Telefon", GUEST_INPUT.phone],
    ["Ulica i numer", GUEST_INPUT.street],
    ["Kod pocztowy", GUEST_INPUT.postalCode],
    ["Miejscowość", GUEST_INPUT.city],
  ];
  const providerRadio = (name: string) => screen.getByRole("radio", { name }) as HTMLInputElement;
  const form = () => submitButton().form as HTMLFormElement;
  const twoMethods = (): CartView => ({
    ...cart(),
    delivery: delivery([option(STANDARD, "Kurier standardowy", 0, 39998), option(EXPRESS, "Kurier ekspresowy", 1999, 41997)]),
  });

  /** Holds the answer of the next order; the returned function gives it. */
  function holdOrder(): (result: PlaceOrderResult) => Promise<void> {
    let answer: (result: PlaceOrderResult) => void = () => {};
    vi.mocked(placeOrder).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    return (result) => act(async () => answer(result));
  }

  /** A guest's form with two methods, the first one chosen, then the order sent from the focused button and held. */
  async function placeHeld(): Promise<(result: PlaceOrderResult) => Promise<void>> {
    await renderCheckout(twoMethods());
    fillGuestForm();
    const answer = holdOrder();
    submitButton().focus();
    await act(async () => {
      fireEvent.click(submitButton());
    });
    return answer;
  }

  it("keeps every text field as it was, read-only with aria-disabled, while the request runs", async () => {
    await placeHeld();

    for (const [label, value] of GUEST_FIELDS) {
      expect(field(label).readOnly).toBe(true);
      expect(field(label).getAttribute("aria-disabled")).toBe("true");
      expect(field(label).disabled).toBe(false);
      fireEvent.change(field(label), { target: { value: `${value}X` } });
      expect(field(label).value).toBe(value);
    }
  });

  it("blocks the links out of the checkout while the request runs, so the customer sees its result (K2)", async () => {
    const answer = await placeHeld();
    const links = [
      screen.getByRole("link", { name: "Zaloguj się" }),
      screen.getByRole("link", { name: "Edytuj koszyk" }),
      within(screen.getByRole("navigation", { name: "Ścieżka" })).getByRole("link", { name: "Koszyk" }),
      within(screen.getByRole("navigation", { name: "Etapy zamówienia" })).getByRole("link", { name: /Koszyk/ }),
    ];

    for (const link of links) {
      expect(link.getAttribute("aria-disabled")).toBe("true");
      expect(fireEvent.click(link)).toBe(false);
    }
    await answer({ status: "rate_limited" });
    for (const link of links) {
      expect(link.getAttribute("aria-disabled")).toBeNull();
    }
  });

  it("keeps the delivery method and the provider as they were: a click, the arrows and Space change nothing", async () => {
    await placeHeld();

    const radios = [deliveryRadio("Kurier standardowy"), deliveryRadio("Kurier ekspresowy"), providerRadio("Szybki przelew (demo)"), providerRadio("Karta płatnicza (demo)")];
    for (const radio of radios) {
      expect(radio.getAttribute("aria-disabled")).toBe("true");
      expect(radio.disabled).toBe(false);
    }
    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    fireEvent.click(providerRadio("Karta płatnicza (demo)"));
    for (const radio of radios) {
      // A key whose default is cancelled moves no choice: fireEvent answers false for a cancelled event.
      expect(fireEvent.keyDown(radio, { key: "ArrowDown" })).toBe(false);
      expect(fireEvent.keyDown(radio, { key: "ArrowRight" })).toBe(false);
      expect(fireEvent.keyDown(radio, { key: " " })).toBe(false);
    }

    expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
    expect(deliveryRadio("Kurier ekspresowy").checked).toBe(false);
    expect(providerRadio("Szybki przelew (demo)").checked).toBe(true);
    expect(providerRadio("Karta płatnicza (demo)").checked).toBe(false);
    expect(screen.getByTestId("checkout-total").textContent).toBe(price(39998));
  });

  it("keeps the focus on the order button, says it is placing the order, and sends one request for a click, Space and Enter", async () => {
    await placeHeld();

    expect(document.activeElement).toBe(submitButton());
    expect(submitButton().getAttribute("aria-disabled")).toBe("true");
    expect(submitButton().disabled).toBe(false);
    expect(screen.getByTestId("checkout-status").textContent).toBe(PLACING);
    expect(screen.getAllByText(PLACING)).toHaveLength(1);
    await act(async () => {
      fireEvent.click(submitButton());
      fireEvent.submit(form());
    });

    expect(placeOrder).toHaveBeenCalledTimes(1);
  });

  it("sends one request when the order is sent with Enter from a field, again and again", async () => {
    await renderCheckout();
    fillGuestForm();
    holdOrder();
    field("Miejscowość").focus();
    await act(async () => {
      fireEvent.submit(form());
      fireEvent.submit(form());
    });
    await act(async () => {
      fireEvent.submit(form());
    });

    expect(placeOrder).toHaveBeenCalledTimes(1);
    expect(document.activeElement).toBe(field("Miejscowość"));
  });

  it.each<[string, PlaceOrderResult]>([
    ["a 429", { status: "rate_limited" }],
    ["a 422", { status: "invalid", violations: [{ propertyPath: "phone", title: "Podaj 9-cyfrowy numer telefonu." }] }],
  ])("unlocks everything after %s and keeps the fields, the method, the provider and the code", async (_name, result) => {
    await renderCheckout(twoMethods());
    fillGuestForm();
    fireEvent.change(screen.getByLabelText("Kod rabatowy"), { target: { value: "LATO15" } });
    const answer = holdOrder();
    await act(async () => {
      fireEvent.click(submitButton());
    });
    await answer(result);

    expect(screen.getByTestId("checkout-status").textContent).toBe("");
    expect(submitButton().getAttribute("aria-disabled")).toBeNull();
    for (const [label, value] of GUEST_FIELDS) {
      expect(field(label).readOnly).toBe(false);
      expect(field(label).getAttribute("aria-disabled")).toBeNull();
      expect(field(label).value).toBe(value);
    }
    expect(deliveryRadio("Kurier ekspresowy").getAttribute("aria-disabled")).toBeNull();
    expect(providerRadio("Karta płatnicza (demo)").getAttribute("aria-disabled")).toBeNull();
    expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
    expect(providerRadio("Szybki przelew (demo)").checked).toBe(true);
    expect((screen.getByLabelText("Kod rabatowy") as HTMLInputElement).value).toBe("LATO15");

    // Unlocked, the choices and the fields change again.
    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    expect(deliveryRadio("Kurier ekspresowy").checked).toBe(true);
    type("Telefon", "600 100 201");
    expect(field("Telefon").value).toBe("600 100 201");
  });

  it("is still locked when it goes to the page of the provider after a success", async () => {
    let lockedWhenLeaving: (string | boolean | null)[] = [];
    vi.mocked(navigateTo).mockImplementation(() => {
      lockedWhenLeaving = [submitButton().getAttribute("aria-disabled"), field("Telefon").readOnly, deliveryRadio("Kurier standardowy").getAttribute("aria-disabled")];
    });
    const answer = await placeHeld();
    await answer({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });

    expect(navigateTo).toHaveBeenCalledWith(REDIRECT_URL);
    expect(lockedWhenLeaving).toEqual(["true", true, "true"]);
    expect(screen.getByTestId("checkout-status").textContent).toBe(PLACING);
  });

  // After an answer the focus goes to the message, or to the first wrong field or group; the errors of the fields are
  // tied to them by aria-describedby, not announced as alerts.
  describe("the focus after a refusal", () => {
    const INVALID: PlaceOrderResult = { status: "invalid", violations: [{ propertyPath: "phone", title: "Podaj 9-cyfrowy numer telefonu." }] };

    /** Sends the order with Enter from „Miejscowość” (the focus is on the field), held. */
    async function sendFromTheCity(): Promise<(result: PlaceOrderResult) => Promise<void>> {
      await renderCheckout();
      fillGuestForm();
      const answer = holdOrder();
      field("Miejscowość").focus();
      await act(async () => {
        fireEvent.submit(form());
      });
      expect(document.activeElement).toBe(field("Miejscowość"));
      return answer;
    }

    it("goes to the first wrong field after a 422 of an order sent with Enter; its error is described, not an alert", async () => {
      const answer = await sendFromTheCity();
      await answer(INVALID);

      expect(document.activeElement).toBe(field("Telefon"));
      expect(screen.queryByRole("alert")).toBeNull();
      expect(document.getElementById(field("Telefon").getAttribute("aria-describedby") ?? "")?.textContent).toBe("Podaj 9-cyfrowy numer telefonu.");
    });

    it("goes to the first provider after a 422 of the provider", async () => {
      const answer = await sendFromTheCity();
      await answer({ status: "invalid", violations: [{ propertyPath: "provider", title: "Wybierz sposób płatności." }] });

      const group = screen.getByRole("radiogroup", { name: "Sposób płatności" });
      expect(document.activeElement).toBe(providerRadio("Szybki przelew (demo)"));
      expect(document.getElementById(group.getAttribute("aria-describedby") ?? "")?.textContent).toBe("Wybierz sposób płatności.");
    });

    it("goes to the message after an answer also when the customer moved the focus during the request", async () => {
      const answer = await sendFromTheCity();
      field("Kod pocztowy").focus();
      await answer({ status: "rate_limited" });

      expect(document.activeElement).toBe(screen.getByRole("alert"));
    });
  });

  describe("both choices missing (#345)", () => {
    const CHOOSE_DELIVERY = "Wybierz sposób dostawy.";
    const CHOOSE_PROVIDER = "Wybierz sposób płatności.";
    const providerGroup = () => screen.getByRole("radiogroup", { name: "Sposób płatności" });

    /** Every field of a guest, with no choice of the delivery or the payment. */
    const typeFields = () => {
      type("E-mail", "anna.nowak@example.com");
      type("Imię i nazwisko", "Anna Nowak");
      type("Telefon", "600 100 200");
      type("Ulica i numer", "ul. Długa 5/3");
      type("Kod pocztowy", "00-950");
      type("Miejscowość", "Warszawa");
    };

    it("with an empty form marks every empty field and both choices at once, with the focus on the first field; nothing is ordered", async () => {
      await renderCheckout(twoMethods(), null, undefined, false);
      type("Telefon", "   ");
      await act(async () => {
        fireEvent.click(submitButton());
      });

      expect(placeOrder).not.toHaveBeenCalled();
      const messages: [string, string][] = [
        ["E-mail", "Adres e-mail jest wymagany."],
        ["Imię i nazwisko", "Imię i nazwisko są wymagane."],
        ["Telefon", "Numer telefonu jest wymagany."],
        ["Ulica i numer", "Ulica i numer są wymagane."],
        ["Kod pocztowy", "Kod pocztowy jest wymagany."],
        ["Miejscowość", "Miejscowość jest wymagana."],
      ];
      for (const [label, message] of messages) {
        expect(field(label).getAttribute("aria-invalid")).toBe("true");
        expect(document.getElementById(field(label).getAttribute("aria-describedby") ?? "")?.textContent).toBe(message);
      }
      expect(within(deliveryGroup()).getByText(CHOOSE_DELIVERY)).toBeTruthy();
      expect(within(providerGroup()).getByText(CHOOSE_PROVIDER)).toBeTruthy();
      expect(document.activeElement).toBe(field("E-mail"));
    });

    it("marks only the empty fields of a signed-in customer, who has no e-mail field, with the focus on the first of them", async () => {
      await renderCheckout(twoMethods(), { name: "Anna", email: "anna@example.com", buyer: "b" });
      type("Imię i nazwisko", "Anna Nowak");
      type("Telefon", "600 100 200");
      type("Ulica i numer", "");
      type("Kod pocztowy", "00-950");
      type("Miejscowość", "Warszawa");
      await act(async () => {
        fireEvent.click(submitButton());
      });

      expect(placeOrder).not.toHaveBeenCalled();
      expect(screen.queryByLabelText("E-mail")).toBeNull();
      const invalid = Array.from(document.querySelectorAll("main input[aria-invalid=true]"), (input) => input.id);
      expect(invalid).toEqual(["checkout-street"]);
      expect(document.activeElement).toBe(field("Ulica i numer"));
      expect(within(providerGroup()).getByText(CHOOSE_PROVIDER)).toBeTruthy();
    });

    it("shows both messages with one click, marks both groups and puts the focus on the first method; nothing is ordered", async () => {
      await renderCheckout(twoMethods(), null, undefined, false);
      typeFields();
      await act(async () => {
        fireEvent.click(submitButton());
      });

      expect(placeOrder).not.toHaveBeenCalled();
      const deliveryMessage = within(deliveryGroup()).getByText(CHOOSE_DELIVERY);
      const providerMessage = within(providerGroup()).getByText(CHOOSE_PROVIDER);
      expect(deliveryGroup().getAttribute("aria-invalid")).toBe("true");
      expect(deliveryGroup().getAttribute("aria-describedby")).toBe(deliveryMessage.id);
      expect(providerGroup().getAttribute("aria-invalid")).toBe("true");
      expect(providerGroup().getAttribute("aria-describedby")).toBe(providerMessage.id);
      expect(document.activeElement).toBe(deliveryRadio("Kurier standardowy"));
    });

    it("with only the provider missing asks for it alone, with the focus on its first option", async () => {
      await renderCheckout(twoMethods());
      typeFields();
      await act(async () => {
        fireEvent.click(submitButton());
      });

      expect(placeOrder).not.toHaveBeenCalled();
      expect(screen.queryByText(CHOOSE_DELIVERY)).toBeNull();
      expect(deliveryGroup().getAttribute("aria-invalid")).toBeNull();
      expect(within(providerGroup()).getByText(CHOOSE_PROVIDER)).toBeTruthy();
      expect(document.activeElement).toBe(providerRadio("Szybki przelew (demo)"));
    });

  });
});

describe("CheckoutPage delivery method", () => {
  const CHOOSE_DELIVERY = "Wybierz sposób dostawy.";
  const UNAVAILABLE = "Wybrany sposób dostawy jest niedostępny. Wybierz inny.";
  /** Two methods: a paid one with a threshold and an amount missing to it, and a free one. The totals are the API's. */
  const twoMethods = (): CartView => ({
    ...cart(),
    delivery: {
      fromGross: 0,
      missingToFreeGross: null,
      options: [
        option(STANDARD, "Kurier standardowy", 1999, 41997, { freeFromGross: 50000, missingToFreeGross: 10002 }),
        option(EXPRESS, "Kurier ekspresowy", 0, 39998, { description: "Dostawa następnego dnia roboczego" }),
      ],
    },
  });
  const summary = () => screen.getByRole("region", { name: "Podsumowanie zamówienia" });

  it("offers the methods of the cart in a group „Sposób dostawy” with a label of each: name, description, cost or „Darmowa” and the amount missing to free delivery", async () => {
    await renderCheckout(twoMethods(), null, undefined, false);

    const fieldset = deliveryGroup();
    expect(fieldset.tagName).toBe("FIELDSET");
    expect(fieldset.querySelector("legend")?.textContent).toBe("Sposób dostawy");
    const radios = within(fieldset).getAllByRole("radio") as HTMLInputElement[];
    expect(radios.map((radio) => radio.checked)).toEqual([false, false]);
    expect(new Set(radios.map((radio) => radio.name)).size).toBe(1);
    const [paid, free] = radios.map((radio) => radio.labels?.[0]?.textContent ?? "");
    expect(paid).toContain("Kurier standardowy");
    expect(paid).toContain("Dostawa w 2–3 dni robocze");
    expect(paid).toContain(price(1999));
    expect(paid).toContain(`Do darmowej dostawy brakuje ${price(10002)}`);
    expect(paid).not.toContain("Darmowa");
    expect(free).toContain("Kurier ekspresowy");
    expect(free).toContain("Dostawa następnego dnia roboczego");
    expect(free).toContain("Darmowa");
    expect(free).not.toContain("Do darmowej dostawy brakuje");
  });

  it("without a choice says „Wybierz sposób dostawy” in the summary instead of the delivery and of the total", async () => {
    await renderCheckout(twoMethods(), null, undefined, false);

    expect(within(summary()).getByTestId("checkout-delivery").textContent).toBe("Wybierz sposób dostawy");
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe("Wybierz sposób dostawy");
  });

  it("shows the cost of the chosen method and its total as the API gave them, „Darmowa” for a free one", async () => {
    await renderCheckout(twoMethods(), null, undefined, false);

    fireEvent.click(deliveryRadio("Kurier standardowy"));
    expect(within(summary()).getByTestId("checkout-delivery").textContent).toBe(price(1999));
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe(price(41997));

    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    expect(within(summary()).getByTestId("checkout-delivery").textContent).toBe("Darmowa");
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe(price(39998));
  });

  it("sends the chosen method and its total as the expected total", async () => {
    await renderCheckout(twoMethods(), null, undefined, false);
    fillGuestForm();
    fireEvent.click(deliveryRadio("Kurier standardowy"));
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });

    expect(placeOrder).toHaveBeenCalledWith({ ...GUEST_INPUT, deliveryMethodId: STANDARD, expectedTotalGross: 41997 }, expect.any(String));
  });

  it("makes a new key when another method is chosen", async () => {
    await renderCheckout(twoMethods(), null, undefined, false);
    fillGuestForm();
    fireEvent.click(deliveryRadio("Kurier standardowy"));
    await submit({ status: "rate_limited" });
    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    await submit({ status: "rate_limited" });

    const [first, second] = vi.mocked(placeOrder).mock.calls;
    expect(second[1]).not.toBe(first[1]);
    expect(second[0]).toMatchObject({ deliveryMethodId: EXPRESS, expectedTotalGross: 39998 });
  });

  it("has no delivery section for a cart without anything to buy and keeps the message of the empty cart", async () => {
    await renderCheckout(cart(0, []), null, undefined, false);

    expect(screen.queryByRole("group", { name: "Sposób dostawy" })).toBeNull();
    expect(screen.getByText("Twój koszyk jest pusty.")).toBeTruthy();
  });

  it("on a 409 of an unavailable method shows its detail above the form, reads the methods again and makes a new key; a method that is gone is no longer chosen", async () => {
    await renderCheckout(twoMethods(), null, undefined, false);
    fillGuestForm();
    fireEvent.click(deliveryRadio("Kurier standardowy"));
    const withoutStandard: CartView = { ...twoMethods(), delivery: delivery([option(EXPRESS, "Kurier ekspresowy", 0, 39998)]) };
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: withoutStandard });
    await submit({ status: "conflict", reason: "delivery_method_unavailable", detail: UNAVAILABLE });

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain(UNAVAILABLE);
    expect(document.activeElement).toBe(alert);
    expect(within(deliveryGroup()).getAllByRole("radio")).toHaveLength(1);
    expect(deliveryRadio("Kurier ekspresowy").checked).toBe(false);
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe("Wybierz sposób dostawy");

    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const [first, second] = vi.mocked(placeOrder).mock.calls;
    expect(second[1]).not.toBe(first[1]);
    expect(second[0]).toMatchObject({ deliveryMethodId: EXPRESS, expectedTotalGross: 39998 });
  });

  describe("when the summary cannot be read after a 409 of an unavailable method (K8)", () => {
    const STALE = "Podsumowanie może być nieaktualne: nie udało się go odczytać. Odśwież je, zanim złożysz zamówienie.";
    const refreshButton = () => screen.getByRole("button", { name: "Odśwież podsumowanie" });
    const withoutStandard = (): CartView => ({ ...twoMethods(), delivery: delivery([option(EXPRESS, "Kurier ekspresowy", 0, 39998)]) });

    async function refuseUnread() {
      await renderCheckout(twoMethods(), null, undefined, false);
      fillGuestForm();
      fireEvent.click(deliveryRadio("Kurier standardowy"));
      vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" });
      await submit({ status: "conflict", reason: "delivery_method_unavailable", detail: UNAVAILABLE });
    }

    async function refresh(read: Awaited<ReturnType<typeof loadCart>>) {
      vi.mocked(loadCart).mockResolvedValueOnce(read);
      await act(async () => {
        fireEvent.click(refreshButton());
      });
    }

    it("says the summary may be out of date and blocks the order till it is read: a click orders nothing and goes to the refresh", async () => {
      await refuseUnread();

      expect(screen.getByText(STALE)).toBeTruthy();
      expect(submitButton().getAttribute("aria-disabled")).toBe("true");
      await act(async () => {
        fireEvent.click(submitButton());
      });
      expect(placeOrder).toHaveBeenCalledTimes(1);
      expect(document.activeElement).toBe(refreshButton());
    });

    it("keeps the order blocked when the refresh fails too, and says so where the customer pressed", async () => {
      await refuseUnread();
      await refresh({ status: "failed" });

      expect(screen.getByText(STALE)).toBeTruthy();
      expect(screen.getByText("Nie udało się odświeżyć podsumowania. Spróbuj ponownie za chwilę.").getAttribute("role")).toBe("status");
      expect(submitButton().getAttribute("aria-disabled")).toBe("true");

      // A second failure empties the status while it reads and sets the text again, so a screen reader says it again.
      let answer: (read: Awaited<ReturnType<typeof loadCart>>) => void = () => {};
      vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
      await act(async () => {
        fireEvent.click(refreshButton());
      });
      expect(screen.queryByText("Nie udało się odświeżyć podsumowania. Spróbuj ponownie za chwilę.")).toBeNull();
      await act(async () => answer({ status: "failed" }));
      expect(screen.getByText("Nie udało się odświeżyć podsumowania. Spróbuj ponownie za chwilę.")).toBeTruthy();
      await act(async () => {
        fireEvent.click(submitButton());
      });
      expect(placeOrder).toHaveBeenCalledTimes(1);
    });

    it("after a refresh that finds another summary tells the changes, and orders what was read only on the next click, with a new key", async () => {
      await refuseUnread();
      await refresh({ status: "ok", data: withoutStandard() });

      expect(screen.queryByText(STALE)).toBeNull();
      expect(screen.getByRole("alert").textContent).toContain("Podsumowanie zmieniło się od ostatniego odczytu. Nie złożyliśmy zamówienia.");
      expect(placeOrder).toHaveBeenCalledTimes(1);
      fireEvent.click(deliveryRadio("Kurier ekspresowy"));
      await submit({ status: "ok", number: "R-100001", redirectUrl: null });
      const [first, second] = vi.mocked(placeOrder).mock.calls;
      expect(second[0]).toMatchObject({ deliveryMethodId: EXPRESS, expectedTotalGross: 39998 });
      expect(second[1]).not.toBe(first[1]);
    });

    it("after a refresh that finds the same summary says it is current and puts the focus on the order button", async () => {
      await refuseUnread();
      await refresh({ status: "ok", data: twoMethods() });

      expect(screen.queryByText(STALE)).toBeNull();
      expect(within(summary()).getByTestId("checkout-summary-status").textContent).toBe("Podsumowanie jest aktualne.");
      expect(document.activeElement).toBe(submitButton());
      expect(submitButton().getAttribute("aria-disabled")).toBeNull();
    });

    it("unblocks the order with a code applied in the stale checkout: the summary read with it is the one ordered (K13)", async () => {
      await refuseUnread();
      const withCode: CartView = asQuoted({
        ...withoutStandard(),
        totals: { subtotalGross: 39998, discountGross: 4000, gross: 35998, currency: "PLN", itemCount: 2 },
        discount: { status: "applied", code: "WITAJ10", amountGross: 4000, kind: "percent", value: 10 },
        delivery: delivery([option(EXPRESS, "Kurier ekspresowy", 0, 35998)]),
      });
      vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: withCode });
      fireEvent.change(screen.getByLabelText("Kod rabatowy"), { target: { value: "witaj10" } });
      await act(async () => {
        fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
      });

      expect(screen.queryByText(STALE)).toBeNull();
      fireEvent.click(deliveryRadio("Kurier ekspresowy"));
      await submit({ status: "ok", number: "R-100001", redirectUrl: null });
      const [first, second] = vi.mocked(placeOrder).mock.calls;
      expect(second[0]).toMatchObject({ discountCode: "witaj10", deliveryMethodId: EXPRESS, expectedTotalGross: 35998 });
      expect(second[1]).not.toBe(first[1]);
    });
  });

  it("shows a 422 at the delivery method (a checkout from before the delivery) in the message above the form", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({
      status: "invalid",
      violations: [{ propertyPath: "deliveryMethodId", title: "Kasa została zaktualizowana. Odśwież stronę i wybierz sposób dostawy." }],
    });

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain("Kasa została zaktualizowana. Odśwież stronę i wybierz sposób dostawy.");
    expect(document.activeElement).toBe(alert);
  });
});

describe("CheckoutPage delivery states", () => {
  const UNAVAILABLE = "Wybrany sposób dostawy jest niedostępny. Wybierz inny.";
  const NO_METHODS = "Nie możemy teraz przyjąć zamówienia: brak dostępnych sposobów dostawy. Spróbuj później.";
  const summary = () => screen.getByRole("region", { name: "Podsumowanie zamówienia" });
  const live = () => within(summary()).getByTestId("checkout-summary-status");
  const codeField = () => screen.getByLabelText("Kod rabatowy") as HTMLInputElement;

  /** The goods are 500,00 zł; the standard method is free from 300,00 zł, the express one never. Totals are the API's. */
  const above = (): CartView => ({
    ...cart(50000, [line(A, "Buty trailowe", "czarne, 42", 1, 50000)]),
    delivery: delivery([
      option(STANDARD, "Kurier standardowy", 0, 50000, { freeFromGross: 30000 }),
      option(EXPRESS, "Kurier ekspresowy", 3999, 53999, { description: "Dostawa następnego dnia roboczego" }),
    ]),
  });
  /** The same cart after a code that takes 250,00 zł off: the goods are below the threshold, the delivery is paid. */
  const below = (): CartView =>
    asQuoted({
      ...cart(25000, [line(A, "Buty trailowe", "czarne, 42", 1, 50000)]),
      totals: { subtotalGross: 50000, discountGross: 25000, gross: 25000, currency: "PLN", itemCount: 1 },
      discount: { status: "applied", code: "POL50", amountGross: 25000, kind: "percent", value: 50 },
      delivery: delivery([
        option(STANDARD, "Kurier standardowy", 1999, 26999, { freeFromGross: 30000, missingToFreeGross: 5000 }),
        option(EXPRESS, "Kurier ekspresowy", 3999, 28999, { description: "Dostawa następnego dnia roboczego" }),
      ]),
    });

  async function applyCode(view: CartView) {
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: view });
    fireEvent.change(codeField(), { target: { value: "pol50" } });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Zastosuj" }));
    });
  }
  async function removeCode(view: CartView) {
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: view });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Usuń kod" }));
    });
  }

  it("chooses the only method itself, so the order can be placed without a click on it", async () => {
    await renderCheckout(cart(), null, undefined, false);

    expect(deliveryRadio("Kurier standardowy").checked).toBe(true);
    expect(within(summary()).getByTestId("checkout-delivery").textContent).toBe("Darmowa");
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe(price(39998));
    fillGuestForm();
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    expect(placeOrder).toHaveBeenCalledWith(GUEST_INPUT, expect.any(String));
  });

  it("chooses nothing among several methods", async () => {
    await renderCheckout(above(), null, undefined, false);

    expect((within(deliveryGroup()).getAllByRole("radio") as HTMLInputElement[]).map((radio) => radio.checked)).toEqual([false, false]);
  });

  it("keeps the chosen method when the summary is read again with a code and the method is still offered", async () => {
    await renderCheckout(above(), null, undefined, false);
    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    await applyCode(below());

    expect(deliveryRadio("Kurier ekspresowy").checked).toBe(true);
    expect(deliveryRadio("Kurier standardowy").checked).toBe(false);
    expect(within(summary()).getByTestId("checkout-delivery").textContent).toBe(price(3999));
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe(price(28999));
  });

  it("drops the chosen method when a code reads the summary without it, and does not choose it again when it is offered later", async () => {
    await renderCheckout(above(), null, undefined, false);
    fireEvent.click(deliveryRadio("Kurier standardowy"));
    const withoutStandard: CartView = { ...below(), delivery: delivery([option(EXPRESS, "Kurier ekspresowy", 3999, 28999)]) };
    await applyCode(withoutStandard);

    expect(within(deliveryGroup()).getAllByRole("radio")).toHaveLength(1);
    expect(deliveryRadio("Kurier ekspresowy").checked).toBe(false);
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe("Wybierz sposób dostawy");

    await removeCode(above());
    expect((within(deliveryGroup()).getAllByRole("radio") as HTMLInputElement[]).map((radio) => radio.checked)).toEqual([false, false]);
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe("Wybierz sposób dostawy");
  });

  it("shows the lost free delivery at once in the options and the summary and announces it in the live region of the summary", async () => {
    await renderCheckout(above(), null, undefined, false);
    fireEvent.click(deliveryRadio("Kurier standardowy"));
    expect(live().textContent).toBe("");
    expect(live().getAttribute("role")).toBe("status");
    expect(within(summary()).getByTestId("checkout-delivery").textContent).toBe("Darmowa");

    await applyCode(below());

    const label = deliveryRadio("Kurier standardowy").labels?.[0]?.textContent ?? "";
    expect(label).toContain(price(1999));
    expect(label).toContain(`Do darmowej dostawy brakuje ${price(5000)}`);
    expect(label).not.toContain("Darmowa");
    expect(within(summary()).getByTestId("checkout-delivery").textContent).toBe(price(1999));
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe(price(26999));
    expect(live().textContent).toBe(`Dostawa „Kurier standardowy” nie jest już darmowa, kosztuje ${price(1999)}. Do darmowej dostawy brakuje ${price(5000)}.`);
  });

  it("says nothing in the live region when the delivery of the chosen method did not change", async () => {
    await renderCheckout(above(), null, undefined, false);
    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    await applyCode(below());

    expect(live().textContent).toBe("");
  });

  it("shows „Darmowa” and no amount missing to free delivery for an option with the cost 0", async () => {
    const view: CartView = { ...cart(), delivery: delivery([option(STANDARD, "Kurier standardowy", 0, 39998, { freeFromGross: 30000, missingToFreeGross: 5000 })]) };
    await renderCheckout(view, null, undefined, false);

    const label = deliveryRadio("Kurier standardowy").labels?.[0]?.textContent ?? "";
    expect(label).toContain("Darmowa");
    expect(label).not.toContain("Do darmowej dostawy brakuje");
  });

  it.each([
    ["no active delivery method", (): CartView => ({ ...cart(), delivery: delivery([]) })],
    ["an answer without delivery (the API from before it)", (): CartView => ({ ...cart(), delivery: undefined as unknown as CartView["delivery"] })],
  ])("with %s says that the order cannot be placed and locks the button", async (_name, view) => {
    await renderCheckout(view(), null, undefined, false);

    const alert = screen.getByText(NO_METHODS);
    expect(alert.closest("[data-slot='alert']")).not.toBeNull();
    expect(screen.queryByRole("group", { name: "Sposób dostawy" })).toBeNull();
    expect(submitButton().disabled).toBe(true);
    fillGuestForm();
    await act(async () => {
      fireEvent.submit(submitButton().form as HTMLFormElement);
    });
    expect(placeOrder).not.toHaveBeenCalled();
  });

  it("has no alert about the methods for a cart without anything to buy", async () => {
    await renderCheckout(cart(0, []), null, undefined, false);

    expect(screen.queryByText(NO_METHODS)).toBeNull();
  });

  it("after a 409 of an unavailable method keeps the message focused and the key new, and does not choose the method that is gone when it comes back", async () => {
    await renderCheckout(above(), null, undefined, false);
    fillGuestForm();
    fireEvent.click(deliveryRadio("Kurier standardowy"));
    vi.mocked(loadCart).mockResolvedValue({ status: "ok", data: { ...above(), delivery: delivery([option(EXPRESS, "Kurier ekspresowy", 3999, 53999)]) } });
    await submit({ status: "conflict", reason: "delivery_method_unavailable", detail: UNAVAILABLE });

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain(UNAVAILABLE);
    expect(document.activeElement).toBe(alert);
    expect(within(summary()).getByTestId("checkout-total").textContent).toBe("Wybierz sposób dostawy");

    await applyCode(below());
    expect((within(deliveryGroup()).getAllByRole("radio") as HTMLInputElement[]).map((radio) => radio.checked)).toEqual([false, false]);
    fireEvent.click(deliveryRadio("Kurier ekspresowy"));
    await submit({ status: "rate_limited" });
    const [first, second] = vi.mocked(placeOrder).mock.calls;
    expect(second[1]).not.toBe(first[1]);
  });
});

describe("CheckoutPage payment provider", () => {
  const group = () => screen.getByRole("radiogroup", { name: "Sposób płatności" });
  const CHOOSE = "Wybierz sposób płatności.";

  it("offers the providers of the API in a required group with no default", async () => {
    await renderCheckout();

    const radios = within(group()).getAllByRole("radio") as HTMLInputElement[];
    expect(radios.map((radio) => radio.labels?.[0]?.textContent)).toEqual(["Szybki przelew (demo)", "Karta płatnicza (demo)"]);
    expect(radios.map((radio) => radio.checked)).toEqual([false, false]);
    expect(group().getAttribute("aria-required")).toBe("true");
  });

  it("clears the message when a provider is chosen and sends the choice", async () => {
    await renderCheckout();
    fillGuestForm();
    choose("Karta płatnicza (demo)");
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });

    expect(vi.mocked(placeOrder).mock.calls[0][0].provider).toBe("demo-card");
    expect(screen.queryByText(CHOOSE)).toBeNull();
  });

  it("goes to the page of the provider when the order has an address, and keeps the button locked", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });

    expect(navigateTo).toHaveBeenCalledWith(REDIRECT_URL);
    expect(push).not.toHaveBeenCalled();
    expect(announced).toEqual([0]);
    expect(submitButton().getAttribute("aria-disabled")).toBe("true");
    expect(field("Telefon").readOnly).toBe(true);
  });

  it("goes to the confirmation page when the payment could not be started", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });

    expect(push).toHaveBeenCalledWith("/checkout/confirmation");
    expect(navigateTo).not.toHaveBeenCalled();
  });

  it("keeps the key of the order when the provider changes between two clicks", async () => {
    await renderCheckout();
    fillGuestForm();
    const formKey = key(keys);
    await submit({ status: "rate_limited" });
    choose("Karta płatnicza (demo)");
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });

    expect(vi.mocked(placeOrder).mock.calls.map((call) => call[1])).toEqual([formKey, formKey]);
    expect(vi.mocked(placeOrder).mock.calls.map((call) => call[0].provider)).toEqual(["demo-transfer", "demo-card"]);
  });

  it("shows a 422 for the provider at the group", async () => {
    await renderCheckout();
    fillGuestForm();
    await submit({ status: "invalid", violations: [{ propertyPath: "provider", title: CHOOSE }] });

    expect(screen.getByText(CHOOSE).id).toBe(group().getAttribute("aria-describedby"));
    expect(screen.queryByRole("alert")).toBeNull();
    expect(document.activeElement).toBe(within(group()).getAllByRole("radio")[0]);
  });

  it.each([
    ["could not be read", null],
    ["is empty", []],
  ])("says payments are unavailable instead of the button when the list of providers %s", async (_name, providers) => {
    await renderCheckout(cart(), null, { providers, pendingOrderNumber: null });

    expect(screen.getByText("Płatności są chwilowo niedostępne. Spróbuj za chwilę.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" })).toBeNull();
    expect(screen.queryByRole("radiogroup")).toBeNull();
  });
});

describe("CheckoutPage with an order waiting for its payment", () => {
  it("offers to pay the order next to the message about the empty cart", async () => {
    await renderCheckout(cart(0, []), null, { providers: PROVIDERS, pendingOrderNumber: "R-100001" });

    expect(screen.getByText("Twój koszyk jest pusty.")).toBeTruthy();
    expect(screen.getByRole("link", { name: "Opłać zamówienie R-100001" }).getAttribute("href")).toBe("/checkout/confirmation");
  });

  it("does not offer it without such an order", async () => {
    await renderCheckout(cart(0, []));

    expect(screen.queryByRole("link", { name: /^Opłać zamówienie/ })).toBeNull();
  });

  it("does not offer it above a cart that can be ordered", async () => {
    await renderCheckout(cart(), null, { providers: PROVIDERS, pendingOrderNumber: "R-100001" });

    expect(screen.queryByRole("link", { name: /^Opłać zamówienie/ })).toBeNull();
  });
});

describe("CheckoutPage discount code", () => {
  const REJECTIONS = [
    ["invalid", "Ten kod jest nieprawidłowy albo nieaktywny.", null],
    ["used_up", "Ten kod został już wykorzystany.", null],
    ["below_minimum", "Ten kod działa przy zamówieniu od 300,00 zł.", 30000],
  ] as const;
  // Rejected only in the summary: the API still places the order without the code, so there is no 409 for them.
  const SOFT_REJECTIONS = [
    ["not_combinable", "Ten kod nie łączy się z rabatem koszyka, który jest korzystniejszy."],
    ["no_eligible_items", "Ten kod nie obejmuje produktów z promocją w koszyku."],
  ] as const;

  const applied = (code: string, amountGross: number): NonNullable<CartView["discount"]> => ({
    status: "applied",
    code,
    amountGross,
    kind: "percent",
    value: 10,
  });
  const rejected = (code: string, reason: NonNullable<CartView["discount"]> extends infer D ? D extends { status: "rejected"; reason: infer R } ? R : never : never, detail: string, minimumOrderGross: number | null) => ({
    status: "rejected" as const,
    code,
    reason,
    detail,
    minimumOrderGross,
  });
  /** The cart of the API with a code: the lines as they are, the totals after the discount. */
  const discounted = (code: string, subtotal: number, amount: number): CartView =>
    asQuoted({
      ...cart(subtotal - amount),
      totals: { subtotalGross: subtotal, discountGross: amount, gross: subtotal - amount, currency: "PLN", itemCount: 2 },
      discount: applied(code, amount),
    });
  const withRejection = (reason: NonNullable<CartView["discount"]> extends infer D ? D extends { status: "rejected"; reason: infer R } ? R : never : never, detail: string, minimum: number | null): CartView => ({
    ...cart(),
    discount: rejected("LATO15", reason, detail, minimum),
  });

  const codeField = () => screen.getByLabelText("Kod rabatowy") as HTMLInputElement;
  const applyButton = () => screen.getByRole("button", { name: "Zastosuj" }) as HTMLButtonElement;
  const removeButton = () => screen.getByRole("button", { name: "Usuń kod" });
  const total = () => screen.getByTestId("checkout-total").textContent;

  async function apply(code: string, answer: Awaited<ReturnType<typeof loadCart>>) {
    vi.mocked(loadCart).mockResolvedValueOnce(answer);
    fireEvent.change(codeField(), { target: { value: code } });
    await act(async () => {
      fireEvent.click(applyButton());
    });
  }
  const applyOk = (code: string, view: CartView) => apply(code, { status: "ok", data: view });

  it("offers the field below the summary, labelled, limited to 64 characters, with the button „Zastosuj”", async () => {
    await renderCheckout();

    const input = codeField();
    expect(input.maxLength).toBe(64);
    expect(input.value).toBe("");
    expect(applyButton().type).toBe("submit");
    const summary = screen.getByRole("region", { name: "Podsumowanie zamówienia" });
    expect(summary.compareDocumentPosition(input) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Usuń kod" })).toBeNull();
  });

  it.each([
    ["an empty cart", cart(0, [])],
    ["excluded lines", cart(1000, [line(A, "Buty", "", 1, 1000), line(B, "Baton", "", 1, 0, { state: "no_price", unitPrice: null, lineTotal: null })], true)],
  ])("has no field with %s", async (_name, view) => {
    await renderCheckout(view);

    expect(screen.queryByLabelText("Kod rabatowy")).toBeNull();
    expect(screen.queryByRole("button", { name: "Zastosuj" })).toBeNull();
  });

  it("applies a code by reloading the summary with it: the discount line, the total after the discount, „Usuń kod” instead of the field", async () => {
    await renderCheckout();
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));

    expect(loadCart).toHaveBeenLastCalledWith("witaj10");
    expect(screen.getByTestId("checkout-discount").textContent).toBe(`Kod WITAJ10: −${price(4000)}`);
    expect(total()).toBe(price(35998));
    expect(screen.getByTestId("checkout-line-total").textContent).toBe(price(39998));
    expect(screen.queryByLabelText("Kod rabatowy")).toBeNull();
    expect(document.activeElement).toBe(removeButton());
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("leaves the focus on a field of the form the customer moved to while the code was checked", async () => {
    await renderCheckout();
    let answer: (value: Awaited<ReturnType<typeof loadCart>>) => void = () => {};
    vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    fireEvent.change(codeField(), { target: { value: "WITAJ10" } });
    fireEvent.click(applyButton());
    field("Telefon").focus();
    await act(async () => answer({ status: "ok", data: discounted("WITAJ10", 39998, 4000) }));

    expect(screen.getByTestId("checkout-discount")).toBeTruthy();
    expect(document.activeElement).toBe(field("Telefon"));
  });

  it("trims the code before it is sent", async () => {
    await renderCheckout();
    await applyOk("  WITAJ10 ", discounted("WITAJ10", 39998, 4000));

    expect(loadCart).toHaveBeenLastCalledWith("WITAJ10");
  });

  it("applies the code with the Enter key of the field and does not order", async () => {
    await renderCheckout();
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: discounted("WITAJ10", 39998, 4000) });
    fireEvent.change(codeField(), { target: { value: "WITAJ10" } });
    await act(async () => {
      fireEvent.submit(codeField().closest("form") as HTMLFormElement);
    });

    expect(screen.getByTestId("checkout-discount")).toBeTruthy();
    expect(placeOrder).not.toHaveBeenCalled();
  });

  it("asks for a code without a request when the field is empty or blank", async () => {
    await renderCheckout();
    fireEvent.change(codeField(), { target: { value: "   " } });
    await act(async () => {
      fireEvent.click(applyButton());
    });

    expect(screen.getByRole("alert").textContent).toBe("Wpisz kod rabatowy.");
    expect(loadCart).toHaveBeenCalledTimes(1);
    expect(document.activeElement).toBe(codeField());
  });

  it("asks for a code, like for an empty field, when the API finds the code empty after its normalisation", async () => {
    await renderCheckout();
    await applyOk("\u200B", cart());

    expect(screen.getByRole("alert").textContent).toBe("Wpisz kod rabatowy.");
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
    expect(total()).toBe(price(39998));
    expect(document.activeElement).toBe(codeField());
  });

  it.each(REJECTIONS)("shows the detail of a code rejected as %s at the field and the summary without a discount", async (reason, detail, minimum) => {
    await renderCheckout();
    await applyOk("lato15", withRejection(reason, detail, minimum));

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toBe(detail);
    expect(codeField().getAttribute("aria-invalid")).toBe("true");
    expect(codeField().getAttribute("aria-describedby")).toBe(alert.id);
    expect(codeField().value).toBe("lato15");
    expect(document.activeElement).toBe(codeField());
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
    expect(screen.queryByRole("button", { name: "Usuń kod" })).toBeNull();
    expect(total()).toBe(price(39998));
  });

  it.each(SOFT_REJECTIONS)("shows the detail of a code rejected as %s at the field and keeps the summary without a discount", async (reason, detail) => {
    await renderCheckout();
    await applyOk("lato15", withRejection(reason, detail, null));

    expect(screen.getByRole("alert").textContent).toBe(detail);
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
    expect(total()).toBe(price(39998));
  });

  it("shows the cart promotion as its own line before the code and the free delivery promotion on the delivery line, as the API gave them", async () => {
    const view: CartView = asQuoted({
      ...discounted("WITAJ10", 39998, 4000),
      cartPromotion: { name: "Rabat od 300 zł", kind: "percent", value: 10, amountGross: 3000 },
      freeDelivery: { name: "Darmowa dostawa od 200 zł", kind: "free_delivery", value: null, amountGross: null },
      delivery: delivery([option(STANDARD, "Kurier standardowy", 0, 35998, { freeFromGross: 20000 })]),
    });
    await renderCheckout(view);

    const promotion = screen.getByTestId("checkout-cart-promotion");
    expect(promotion.textContent).toBe(`Rabat od 300 zł−${price(3000)}`);
    expect(promotion.compareDocumentPosition(screen.getByTestId("checkout-discount")) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getByTestId("checkout-free-delivery").textContent).toBe("Darmowa dostawa od 200 zł");
    expect(screen.getByTestId("checkout-delivery").textContent).toBe("Darmowa");
  });

  it("shows the cart discount, the code and the free delivery of the chosen option, which the API priced with that method (R13)", async () => {
    const promotion = { name: "Rabat od 300 zł", kind: "percent" as const, value: 10, amountGross: 3000 };
    const free = { name: "Darmowa dostawa", kind: "free_delivery" as const, value: null, amountGross: null };
    const view: CartView = {
      ...discounted("WITAJ10", 39998, 4000),
      cartPromotion: promotion,
      delivery: delivery([
        option(STANDARD, "Paczkomat", 900, 33898, { cartPromotion: promotion, codeDiscountGross: 4000 }),
        option(EXPRESS, "Kurier ekspresowy", 0, 39998, { freeFromGross: 50000, freeDelivery: free }),
      ]),
    };
    await renderCheckout(view);

    fireEvent.click(screen.getByRole("radio", { name: /Kurier ekspresowy/ }));

    expect(screen.queryByTestId("checkout-cart-promotion")).toBeNull();
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
    expect(screen.getByTestId("checkout-free-delivery").textContent).toBe("Darmowa dostawa");
    expect(total()).toBe(price(39998));

    fireEvent.click(screen.getByRole("radio", { name: /Paczkomat/ }));

    expect(screen.getByTestId("checkout-cart-promotion").textContent).toBe(`Rabat od 300 zł−${price(3000)}`);
    expect(screen.getByTestId("checkout-discount").textContent).toBe(`Kod WITAJ10: −${price(4000)}`);
    expect(total()).toBe(price(33898));
  });

  describe("a valid code that wins with one method and loses with another (R13)", () => {
    const free = { name: "Darmowa dostawa", kind: "free_delivery" as const, value: null, amountGross: null };
    const NOT_COMBINABLE = "Ten kod nie łączy się z rabatem koszyka, który jest korzystniejszy.";
    /** The free delivery wins with the cheapest method (STANDARD), the code with EXPRESS: the cart is priced without it. */
    const losesWithCheapest: CartView = {
      ...cart(),
      freeDelivery: free,
      discount: rejected("WITAJ10", "not_combinable", NOT_COMBINABLE, null),
      delivery: delivery([
        option(STANDARD, "Kurier standardowy", 0, 39998, { freeFromGross: 50000, freeDelivery: free }),
        option(EXPRESS, "Kurier ekspresowy", 2000, 37998, { codeDiscountGross: 4000 }),
      ]),
    };
    /** The code wins with the cheapest method (STANDARD), the free delivery with EXPRESS. */
    const winsWithCheapest: CartView = {
      ...discounted("WITAJ10", 39998, 4000),
      delivery: delivery([
        option(STANDARD, "Kurier standardowy", 900, 36898, { codeDiscountGross: 4000 }),
        option(EXPRESS, "Kurier ekspresowy", 0, 39998, { freeFromGross: 50000, freeDelivery: free }),
      ]),
    };

    it("keeps the code, shows it with the method that uses it and orders with it and the total of that method", async () => {
      await renderCheckout();
      await applyOk("witaj10", losesWithCheapest);

      expect(screen.queryByRole("alert")).toBeNull();
      expect(removeButton()).toBeTruthy();
      // Announced as the summary says it, not as a discount taken off.
      expect(screen.getByTestId("checkout-code-status").textContent).toBe("Kod WITAJ10 nie obniża ceny z tą metodą dostawy: korzystniejsze są promocje bez niego.");
      fireEvent.click(deliveryRadio("Kurier standardowy"));
      expect(screen.queryByTestId("checkout-discount")).toBeNull();
      expect(screen.getByTestId("checkout-code-unused").textContent).toBe("Kod WITAJ10 nie obniża ceny z tą metodą dostawy: korzystniejsze są promocje bez niego.");
      expect(total()).toBe(price(39998));

      fireEvent.click(deliveryRadio("Kurier ekspresowy"));
      expect(screen.getByTestId("checkout-discount").textContent).toBe(`Kod WITAJ10: −${price(4000)}`);
      expect(screen.queryByTestId("checkout-code-unused")).toBeNull();
      expect(total()).toBe(price(37998));

      fillGuestForm();
      await submit({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });
      expect(vi.mocked(placeOrder).mock.calls[0][0]).toEqual({ ...GUEST_INPUT, deliveryMethodId: EXPRESS, expectedTotalGross: 37998, discountCode: "witaj10" });
    });

    it("keeps the code applied when the chosen method prices better without it, and orders with the total of that method", async () => {
      await renderCheckout();
      await applyOk("witaj10", winsWithCheapest);

      fireEvent.click(deliveryRadio("Kurier ekspresowy"));
      expect(screen.queryByTestId("checkout-discount")).toBeNull();
      expect(screen.getByTestId("checkout-code-unused")).toBeTruthy();
      expect(screen.getByTestId("checkout-free-delivery").textContent).toBe("Darmowa dostawa");
      expect(total()).toBe(price(39998));

      fireEvent.click(deliveryRadio("Kurier standardowy"));
      expect(screen.getByTestId("checkout-discount").textContent).toBe(`Kod WITAJ10: −${price(4000)}`);
      fireEvent.click(deliveryRadio("Kurier ekspresowy"));

      fillGuestForm();
      await submit({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });
      expect(vi.mocked(placeOrder).mock.calls[0][0]).toEqual({ ...GUEST_INPUT, deliveryMethodId: EXPRESS, expectedTotalGross: 39998, discountCode: "witaj10" });
    });

    it("rejects at the field a valid code that no method uses", async () => {
      await renderCheckout();
      await applyOk("witaj10", { ...losesWithCheapest, delivery: delivery([option(STANDARD, "Kurier standardowy", 0, 39998, { freeFromGross: 50000, freeDelivery: free })]) });

      expect(screen.getByRole("alert").textContent).toBe(NOT_COMBINABLE);
      expect(screen.queryByTestId("checkout-code-unused")).toBeNull();
    });
  });

  it("shows the text of the limit of code checks at the field after a 429, reads the summary without the code and keeps the form", async () => {
    await renderCheckout();
    await apply("lato15", { status: "rate_limited" });

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toBe("Zbyt wiele prób sprawdzenia kodu. Spróbuj ponownie za kilka minut.");
    expect(codeField().getAttribute("aria-describedby")).toBe(alert.id);
    expect(codeField().value).toBe("lato15");
    expect(document.activeElement).toBe(codeField());
    expect(loadCart).toHaveBeenLastCalledWith();
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
    expect(total()).toBe(price(39998));
  });

  it("says the code could not be checked when the API is down, and keeps the summary", async () => {
    await renderCheckout();
    await apply("WITAJ10", { status: "failed" });

    expect(screen.getByRole("alert").textContent).toBe("Nie udało się sprawdzić kodu. Spróbuj ponownie.");
    expect(total()).toBe(price(39998));
    expect(applyButton().disabled).toBe(false);
  });

  it("says the session expired when the preview answers 401", async () => {
    await renderCheckout(cart(), JAN);
    await apply("WITAJ10", { status: "unauthorized" });

    expect(screen.getByRole("alert").textContent).toContain("Twoja sesja wygasła");
  });

  it("removes the code: the summary is read again without it, the field is back, empty and focused", async () => {
    await renderCheckout();
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: cart() });
    await act(async () => {
      fireEvent.click(removeButton());
    });

    expect(loadCart).toHaveBeenLastCalledWith();
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
    expect(total()).toBe(price(39998));
    expect(codeField().value).toBe("");
    expect(document.activeElement).toBe(codeField());
  });

  it("keeps the code when it cannot be removed", async () => {
    await renderCheckout();
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "failed" });
    await act(async () => {
      fireEvent.click(removeButton());
    });

    expect(screen.getByTestId("checkout-discount")).toBeTruthy();
    expect(screen.getByRole("alert").textContent).toBe("Nie udało się odświeżyć podsumowania: kwoty mogą być nieaktualne. Naciśnij „Usuń kod”, aby spróbować ponownie.");
    expect(total()).toBe(price(35998));
  });

  it("announces the application and the removal of a code in a live region", async () => {
    await renderCheckout();
    const live = () => {
      const region = screen.getByTestId("checkout-code-status");
      expect(region.getAttribute("role")).toBe("status");
      return region.textContent;
    };
    expect(live()).toBe("");
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    expect(live()).toBe("Zastosowano kod WITAJ10.");
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: cart() });
    await act(async () => {
      fireEvent.click(removeButton());
    });
    expect(live()).toBe("Usunięto kod rabatowy.");
  });

  it("orders with the applied code and the total after the discount", async () => {
    await renderCheckout();
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    fillGuestForm();
    await submit({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });

    expect(vi.mocked(placeOrder).mock.calls[0][0]).toEqual({ ...GUEST_INPUT, expectedTotalGross: 35998, discountCode: "witaj10" });
  });

  it("orders without a code field in the request when no code is applied, and after a rejected one", async () => {
    await renderCheckout();
    await applyOk("lato15", withRejection("invalid", "Ten kod jest nieprawidłowy albo nieaktywny.", null));
    fillGuestForm();
    await submit({ status: "ok", number: "R-100001", redirectUrl: REDIRECT_URL });

    expect(vi.mocked(placeOrder).mock.calls[0][0]).toEqual(GUEST_INPUT);
    expect("discountCode" in vi.mocked(placeOrder).mock.calls[0][0]).toBe(false);
  });

  it("starts a new attempt (a new Idempotency-Key) when a code is applied and when it is removed", async () => {
    await renderCheckout();
    fillGuestForm();
    const before = key(keys);
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    const afterApply = key(keys);
    await submit({ status: "rate_limited" });
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: cart() });
    await act(async () => {
      fireEvent.click(removeButton());
    });
    const afterRemove = key(keys);
    await submit({ status: "rate_limited" });

    expect(afterApply).not.toBe(before);
    expect(afterRemove).not.toBe(afterApply);
    expect(vi.mocked(placeOrder).mock.calls.map((call) => call[1])).toEqual([afterApply, afterRemove]);
  });

  it("does not start a new attempt when a code is only rejected (the request is as it was)", async () => {
    await renderCheckout();
    fillGuestForm();
    const before = key(keys);
    await applyOk("lato15", withRejection("used_up", "Ten kod został już wykorzystany.", null));
    await submit({ status: "rate_limited" });

    expect(vi.mocked(placeOrder).mock.calls[0][1]).toBe(before);
  });

  describe.each(REJECTIONS)("when the order is refused with the 409 of a code rejected as %s", (reason, detail) => {
    async function refuse() {
      await renderCheckout();
      await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
      fillGuestForm();
      const used = key(keys);
      // The summary the checkout reads after the refusal, without the code.
      vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: cart() });
      await submit({ status: "conflict", reason: "discount_code_rejected", detail });
      await act(async () => {});
      return used;
    }

    it("shows the detail at the field, takes the code off and reads the summary without it", async () => {
      await refuse();

      expect(screen.getByRole("alert").textContent).toBe(detail);
      expect(codeField().getAttribute("aria-describedby")).toBe(screen.getByRole("alert").id);
      expect(document.activeElement).toBe(codeField());
      expect(loadCart).toHaveBeenLastCalledWith();
      expect(screen.queryByTestId("checkout-discount")).toBeNull();
      expect(screen.queryByRole("button", { name: "Usuń kod" })).toBeNull();
      expect(total()).toBe(price(39998));
      expect(field("Telefon").value).toBe("600 100 200");
      expect(submitButton().disabled).toBe(false);
    });

    it("empties the live region, so it does not claim a code that is no longer on the order; the alert at the field announces the refusal", async () => {
      await refuse();

      expect(screen.getByTestId("checkout-code-status").textContent).toBe("");
      expect(screen.getByRole("alert").textContent).toBe(detail);
    });

    it("orders nothing by itself; the next click orders without the code, the new total and a new key", async () => {
      const used = await refuse();

      expect(placeOrder).toHaveBeenCalledTimes(1);
      expect(push).not.toHaveBeenCalled();
      await submit({ status: "ok", number: "R-100001", redirectUrl: null });

      const [first, second] = vi.mocked(placeOrder).mock.calls;
      expect(first[0]).toMatchObject({ discountCode: "witaj10", expectedTotalGross: 35998 });
      expect(second[0]).toEqual(GUEST_INPUT);
      expect(second[1]).not.toBe(used);
    });
  });

  describe("when the order is refused with the 409 of a rejected code and the summary cannot be read without it", () => {
    async function refuseUnread(read: Awaited<ReturnType<typeof loadCart>>, session = null as typeof JAN | null) {
      await renderCheckout(cart(), session);
      await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
      if (session === null) fillGuestForm();
      else fillContact();
      vi.mocked(loadCart).mockResolvedValueOnce(read);
      await submit({ status: "conflict", reason: "discount_code_rejected", detail: "Ten kod został już wykorzystany." });
      await act(async () => {});
    }

    it("keeps the screen consistent: the code stays applied with its line and total, the field does not come back", async () => {
      await refuseUnread({ status: "failed" });

      expect(screen.getByTestId("checkout-discount").textContent).toBe(`Kod WITAJ10: −${price(4000)}`);
      expect(total()).toBe(price(35998));
      expect(screen.queryByLabelText("Kod rabatowy")).toBeNull();
      expect(screen.getByRole("button", { name: "Usuń kod" })).toBeTruthy();
      expect(screen.getByRole("alert").textContent).toContain("Ten kod został już wykorzystany.");
      expect(document.activeElement).toBe(screen.getByRole("button", { name: "Usuń kod" }));
      expect(placeOrder).toHaveBeenCalledTimes(1);
    });

  });

  it("reads the summary again with the same code after a 409 OrderTotalChanged and orders the new total with it", async () => {
    await renderCheckout();
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    fillGuestForm();
    const used = key(keys);
    vi.mocked(loadCart).mockResolvedValueOnce({ status: "ok", data: discounted("WITAJ10", 41998, 4200) });
    await submit({ status: "conflict", reason: "total_changed", detail: "Kwota zamówienia się zmieniła. Sprawdź podsumowanie." });
    await act(async () => {});

    expect(loadCart).toHaveBeenLastCalledWith("witaj10");
    expect(total()).toBe(price(37798));
    expect(screen.getByTestId("checkout-discount").textContent).toBe(`Kod WITAJ10: −${price(4200)}`);
    expect(screen.getByRole("alert").textContent).toContain("Kwota zamówienia zmieniła się od wczytania kasy.");
    expect(placeOrder).toHaveBeenCalledTimes(1);

    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    const second = vi.mocked(placeOrder).mock.calls[1];
    expect(second[0]).toMatchObject({ discountCode: "witaj10", expectedTotalGross: 37798 });
    expect(second[1]).not.toBe(used);
  });

  it("shows the detail at the field when the code stops working by the time the summary is read again", async () => {
    await renderCheckout();
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    fillGuestForm();
    vi.mocked(loadCart).mockResolvedValueOnce({
      status: "ok",
      data: { ...cart(), discount: rejected("WITAJ10", "used_up", "Ten kod został już wykorzystany.", null) },
    });
    await submit({ status: "conflict", reason: "total_changed", detail: "Kwota zamówienia się zmieniła. Sprawdź podsumowanie." });
    await act(async () => {});

    const alerts = screen.getAllByRole("alert").map((alert) => alert.textContent);
    expect(alerts).toContain("Ten kod został już wykorzystany.");
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
    expect(total()).toBe(price(39998));
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });
    expect(vi.mocked(placeOrder).mock.calls[1][0]).toEqual(GUEST_INPUT);
  });

  it("does not keep the code over a reload of the page: a new checkout starts without one", async () => {
    await renderCheckout();
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    cleanup();
    vi.mocked(loadCart).mockClear();
    await renderCheckout();

    expect(loadCart).toHaveBeenCalledWith();
    expect(codeField().value).toBe("");
    expect(screen.queryByTestId("checkout-discount")).toBeNull();
    expect(window.localStorage.length + window.sessionStorage.length).toBe(0);
    expect(document.cookie).toBe("");
  });

  it("locks the code controls and the order button while a code is being checked", async () => {
    await renderCheckout();
    let release: (value: Awaited<ReturnType<typeof loadCart>>) => void = () => {};
    vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (release = resolve)));
    fireEvent.change(codeField(), { target: { value: "WITAJ10" } });
    await act(async () => {
      fireEvent.click(applyButton());
    });

    expect(applyButton().getAttribute("aria-disabled")).toBe("true");
    expect(applyButton().disabled).toBe(false);
    expect(submitButton().getAttribute("aria-disabled")).toBe("true");
    expect(submitButton().disabled).toBe(false);
    await act(async () => {
      fireEvent.click(applyButton());
      fireEvent.click(submitButton());
    });
    expect(vi.mocked(loadCart).mock.calls.filter((call) => call.length > 0)).toEqual([["WITAJ10"]]);
    expect(placeOrder).not.toHaveBeenCalled();

    await act(async () => release({ status: "ok", data: discounted("WITAJ10", 39998, 4000) }));
    expect(submitButton().getAttribute("aria-disabled")).toBeNull();
    expect(submitButton().disabled).toBe(false);
  });

  it("locks „Usuń kod” and the order button with aria-disabled while the code is being removed", async () => {
    await renderCheckout();
    fillGuestForm();
    await applyOk("witaj10", discounted("WITAJ10", 39998, 4000));
    let release: (value: Awaited<ReturnType<typeof loadCart>>) => void = () => {};
    vi.mocked(loadCart).mockReturnValueOnce(new Promise((resolve) => (release = resolve)));
    const reads = vi.mocked(loadCart).mock.calls.length;
    await act(async () => {
      fireEvent.click(removeButton());
    });

    expect(removeButton().getAttribute("aria-disabled")).toBe("true");
    expect((removeButton() as HTMLButtonElement).disabled).toBe(false);
    expect(submitButton().getAttribute("aria-disabled")).toBe("true");
    await act(async () => {
      fireEvent.click(removeButton());
      fireEvent.click(submitButton());
    });
    expect(vi.mocked(loadCart).mock.calls.length).toBe(reads + 1);
    expect(placeOrder).not.toHaveBeenCalled();

    await act(async () => release({ status: "ok", data: cart() }));
    expect(submitButton().getAttribute("aria-disabled")).toBeNull();
  });

  it("locks the field and „Zastosuj” while the order is placed: the field keeps its text and no code is checked", async () => {
    await renderCheckout();
    fillGuestForm();
    fireEvent.change(codeField(), { target: { value: "LATO15" } });
    let answer: (result: PlaceOrderResult) => void = () => {};
    vi.mocked(placeOrder).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    const reads = vi.mocked(loadCart).mock.calls.length;
    await act(async () => {
      fireEvent.click(submitButton());
    });

    expect(codeField().readOnly).toBe(true);
    expect(codeField().getAttribute("aria-disabled")).toBe("true");
    fireEvent.change(codeField(), { target: { value: "LATO20" } });
    expect(codeField().value).toBe("LATO15");
    expect(applyButton().getAttribute("aria-disabled")).toBe("true");
    expect(applyButton().disabled).toBe(false);
    await act(async () => {
      fireEvent.click(applyButton());
      fireEvent.submit(codeField().closest("form") as HTMLFormElement);
    });
    expect(vi.mocked(loadCart).mock.calls.length).toBe(reads);

    await act(async () => answer({ status: "rate_limited" }));
    expect(codeField().readOnly).toBe(false);
    expect(codeField().getAttribute("aria-disabled")).toBeNull();
    expect(codeField().value).toBe("LATO15");
    expect(applyButton().getAttribute("aria-disabled")).toBeNull();
  });

});

describe("CheckoutPage other details for the invoice", () => {
  const STORAGE_KEY = "store-checkout-pending-order";
  const wanted = () => screen.getByRole("checkbox", { name: "Inne dane do faktury" }) as HTMLInputElement;
  const group = () => screen.getByRole("group", { name: "Dane do faktury" });
  const billingField = (label: string) => within(group()).getByLabelText(label) as HTMLInputElement;
  const typeBilling = (label: string, value: string) => fireEvent.change(billingField(label), { target: { value } });
  const COMPANY = { type: "company", name: "Firma Żółw sp. z o.o.", nip: "526-025-02-74", street: "ul. Krótka 1", postalCode: "00-001", city: "Kraków" } as const;

  function fillCompany() {
    fireEvent.click(wanted());
    typeBilling("Nazwa firmy", COMPANY.name);
    typeBilling("NIP", COMPANY.nip);
    typeBilling("Ulica i numer", COMPANY.street);
    typeBilling("Kod pocztowy", COMPANY.postalCode);
    typeBilling("Miejscowość", COMPANY.city);
  }

  describe("remembered in the account", () => {
    const REMEMBERED = { type: "person", name: "Jan Kowalski", nip: null, street: "ul. Długa 5/3", postalCode: "90-001", city: "Łódź", country: "PL" } as const;

    it("fill the details of a signed-in customer, checked", async () => {
      vi.mocked(loadBillingDetails).mockResolvedValue({ status: "ok", data: REMEMBERED });
      await renderCheckout(cart(), JAN);

      expect(wanted().checked).toBe(true);
      expect((within(group()).getByRole("radio", { name: "Osoba prywatna" }) as HTMLInputElement).checked).toBe(true);
      expect(billingField("Imię i nazwisko").value).toBe("Jan Kowalski");
      expect(within(group()).queryByLabelText("NIP")).toBeNull();
      expect(billingField("Miejscowość").value).toBe("Łódź");
    });

    it("are not asked for a guest", async () => {
      await renderCheckout();

      expect(loadBillingDetails).not.toHaveBeenCalled();
      expect(wanted().checked).toBe(false);
    });

    it("leave the box unchecked when there are none or they cannot be read", async () => {
      vi.mocked(loadBillingDetails).mockResolvedValue({ status: "failed" });
      await renderCheckout(cart(), JAN);

      expect(loadBillingDetails).toHaveBeenCalledTimes(1);
      expect(wanted().checked).toBe(false);
    });

    it("are not mixed with what the customer types before they came: the form takes nothing till then", async () => {
      let answer!: (result: Awaited<ReturnType<typeof loadBillingDetails>>) => void;
      vi.mocked(loadBillingDetails).mockReturnValue(new Promise((resolve) => (answer = resolve)));
      await renderCheckout(cart(), JAN);

      fireEvent.click(wanted());
      expect(wanted().checked).toBe(false);
      await act(async () => answer({ status: "ok", data: REMEMBERED }));

      expect(wanted().checked).toBe(true);
      expect(billingField("Imię i nazwisko").value).toBe("Jan Kowalski");
    });
  });

  it("shows no fields until the box is checked, and a company by default with its NIP", async () => {
    await renderCheckout();

    expect(wanted().checked).toBe(false);
    expect(screen.queryByRole("group", { name: "Dane do faktury" })).toBeNull();
    fireEvent.click(wanted());
    expect((within(group()).getByRole("radio", { name: "Firma" }) as HTMLInputElement).checked).toBe(true);
    expect(within(group()).getAllByRole("textbox").map((input) => input.getAttribute("id"))).toEqual([
      "checkout-billing-name",
      "checkout-billing-nip",
      "checkout-billing-street",
      "checkout-billing-postalCode",
      "checkout-billing-city",
    ]);
  });

  it("sends the details of a company as typed, with a new key", async () => {
    await renderCheckout();
    fillGuestForm();
    const before = key(keys);
    fillCompany();
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });

    const [input, sent] = vi.mocked(placeOrder).mock.calls[0];
    expect(input).toEqual({ ...GUEST_INPUT, billingDetails: COMPANY });
    expect(sent).not.toBe(before);
  });

  it("sends the details of a person without a NIP, and none when the box is unchecked again", async () => {
    await renderCheckout();
    fillGuestForm();
    fillCompany();
    fireEvent.click(within(group()).getByRole("radio", { name: "Osoba prywatna" }));
    expect(within(group()).queryByLabelText("NIP")).toBeNull();
    typeBilling("Imię i nazwisko", "Ewa Nowak");
    await submit({ status: "invalid", violations: [{ propertyPath: "phone", title: "Podaj 9-cyfrowy numer telefonu." }] });
    fireEvent.click(wanted());
    await submit({ status: "ok", number: "R-100001", redirectUrl: null });

    const inputs = vi.mocked(placeOrder).mock.calls.map(([input]) => input);
    expect(inputs[0].billingDetails).toEqual({ type: "person", name: "Ewa Nowak", street: COMPANY.street, postalCode: COMPANY.postalCode, city: COMPANY.city });
    expect(inputs[1]).toEqual(GUEST_INPUT);
  });

  it("shows the messages of the API at the fields of the details and moves the focus to the first of them", async () => {
    await renderCheckout();
    fillGuestForm();
    fillCompany();
    await submit({
      status: "invalid",
      violations: [
        { propertyPath: "billingDetails.city", title: "Miejscowość jest wymagana." },
        { propertyPath: "billingDetails.nip", title: "NIP ma niepoprawną sumę kontrolną." },
      ],
    });

    expect(billingField("NIP").getAttribute("aria-invalid")).toBe("true");
    expect(screen.getByText("NIP ma niepoprawną sumę kontrolną.").id).toBe(billingField("NIP").getAttribute("aria-describedby"));
    expect(billingField("Miejscowość").getAttribute("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(billingField("NIP"));
    expect(document.getElementById("checkout-failure")).toBeNull();
    typeBilling("NIP", "5260250274");
    expect(billingField("NIP").getAttribute("aria-invalid")).toBeNull();
    expect(billingField("Miejscowość").getAttribute("aria-invalid")).toBe("true");
  });

  it("tells a violation of the whole details in the message when the box is checked", async () => {
    await renderCheckout();
    fillGuestForm();
    fillCompany();
    await submit({ status: "invalid", violations: [{ propertyPath: "billingDetails", title: "Dane do faktury muszą być obiektem." }] });

    expect(failureParagraphs()).toEqual(["Dane do faktury muszą być obiektem."]);
  });

  it("keeps the details in an uncertain attempt, locked, and shows them again after a reload", async () => {
    await renderCheckout();
    fillGuestForm();
    fillCompany();
    await submit({ status: "failed" });

    const saved = JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? "null") as { input: unknown };
    expect(saved.input).toEqual({ ...GUEST_INPUT, billingDetails: COMPANY });
    expect(wanted().getAttribute("aria-disabled")).toBe("true");
    fireEvent.click(wanted());
    typeBilling("NIP", "1234563218");
    expect(wanted().checked).toBe(true);
    expect(billingField("NIP").value).toBe(COMPANY.nip);

    cleanup();
    await renderCheckout(cart(), null, { providers: PROVIDERS, pendingOrderNumber: null }, false);

    expect(wanted().checked).toBe(true);
    expect(billingField("Nazwa firmy").value).toBe(COMPANY.name);
    expect(billingField("NIP").value).toBe(COMPANY.nip);
    expect(billingField("NIP").readOnly).toBe(true);
  });

  it("ignores a kept attempt whose details are not the page's", async () => {
    sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ key: key(99), input: { ...GUEST_INPUT, billingDetails: { type: "firm", name: "X" } } }));
    await renderCheckout();

    expect(document.getElementById("checkout-failure")).toBeNull();
    expect(wanted().checked).toBe(false);
  });
});

describe("CheckoutPage delivery to a saved address or a pickup point", () => {
  const PICKUP = "00000000-0000-4000-8000-0000000000d3";
  const POINT: PickupPoint = { id: "00000000-0000-4000-8000-0000000000e1", code: "WAW-001", name: "Punkt Centrum", street: "ul. Prosta 1", postalCode: "00-001", city: "Warszawa", openingHours: "pn–pt 8–20" };
  const withPickup = (): CartView => ({
    ...cart(),
    delivery: delivery([option(STANDARD, "Kurier", 0, 39998), option(PICKUP, "Odbiór w punkcie", 0, 39998, { kind: "pickup_point" })]),
  });
  const SAVED = { id: "00000000-0000-4000-8000-0000000000a1", fullName: "Jan Kowalski", phone: "600 300 400", street: "ul. Zielna 2", postalCode: "90-001", city: "Łódź", country: "PL", isDefault: true };

  async function choosePoint() {
    vi.mocked(searchPickupPoints).mockResolvedValue({ status: "ok", items: [POINT] });
    fireEvent.change(field("Punkt odbioru: kod pocztowy albo miejscowość"), { target: { value: "Warsz" } });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Szukaj punktów odbioru" }));
    });
    fireEvent.click(screen.getByRole("button", { name: /^Punkt Centrum/ }));
  }

  it("fills the default saved address of a customer and sends it without saving it again", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [SAVED] } });
    await renderCheckout(cart(), JAN);
    choose("Szybki przelew (demo)");

    expect(field("Ulica i numer").value).toBe("ul. Zielna 2");
    expect(screen.getByRole("option", { name: "ul. Zielna 2, Łódź" })).toBeTruthy();
    expect(screen.queryByRole("checkbox", { name: "Zapisz adres na koncie" })).toBeNull();
    await submit({ status: "failed" });

    const [input] = vi.mocked(placeOrder).mock.calls[0];
    expect(input).toMatchObject({ fullName: "Jan Kowalski", phone: "600 300 400", street: "ul. Zielna 2", postalCode: "90-001", city: "Łódź" });
    expect(input).not.toHaveProperty("saveAddress");
  });

  it("keeps the fields read-only while the saved data of the account is read, also when the read fails", async () => {
    let answer: (result: Awaited<ReturnType<typeof loadAddresses>>) => void = () => {};
    vi.mocked(loadAddresses).mockReturnValue(new Promise((resolve) => (answer = resolve)));
    await renderCheckout(cart(), JAN);

    expect(field("Telefon").readOnly).toBe(true);
    // A choice marked aria-disabled still gets the click: the form ignores it.
    fireEvent.click(screen.getByRole("checkbox", { name: "Zapisz adres na koncie" }));
    expect(screen.getByRole<HTMLInputElement>("checkbox", { name: "Zapisz adres na koncie" }).checked).toBe(false);
    // Enter in a field submits the form past the button.
    await act(async () => {
      fireEvent.submit(field("Telefon").closest("form")!);
    });
    expect(screen.queryByText("Wybierz sposób płatności.")).toBeNull();
    await act(async () => answer({ status: "failed" }));
    expect(field("Telefon").readOnly).toBe(false);
  });

  it("asks to save the address only when the box is checked", async () => {
    await renderCheckout(cart(), JAN);
    fillContact();
    fireEvent.click(screen.getByRole("checkbox", { name: "Zapisz adres na koncie" }));
    await submit({ status: "failed" });

    expect(vi.mocked(placeOrder).mock.calls[0][0]).toMatchObject({ saveAddress: true, street: "ul. Długa 5/3" });
  });

  it("offers a guest no saving of the address", async () => {
    await renderCheckout();

    expect(screen.queryByRole("checkbox", { name: "Zapisz adres na koncie" })).toBeNull();
  });

  it("sends the chosen pickup point instead of the address, with the details for the invoice filled from the form", async () => {
    await renderCheckout(withPickup(), null, undefined, false);
    type("E-mail", "anna.nowak@example.com");
    type("Imię i nazwisko", "Anna Nowak");
    type("Telefon", "600 100 200");
    type("Ulica i numer", "ul. Długa 5/3");
    type("Kod pocztowy", "00-950");
    type("Miejscowość", "Warszawa");
    fireEvent.click(deliveryRadio("Odbiór w punkcie"));
    choose("Szybki przelew (demo)");

    expect(screen.queryByLabelText("Ulica i numer", { selector: "#checkout-street" })).toBeNull();
    expect(screen.queryByRole("checkbox", { name: "Inne dane do faktury" })).toBeNull();
    await choosePoint();
    expect(screen.getByTestId("checkout-pickup-chosen").textContent).toContain("Punkt Centrum");
    await submit({ status: "failed" });

    const [input] = vi.mocked(placeOrder).mock.calls[0];
    expect(input).toMatchObject({
      pickupPointId: POINT.id,
      deliveryMethodId: PICKUP,
      billingDetails: { type: "person", name: "Anna Nowak", street: "ul. Długa 5/3", postalCode: "00-950", city: "Warszawa" },
    });
    expect(input).not.toHaveProperty("street");
  });

  describe("the details for the invoice a pickup point fills", () => {
    const REMEMBERED = { type: "company", name: "Firma Jana", nip: "5260250274", street: "ul. Firmowa 1", postalCode: "90-002", city: "Łódź", country: "PL" } as const;
    const onlyPickup = (): CartView => ({ ...cart(), delivery: delivery([option(PICKUP, "Odbiór w punkcie", 0, 39998, { kind: "pickup_point" })]) });

    async function sent() {
      choose("Szybki przelew (demo)");
      await choosePoint();
      await submit({ status: "failed" });
      return vi.mocked(placeOrder).mock.calls[0][0];
    }

    it("stay when the point is chosen after they came", async () => {
      vi.mocked(loadBillingDetails).mockResolvedValue({ status: "ok", data: REMEMBERED });
      await renderCheckout(withPickup(), JAN, undefined, false);
      fireEvent.click(deliveryRadio("Odbiór w punkcie"));
      type("Telefon", "600 100 200");

      expect(await sent()).toMatchObject({ billingDetails: { type: "company", name: "Firma Jana", nip: "5260250274", city: "Łódź" } });
    });

    it("take the name typed after the point was chosen", async () => {
      await renderCheckout(withPickup(), null, undefined, false);
      fireEvent.click(deliveryRadio("Odbiór w punkcie"));
      type("E-mail", "anna.nowak@example.com");
      fireEvent.change(screen.getByLabelText("Imię i nazwisko", { selector: "#checkout-fullName" }), { target: { value: "Anna Nowak" } });
      type("Telefon", "600 100 200");

      expect(await sent()).toMatchObject({ billingDetails: { type: "person", name: "Anna Nowak" } });
    });

    it("are filled when the pickup point is the only method, chosen for the customer", async () => {
      await renderCheckout(onlyPickup(), JAN, undefined, false);
      type("Telefon", "600 100 200");

      expect(await sent()).toMatchObject({ deliveryMethodId: PICKUP, billingDetails: { type: "person", name: "Jan Kowalski" } });
    });

    it("keep what the customer changed in them", async () => {
      await renderCheckout(withPickup(), null, undefined, false);
      fireEvent.click(deliveryRadio("Odbiór w punkcie"));
      fireEvent.change(screen.getByLabelText("Imię i nazwisko", { selector: "#checkout-billing-name" }), { target: { value: "Anna Faktura" } });
      type("E-mail", "anna.nowak@example.com");
      fireEvent.change(screen.getByLabelText("Imię i nazwisko", { selector: "#checkout-fullName" }), { target: { value: "Anna Nowak" } });
      type("Telefon", "600 100 200");

      expect(await sent()).toMatchObject({ fullName: "Anna Nowak", billingDetails: { name: "Anna Faktura" } });
    });
  });

  it("offers saving the address again once the form differs from the saved one", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [SAVED] } });
    await renderCheckout(cart(), JAN);
    type("Ulica i numer", "ul. Zielna 4");

    expect((screen.getByRole("checkbox", { name: "Zapisz adres na koncie" }) as HTMLInputElement).checked).toBe(false);
  });

  it("folds the found points into the chosen one, with „Zmień punkt” opening the search again", async () => {
    await renderCheckout(withPickup(), JAN, undefined, false);
    fireEvent.click(deliveryRadio("Odbiór w punkcie"));
    await choosePoint();

    expect(screen.queryByRole("list", { name: "Znalezione punkty odbioru" })).toBeNull();
    expect(screen.queryByLabelText("Punkt odbioru: kod pocztowy albo miejscowość")).toBeNull();
    expect(document.activeElement).toBe(screen.getByTestId("checkout-pickup-chosen"));
    fireEvent.click(screen.getByRole("button", { name: "Zmień punkt" }));

    expect(document.activeElement).toBe(field("Punkt odbioru: kod pocztowy albo miejscowość"));
    expect(within(screen.getByRole("list", { name: "Znalezione punkty odbioru" })).getByRole("button", { name: /^Punkt Centrum \(WAW-001\)/ })).toBeTruthy();
    expect(screen.getByTestId("checkout-pickup-chosen").textContent).toContain("Punkt Centrum");
  });

  it("does not repeat the code of a point whose name carries it", async () => {
    await renderCheckout(withPickup(), JAN, undefined, false);
    fireEvent.click(deliveryRadio("Odbiór w punkcie"));
    vi.mocked(searchPickupPoints).mockResolvedValue({ status: "ok", items: [{ ...POINT, name: "Punkt w kiosku WAW-001" }] });
    fireEvent.change(field("Punkt odbioru: kod pocztowy albo miejscowość"), { target: { value: "Warsz" } });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Szukaj punktów odbioru" }));
    });

    expect(screen.getByRole("button", { name: /^Punkt w kiosku WAW-001 ul\./ })).toBeTruthy();
  });

  it("stops an order to a pickup point without a chosen point at the search", async () => {
    await renderCheckout(withPickup(), JAN, undefined, false);
    fireEvent.click(deliveryRadio("Odbiór w punkcie"));
    type("Telefon", "600 100 200");
    choose("Szybki przelew (demo)");
    await act(async () => {
      fireEvent.click(submitButton());
    });

    expect(placeOrder).not.toHaveBeenCalled();
    expect(screen.getByText("Wybierz punkt odbioru.")).toBeTruthy();
    expect(document.activeElement).toBe(field("Punkt odbioru: kod pocztowy albo miejscowość"));
  });

  it("sends no details for the invoice after going back from a pickup point to a courier", async () => {
    await renderCheckout(withPickup(), JAN, undefined, false);
    fillContact();
    fireEvent.click(deliveryRadio("Odbiór w punkcie"));
    fireEvent.click(deliveryRadio("Kurier"));
    await submit({ status: "failed" });

    expect(vi.mocked(placeOrder).mock.calls[0][0]).not.toHaveProperty("billingDetails");
  });

  it("moves the focus to the first blank field of the contact before the search of a point", async () => {
    await renderCheckout(withPickup(), JAN, undefined, false);
    fireEvent.click(deliveryRadio("Odbiór w punkcie"));
    choose("Szybki przelew (demo)");
    await act(async () => {
      fireEvent.click(submitButton());
    });

    expect(placeOrder).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(field("Telefon"));
  });

  it("clears the address of a saved one for another address", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [SAVED] } });
    await renderCheckout(cart(), JAN);
    fireEvent.change(field("Zapisany adres"), { target: { value: "" } });

    expect(field("Ulica i numer").value).toBe("");
    expect(field("Telefon").value).toBe("600 300 400");
    expect(document.activeElement).toBe(field("Ulica i numer"));
  });

  it("does not mix a contact typed before the addresses came with the saved address: the form takes nothing till then", async () => {
    let answer: (value: Awaited<ReturnType<typeof loadAddresses>>) => void = () => {};
    vi.mocked(loadAddresses).mockReturnValue(new Promise((resolve) => (answer = resolve)));
    await renderCheckout(cart(), JAN);
    type("Telefon", "600 999 999");
    await act(async () => {
      answer({ status: "ok", data: { items: [SAVED] } });
    });

    expect(field("Telefon").value).toBe("600 300 400");
    expect(field("Ulica i numer").value).toBe("ul. Zielna 2");
  });

  it("shows the message of a search the API refuses", async () => {
    await renderCheckout(withPickup(), null, undefined, false);
    fireEvent.click(deliveryRadio("Odbiór w punkcie"));
    vi.mocked(searchPickupPoints).mockResolvedValue({ status: "invalid", message: "Wpisz co najmniej 2 znaki." });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Szukaj punktów odbioru" }));
    });

    expect(screen.getByText("Wpisz co najmniej 2 znaki.")).toBeTruthy();
  });
});

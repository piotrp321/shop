// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { loadCustomerOrder } from "@/api/client";
import { navigateTo } from "@/checkout/navigate";
import { OrderDetailPage } from "./OrderDetailPage";
import { detail, ORDER_ID } from "./test-support";

vi.mock("@/api/client", () => ({ loadCustomerOrder: vi.fn(), loadOrderInvoices: vi.fn(async () => ({ status: "ok", data: [] })) }));
vi.mock("@/checkout/navigate", () => ({ navigateTo: vi.fn() }));
vi.mock("./OrderReturnRequests", () => ({
  // The section of a delivered order stands in for a submitted request: its button runs the refresh of the page.
  OrderReturnRequests: ({ order, onSubmitted }: { order: { status: string }; onSubmitted: () => Promise<void> }) =>
    order.status === "delivered" ? (
      <button type="button" onClick={() => void onSubmitted()}>
        Zgłoszenie wysłane
      </button>
    ) : null,
}));

const FAILED = "Nie udało się wczytać zamówień. Spróbuj ponownie.";
const NOT_FOUND = "Nie znaleźliśmy zamówienia.";
const LOGIN = `/auth/login?returnTo=${encodeURIComponent(`/konto/zamowienia/${ORDER_ID}`)}`;

const ok = (data: ReturnType<typeof detail>) => ({ status: "ok" as const, data });

beforeEach(() => {
  vi.mocked(loadCustomerOrder).mockReset();
  vi.mocked(navigateTo).mockReset();
});

afterEach(cleanup);

async function renderPage() {
  render(<OrderDetailPage orderId={ORDER_ID} />);
  await act(async () => {});
}

describe("the order detail", () => {
  it("shows the number, status, lines, totals from the API and the address", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail()));
    render(<OrderDetailPage orderId={ORDER_ID} />);
    expect(screen.getByText("Wczytywanie…")).toBeTruthy();
    await act(async () => {});

    expect(loadCustomerOrder).toHaveBeenCalledWith(ORDER_ID);
    expect(screen.getByRole("heading", { level: 2, name: "Zamówienie R-100001" })).toBeTruthy();
    expect(screen.getByTestId("order-status").textContent).toBe("Opłacone");

    const lines = within(screen.getByRole("list", { name: "Pozycje zamówienia" })).getAllByRole("listitem");
    expect(lines).toHaveLength(2);
    expect(within(lines[0]).getByText("Buty szosowe Tarvik Asfalt 200")).toBeTruthy();
    expect(within(lines[0]).getByText("czarne, 42")).toBeTruthy();
    expect(within(lines[0]).getByText(/2 ×/)).toBeTruthy();
    expect(within(lines[0]).getByText(/199,99/, { selector: "[data-testid=unit-price]" })).toBeTruthy();
    expect(within(lines[0]).getByTestId("line-total").textContent).toMatch(/399,98/);
    expect(within(lines[1]).getByText("Czapka")).toBeTruthy();
    expect(within(lines[1]).queryByText("czarne, 42")).toBeNull();

    // The sums are the API's, not the page's.
    expect(screen.getByTestId("total-net").textContent).toMatch(/341,45/);
    expect(screen.getByTestId("total-vat").textContent).toMatch(/78,53/);
    expect(screen.getByTestId("total-gross").textContent).toMatch(/419,98/);

    const address = screen.getByRole("group", { name: "Adres dostawy" });
    expect(address.textContent).toContain("ul. Długa 5/3");
    expect(address.textContent).toContain("00-950 Warszawa");
  });

  it("shows the pickup point of an order collected there instead of an address", async () => {
    const pickupPoint = { code: "WAW-001", name: "Punkt Centrum", street: "ul. Prosta 1", postalCode: "00-001", city: "Warszawa", openingHours: "pn–pt 8–20" };
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail({ shippingAddress: null, pickupPoint })));
    await renderPage();

    const point = screen.getByRole("group", { name: "Punkt odbioru" });
    expect(point.textContent).toContain("Punkt Centrum (WAW-001)");
    expect(point.textContent).toContain("00-001 Warszawa");
    expect(point.textContent).toContain("pn–pt 8–20");
    expect(screen.queryByRole("group", { name: "Adres dostawy" })).toBeNull();
  });

  it("shows the values of the lines before the discount, the line of the code and the totals after it", async () => {
    const base = detail();
    vi.mocked(loadCustomerOrder).mockResolvedValue(
      ok({
        ...base,
        lines: [
          { ...base.lines[0], discountGross: 3636, lineGross: 36362 },
          { ...base.lines[1], discountGross: 364, lineGross: 1636 },
        ],
        discount: { code: "WITAJ10", kind: "percent", value: 10, amountGross: 4000 },
        totals: { net: 29270, vat: 6728, gross: 37998, currency: "PLN" },
      }),
    );
    await renderPage();

    const lines = within(screen.getByRole("list", { name: "Pozycje zamówienia" })).getAllByRole("listitem");
    // The value of a line is the one before the discount, so that the lines and the line of the code add up to the total.
    expect(within(lines[0]).getByTestId("line-total").textContent).toMatch(/399,98/);
    expect(within(lines[1]).getByTestId("line-total").textContent).toMatch(/20,00/);
    const code = screen.getByTestId("order-discount");
    expect(code.textContent).toMatch(/^Kod WITAJ10−/);
    expect(code.textContent).toMatch(/40,00/);
    expect(screen.getByTestId("total-net").textContent).toMatch(/292,70/);
    expect(screen.getByTestId("total-vat").textContent).toMatch(/67,28/);
    expect(screen.getByTestId("total-gross").textContent).toMatch(/379,98/);
  });

  it("shows the delivery method with its cost between the discount and the totals, and nothing for an order without one", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail({ delivery: { methodName: "Kurier standardowy", gross: 1999 }, totals: { net: 35500, vat: 8497, gross: 43997, currency: "PLN" } })));
    await renderPage();

    const row = screen.getByTestId("order-delivery");
    expect(row.textContent).toMatch(/^Dostawa \(Kurier standardowy\)19,99/);
    expect(screen.getByTestId("total-gross").textContent).toMatch(/439,97/);
    cleanup();

    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail()));
    await renderPage();
    expect(screen.queryByTestId("order-delivery")).toBeNull();
  });

  it("shows the cart promotion and the free delivery promotion of the order as lines of their own, apart from the code", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(
      ok(
        detail({
          cartPromotion: { name: "Rabat od 300 zł", kind: "percent", value: 10, amountGross: 3000 },
          freeDelivery: { name: "Darmowa dostawa od 200 zł", kind: "free_delivery", value: null, amountGross: null },
          discount: { code: "WITAJ10", kind: "percent", value: 10, amountGross: 4000 },
          delivery: { methodName: "Kurier standardowy", gross: 0 },
        }),
      ),
    );
    await renderPage();

    expect(screen.getByTestId("order-cart-promotion").textContent).toMatch(/^Rabat od 300 zł−30,00/);
    expect(screen.getByTestId("order-discount").textContent).toMatch(/^Kod WITAJ10−40,00/);
    expect(screen.getByTestId("order-free-delivery").textContent).toBe("Darmowa dostawa od 200 zł");
    expect(screen.getByTestId("order-delivery").textContent).toMatch(/Darmowa$/);
  });

  it("says a free delivery is free", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail({ delivery: { methodName: "Kurier standardowy", gross: 0 } })));
    await renderPage();

    expect(screen.getByTestId("order-delivery").textContent).toBe("Dostawa (Kurier standardowy)Darmowa");
  });

  it("shows the tracking number and a link that opens in a new tab only for an order with a shipment", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(
      ok(
        detail({
          status: "shipped",
          shippedAt: "2026-11-06T09:00:00+00:00",
          delivery: { methodName: "Kurier standardowy", gross: 0 },
          shipment: { carrier: "Kurier standardowy", trackingNumber: "JJD0002-4455", trackingUrl: "https://tracking.example.com/JJD0002-4455" },
        }),
      ),
    );
    await renderPage();

    const shipment = screen.getByRole("group", { name: "Przesyłka" });
    expect(within(shipment).getByTestId("tracking-number").textContent).toBe("JJD0002-4455");
    const link = within(shipment).getByRole("link", { name: "Śledź przesyłkę (otwiera się w nowej karcie)" });
    expect(link.getAttribute("href")).toBe("https://tracking.example.com/JJD0002-4455");
    expect(link.getAttribute("target")).toBe("_blank");
    expect(link.getAttribute("rel")).toBe("noopener noreferrer");
  });

  it("shows no shipment for an order without a number, also when it is shipped", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail({ status: "shipped", shippedAt: "2026-11-06T09:00:00+00:00", delivery: { methodName: "Kurier standardowy", gross: 0 } })));
    await renderPage();

    expect(screen.queryByRole("group", { name: "Przesyłka" })).toBeNull();
    expect(screen.queryByText(/Numer przesyłki/)).toBeNull();
    expect(screen.queryByRole("link", { name: /Śledź przesyłkę/ })).toBeNull();
  });

  it("lists the dates of the statuses the order went through, in Warsaw time", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(
      ok(detail({ status: "delivered", shippedAt: "2026-11-06T09:00:00+00:00", deliveredAt: "2026-11-07T23:30:00+00:00" })),
    );
    await renderPage();

    const dates = screen.getByRole("list", { name: "Daty zamówienia" });
    expect(dates.textContent).toBe(
      ["Złożone", "5 listopada 2026, 13:00", "Opłacone", "5 listopada 2026, 13:10", "Wysłane", "6 listopada 2026, 10:00", "Dostarczone", "8 listopada 2026, 00:30"].join(""),
    );
  });

  it.each([
    ["cancelled", { cancelledAt: "2026-11-06T09:00:00+00:00" }, "Anulowane", "6 listopada 2026, 10:00"],
    ["returned", { shippedAt: "2026-11-06T09:00:00+00:00", returnedAt: "2026-11-09T09:00:00+00:00" }, "Zwrócone", "9 listopada 2026, 10:00"],
  ] as const)("shows the date of a %s order", async (status, moments, label, text) => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail({ status, ...moments })));
    await renderPage();

    expect(screen.getByTestId("order-status").textContent).toBe(label);
    const dates = within(screen.getByRole("list", { name: "Daty zamówienia" }));
    expect(dates.getByText(text)).toBeTruthy();
  });

  it("shows the returned pieces of each line of a returned order, and none of an order not returned", async () => {
    const [shoes, cap] = detail().lines;
    vi.mocked(loadCustomerOrder).mockResolvedValue(
      ok(detail({ status: "returned", returnedAt: "2026-11-09T09:00:00+00:00", lines: [{ ...shoes!, returnedQuantity: 1 }, { ...cap!, returnedQuantity: 0 }] })),
    );
    await renderPage();

    expect(screen.getAllByTestId("line-returned").map((line) => line.textContent)).toEqual(["Zwrócono: 1 z 2 szt.", "Zwrócono: 0 z 1 szt."]);
    cleanup();

    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail()));
    await renderPage();
    expect(screen.queryByTestId("line-returned")).toBeNull();
  });

  it("leaves out the dates the order has not reached", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail({ status: "new", paidAt: null })));
    await renderPage();

    const dates = screen.getByRole("list", { name: "Daty zamówienia" });
    expect(dates.textContent).toBe("Złożone5 listopada 2026, 13:00Opłaconejeszcze nieWysłanejeszcze nieDostarczonejeszcze nie");
    expect(within(dates).getAllByRole("listitem").map((step) => step.getAttribute("aria-current"))).toEqual(["step", null, null, null]);
  });

  it("tells until when an unpaid order can be paid, and that the term passed, as the API says", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail({ status: "new", paidAt: null, paymentDeadline: "2026-11-05T12:30:00+00:00", paymentDeadlinePassed: false })));
    await renderPage();

    expect(screen.getByText("Czeka na płatność do 13:30")).toBeTruthy();
    expect(screen.queryByText("Termin płatności minął")).toBeNull();
    expect(screen.queryByRole("button")).toBeNull();
    cleanup();

    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail({ status: "new", paidAt: null, paymentDeadlinePassed: true })));
    await renderPage();

    expect(screen.getByText("Termin płatności minął")).toBeTruthy();
    expect(screen.queryByText(/Czeka na płatność do/)).toBeNull();
  });

  it("has a link back to the history", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue(ok(detail()));
    await renderPage();

    expect(screen.getByRole("link", { name: "Wróć do zamówień" }).getAttribute("href")).toBe("/konto/zamowienia");
  });

  it("says the order was not found, with a link back to the history", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue({ status: "not_found" });
    await renderPage();

    expect(screen.getByText(NOT_FOUND)).toBeTruthy();
    expect(screen.queryByText(FAILED)).toBeNull();
    expect(screen.getByRole("link", { name: "Wróć do zamówień" }).getAttribute("href")).toBe("/konto/zamowienia");
  });

  it("says the order could not be loaded and tries again on request", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValueOnce({ status: "failed" }).mockResolvedValueOnce(ok(detail()));
    await renderPage();

    expect(screen.getByText(FAILED)).toBeTruthy();
    expect(screen.queryByText(NOT_FOUND)).toBeNull();

    await act(async () => void fireEvent.click(screen.getByRole("button", { name: "Spróbuj ponownie" })));

    expect(loadCustomerOrder).toHaveBeenCalledTimes(2);
    expect(screen.queryByText(FAILED)).toBeNull();
    expect(screen.getByRole("heading", { level: 2, name: "Zamówienie R-100001" })).toBeTruthy();
  });

  it("sends a visitor without a session to the login and back to this order", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue({ status: "unauthorized" });
    await renderPage();

    expect(navigateTo).toHaveBeenCalledExactlyOnceWith(LOGIN);
    expect(screen.queryByText(NOT_FOUND)).toBeNull();
    expect(screen.queryByText(FAILED)).toBeNull();
  });

  it("encodes an id of an odd shape in the path to come back to", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValue({ status: "unauthorized" });
    render(<OrderDetailPage orderId="a b/c" />);
    await act(async () => {});

    expect(navigateTo).toHaveBeenCalledWith(`/auth/login?returnTo=${encodeURIComponent("/konto/zamowienia/a%20b%2Fc")}`);
  });

  it("reads the order again after a request and shows what a failed read shows: an error, not found or the login", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValueOnce(ok(detail({ status: "delivered" })));
    await renderPage();

    vi.mocked(loadCustomerOrder).mockResolvedValueOnce({ status: "failed" });
    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Zgłoszenie wysłane" })));
    expect(screen.getByText(FAILED)).toBeTruthy();
    expect(screen.queryByRole("heading", { level: 2, name: "Zamówienie R-100001" })).toBeNull();
  });

  it("sends the customer to the login when the session is over at the read after a request", async () => {
    vi.mocked(loadCustomerOrder).mockResolvedValueOnce(ok(detail({ status: "delivered" })));
    await renderPage();

    vi.mocked(loadCustomerOrder).mockResolvedValueOnce({ status: "unauthorized" });
    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Zgłoszenie wysłane" })));
    expect(navigateTo).toHaveBeenCalledWith(LOGIN);
  });
});

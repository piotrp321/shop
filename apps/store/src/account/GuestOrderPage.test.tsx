// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { loadGuestOrder } from "@/api/client";
import { GuestOrderPage } from "./GuestOrderPage";
import { detail, ORDER_ID } from "./test-support";

vi.mock("@/api/client", () => ({ loadGuestOrder: vi.fn() }));
vi.mock("./OrderReturnRequests", () => ({
  // The section of a delivered order stands in for a submitted request: its button runs the refresh of the page.
  OrderReturnRequests: ({ order, onSubmitted }: { order: { status: string }; onSubmitted: () => Promise<void> }) =>
    order.status === "delivered" ? (
      <button type="button" onClick={() => void onSubmitted()}>
        Zgłoszenie wysłane
      </button>
    ) : null,
}));

const TOKEN = "dGhpcy1pcy1hLXRva2VuLW9mLXRoZS1ndWVzdC0xMjM";
const NOT_FOUND = "Nie znaleźliśmy zamówienia. Sprawdź, czy otwierasz pełny link z e-maila albo ze strony potwierdzenia.";
const FAILED = "Nie udało się wczytać zamówienia. Spróbuj ponownie.";

beforeEach(() => {
  vi.mocked(loadGuestOrder).mockReset();
  window.history.replaceState(null, "", `/zamowienie/${ORDER_ID}#${TOKEN}`);
});

afterEach(cleanup);

async function renderPage() {
  render(<GuestOrderPage orderId={ORDER_ID} />);
  await act(async () => {});
}

describe("the status page of an order of a guest", () => {
  it("reads the order with the token of the fragment and shows its status, shipment and dates", async () => {
    vi.mocked(loadGuestOrder).mockResolvedValue({
      status: "ok",
      data: { ...detail(), status: "shipped", shippedAt: "2026-11-06T09:30:00+00:00", shipment: { carrier: null, trackingNumber: "JJD0002", trackingUrl: "https://t.example/JJD0002" } },
    });
    render(<GuestOrderPage orderId={ORDER_ID} />);
    expect(screen.getByText("Wczytywanie…")).toBeTruthy();
    await act(async () => {});

    expect(loadGuestOrder).toHaveBeenCalledWith(ORDER_ID, TOKEN);
    expect(screen.getByRole("heading", { level: 1, name: "Zamówienie R-100001" })).toBeTruthy();
    expect(screen.getByTestId("order-status").textContent).toBe("Wysłane");
    expect(screen.getByTestId("tracking-number").textContent).toBe("JJD0002");
    expect(screen.getByRole("list", { name: "Daty zamówienia" }).textContent).toContain("Wysłane");
    // A guest has no history of orders to go back to.
    expect(screen.queryByRole("link", { name: "Wróć do zamówień" })).toBeNull();
    expect(screen.getByRole("link", { name: "Wróć do sklepu" }).getAttribute("href")).toBe("/");
  });

  it("asks nothing without a token in the fragment and says the order is not found", async () => {
    window.history.replaceState(null, "", `/zamowienie/${ORDER_ID}`);

    await renderPage();

    expect(loadGuestOrder).not.toHaveBeenCalled();
    expect(screen.getByText(NOT_FOUND)).toBeTruthy();
  });

  it("says the order is not found when the store does not give it for the token", async () => {
    vi.mocked(loadGuestOrder).mockResolvedValue({ status: "not_found" });

    await renderPage();

    expect(screen.getByText(NOT_FOUND)).toBeTruthy();
  });

  it("offers a retry after a failure and reads the order again", async () => {
    vi.mocked(loadGuestOrder).mockResolvedValueOnce({ status: "failed" }).mockResolvedValueOnce({ status: "ok", data: detail() });

    await renderPage();
    expect(screen.getByText(FAILED)).toBeTruthy();

    fireEvent.click(screen.getByRole("button", { name: "Spróbuj ponownie" }));
    await act(async () => {});

    expect(loadGuestOrder).toHaveBeenCalledTimes(2);
    expect(screen.getByTestId("order-status").textContent).toBe("Opłacone");
  });

  it("reads the order of another link opened on the same page", async () => {
    vi.mocked(loadGuestOrder).mockResolvedValue({ status: "not_found" });
    await renderPage();

    await act(async () => {
      window.history.replaceState(null, "", `/zamowienie/${ORDER_ID}#other-token`);
      window.dispatchEvent(new HashChangeEvent("hashchange"));
    });

    expect(loadGuestOrder).toHaveBeenLastCalledWith(ORDER_ID, "other-token");
  });

  it("says the address was removed when the order lost its personal data", async () => {
    vi.mocked(loadGuestOrder).mockResolvedValue({
      status: "ok",
      data: { ...detail(), shippingAddress: { ...detail().shippingAddress, street: "", postalCode: "", city: "" } },
    });

    await renderPage();

    expect(screen.getByRole("group", { name: "Adres dostawy" }).textContent).toContain("Dane usunięte po okresie przechowywania.");
  });

  it("reads the order again after a request and shows what a failed read shows", async () => {
    vi.mocked(loadGuestOrder).mockResolvedValueOnce({ status: "ok", data: detail({ status: "delivered" }) });
    await renderPage();

    vi.mocked(loadGuestOrder).mockResolvedValueOnce({ status: "not_found" });
    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Zgłoszenie wysłane" })));
    expect(loadGuestOrder).toHaveBeenLastCalledWith(ORDER_ID, TOKEN);
    expect(screen.getByText(NOT_FOUND)).toBeTruthy();
  });
});

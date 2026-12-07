// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { type CustomerInvoice, downloadInvoicePdf, loadOrderInvoices } from "@/api/client";
import { navigateTo } from "@/checkout/navigate";
import { OrderInvoices } from "./OrderInvoices";
import { ORDER_ID } from "./test-support";

vi.mock("@/api/client", () => ({ loadOrderInvoices: vi.fn(), downloadInvoicePdf: vi.fn() }));
vi.mock("@/checkout/navigate", () => ({ navigateTo: vi.fn() }));

const HERE = `/konto/zamowienia/${ORDER_ID}`;
const LOGIN = `/auth/login?returnTo=${encodeURIComponent(HERE)}`;

const invoice: CustomerInvoice = {
  invoiceId: "0199a0b0-0000-7000-8000-0000000000bb",
  kind: "invoice",
  number: "FV/2026/12/000001",
  // 09:00 UTC is 10:00 in Warsaw in December.
  issuedAt: "2026-12-02T09:00:00+00:00",
  totalGross: 12300,
  currency: "PLN",
  correctedInvoiceId: null,
};
const correction: CustomerInvoice = {
  ...invoice,
  invoiceId: "0199a0b0-0000-7000-8000-0000000000cc",
  kind: "correction",
  number: "KOR/2026/12/000001",
  totalGross: -4100,
  correctedInvoiceId: invoice.invoiceId,
};

beforeEach(() => {
  vi.mocked(loadOrderInvoices).mockReset();
  vi.mocked(downloadInvoicePdf).mockReset();
  vi.mocked(navigateTo).mockReset();
});

afterEach(cleanup);

async function renderSection() {
  render(<OrderInvoices orderId={ORDER_ID} returnTo={HERE} />);
  await act(async () => {});
}

describe("the invoices of an order", () => {
  it("lists the documents with their kind, number, date and gross, each with its download", async () => {
    vi.mocked(loadOrderInvoices).mockResolvedValue({ status: "ok", data: [invoice, correction] });
    await renderSection();

    const items = within(screen.getByRole("list", { name: "Dokumenty zamówienia" })).getAllByRole("listitem");
    expect(items.map((item) => item.textContent)).toEqual([
      expect.stringContaining("Faktura FV/2026/12/000001"),
      expect.stringContaining("Faktura korygująca KOR/2026/12/000001"),
    ]);
    expect(items[0].textContent).toContain("10:00");
    expect(items[0].textContent).toContain("123,00");
    expect(items[1].textContent).toContain("-41,00");
    expect(screen.getByRole("button", { name: "Pobierz PDF: faktura FV/2026/12/000001" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "Pobierz PDF: faktura korygująca KOR/2026/12/000001" })).toBeTruthy();
  });

  it("says when the order has no document yet", async () => {
    vi.mocked(loadOrderInvoices).mockResolvedValue({ status: "ok", data: [] });
    await renderSection();

    expect(screen.getByText("Faktura pojawi się po wysłaniu zamówienia.")).toBeTruthy();
    expect(screen.queryByRole("list")).toBeNull();
  });

  it("says the documents could not be loaded and tries again on request", async () => {
    vi.mocked(loadOrderInvoices).mockResolvedValueOnce({ status: "failed" }).mockResolvedValueOnce({ status: "ok", data: [invoice] });
    await renderSection();

    expect(screen.getByText("Nie udało się wczytać dokumentów. Spróbuj ponownie.")).toBeTruthy();
    await act(async () => void fireEvent.click(screen.getByRole("button", { name: "Spróbuj ponownie" })));

    expect(loadOrderInvoices).toHaveBeenCalledTimes(2);
    expect(screen.getByRole("button", { name: /Pobierz PDF/ })).toBeTruthy();
  });

  it("saves the PDF under its file name and frees its address later", async () => {
    vi.useFakeTimers({ toFake: ["setTimeout"] });
    vi.mocked(loadOrderInvoices).mockResolvedValue({ status: "ok", data: [invoice] });
    vi.mocked(downloadInvoicePdf).mockResolvedValue({ status: "ok", file: new Blob(["%PDF"]), fileName: "FV-2026-12-000001.pdf" });
    URL.createObjectURL = vi.fn(() => "blob:pdf");
    URL.revokeObjectURL = vi.fn();
    const click = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) {
      expect(this.download).toBe("FV-2026-12-000001.pdf");
      expect(this.href).toBe("blob:pdf");
    });
    await renderSection();

    await act(async () => void fireEvent.click(screen.getByRole("button", { name: /Pobierz PDF/ })));

    expect(downloadInvoicePdf).toHaveBeenCalledExactlyOnceWith(invoice.invoiceId);
    expect(click).toHaveBeenCalledOnce();
    expect(URL.revokeObjectURL).not.toHaveBeenCalled();
    vi.runAllTimers();
    expect(URL.revokeObjectURL).toHaveBeenCalledWith("blob:pdf");
    click.mockRestore();
    vi.useRealTimers();
  });

  it.each([
    ["rate_limited", "Pobrano za dużo dokumentów w krótkim czasie. Spróbuj ponownie za kilkanaście minut."],
    ["not_found", "Nie ma takiego dokumentu."],
    ["failed", "Nie udało się pobrać dokumentu. Spróbuj ponownie."],
  ] as const)("says why a download failed (%s) in an alert and keeps the list", async (status, message) => {
    vi.mocked(loadOrderInvoices).mockResolvedValue({ status: "ok", data: [invoice] });
    vi.mocked(downloadInvoicePdf).mockResolvedValue({ status });
    await renderSection();

    await act(async () => void fireEvent.click(screen.getByRole("button", { name: /Pobierz PDF/ })));

    expect(screen.getByRole("alert").textContent).toBe(message);
    expect(screen.getByRole("button", { name: /Pobierz PDF/ })).toBeTruthy();
  });

  it("takes a customer whose session is over to the login and back to the order", async () => {
    vi.mocked(loadOrderInvoices).mockResolvedValue({ status: "ok", data: [invoice] });
    vi.mocked(downloadInvoicePdf).mockResolvedValue({ status: "unauthorized" });
    await renderSection();

    await act(async () => void fireEvent.click(screen.getByRole("button", { name: /Pobierz PDF/ })));

    expect(navigateTo).toHaveBeenCalledExactlyOnceWith(LOGIN);
  });
});

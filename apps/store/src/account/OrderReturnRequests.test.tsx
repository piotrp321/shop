// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { type ReturnRequest, submitReturnRequest } from "@/api/client";
import { OrderReturnRequests } from "./OrderReturnRequests";
import { detail, ORDER_ID } from "./test-support";

vi.mock("@/api/client", () => ({ submitReturnRequest: vi.fn() }));

const SHOES = "00000000-0000-4000-8000-000000000001";
const CAP = "00000000-0000-4000-8000-000000000002";
const WINDOW = { withdrawalUntil: "2026-11-26", complaintUntil: "2028-11-12", kinds: ["withdrawal", "complaint"] as ("withdrawal" | "complaint")[] };

const request = (overrides: Partial<ReturnRequest> = {}): ReturnRequest => ({
  id: "0199a0b0-0000-7000-8000-0000000000bb",
  number: "R-100001/1",
  kind: "withdrawal",
  reason: "wrong_size",
  description: null,
  lines: [{ variantId: SHOES, quantity: 1 }],
  status: "submitted",
  submittedAt: "2026-11-15T09:00:00+00:00",
  decidedAt: null,
  rejectionReason: null,
  ...overrides,
});

const delivered = (overrides: Parameters<typeof detail>[0] = {}) =>
  detail({ status: "delivered", deliveredAt: "2026-11-12T10:00:00+00:00", returnRequestWindow: WINDOW, ...overrides });

let onSubmitted: ReturnType<typeof vi.fn<() => Promise<void>>>;

beforeEach(() => {
  vi.mocked(submitReturnRequest).mockReset();
  onSubmitted = vi.fn(async () => {});
});

afterEach(cleanup);

const show = (order = delivered(), submitter: { orderId: string; accessToken?: string } = { orderId: ORDER_ID }) =>
  render(<OrderReturnRequests order={order} submitter={submitter} onSubmitted={onSubmitted} />);

const openForm = () => fireEvent.click(screen.getByRole("button", { name: "Zgłoś zwrot lub reklamację" }));
const dialog = () => screen.getByRole("dialog", { name: "Zgłoś zwrot lub reklamację" });
const more = (name: string) => fireEvent.click(within(dialog()).getByRole("button", { name: `Zwiększ ilość: ${name}` }));
const send = () => fireEvent.click(within(dialog()).getByRole("button", { name: "Wyślij zgłoszenie" }));

describe("the return requests of an order", () => {
  it("tells an order that is not delivered when a request can be made, with no button", () => {
    show(detail());

    expect(screen.getByText("Zwrot albo reklamację zgłosisz po dostarczeniu zamówienia.")).toBeTruthy();
    expect(screen.getByText("To zamówienie nie ma zgłoszeń.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zgłoś zwrot lub reklamację" })).toBeNull();
  });

  it("shows the last days of the API and no button when no kind may be submitted any more", () => {
    show(delivered({ returnRequestWindow: { ...WINDOW, kinds: [] } }));

    expect(screen.getByTestId("return-request-window").textContent).toBe("Zwrot do 26 listopada 2026 · Reklamacja do 12 listopada 2028");
    expect(screen.queryByRole("button", { name: "Zgłoś zwrot lub reklamację" })).toBeNull();
  });

  it("lists the requests, newest first, with their pieces, status and the reason of a rejection", () => {
    show(
      delivered({
        returnRequests: [
          request({ status: "rejected", decidedAt: "2026-11-16T09:00:00+00:00", rejectionReason: "Produkt nosi ślady użytkowania." }),
          request({ id: "0199a0b0-0000-7000-8000-0000000000cc", number: "R-100001/2", kind: "complaint", reason: "damaged", lines: [{ variantId: CAP, quantity: 1 }] }),
        ],
      }),
    );

    const rows = screen.getAllByTestId("return-request");
    expect(rows).toHaveLength(2);
    expect(rows[0].textContent).toContain("R-100001/2");
    expect(rows[0].textContent).toContain("Reklamacja");
    expect(rows[0].textContent).toContain("Produkt uszkodzony");
    expect(rows[0].textContent).toContain("Czapka");
    expect(within(rows[0]).getByTestId("return-request-status").textContent).toBe("Zgłoszone");
    expect(rows[1].textContent).toContain("Buty szosowe Tarvik Asfalt 200, czarne, 42 × 1");
    expect(within(rows[1]).getByTestId("return-request-status").textContent).toBe("Odrzucone");
    expect(within(rows[1]).getByTestId("return-request-rejection").textContent).toBe("Powód: Produkt nosi ślady użytkowania.");
  });

  it("offers only the kinds and the pieces the API gives", () => {
    const base = delivered();
    show({ ...base, returnRequestWindow: { ...WINDOW, kinds: ["complaint"] }, lines: [base.lines[0], { ...base.lines[1], requestableQuantity: 0 }] });
    openForm();

    expect(within(dialog()).getAllByRole("radio").map((radio) => (radio as HTMLInputElement).value)).toEqual(["complaint"]);
    expect(within(dialog()).queryByRole("spinbutton", { name: "Ilość: Czapka" })).toBeNull();
    const shoes = within(dialog()).getByRole("spinbutton", { name: "Ilość: Buty szosowe Tarvik Asfalt 200, czarne, 42" }) as HTMLInputElement;
    expect(shoes.max).toBe("2");
  });

  it("submits the chosen pieces, closes the form and announces the request in the focused message", async () => {
    vi.mocked(submitReturnRequest).mockResolvedValue({ status: "ok", data: request() });
    show();
    openForm();
    more("Buty szosowe Tarvik Asfalt 200, czarne, 42");
    fireEvent.change(within(dialog()).getByLabelText(/^Powód/), { target: { value: "wrong_size" } });

    await act(async () => send());

    const [submitter, input, key] = vi.mocked(submitReturnRequest).mock.calls[0];
    expect(submitter).toEqual({ orderId: ORDER_ID });
    expect(input).toEqual({ kind: "withdrawal", reason: "wrong_size", description: null, lines: [{ variantId: SHOES, quantity: 1 }] });
    expect(key).toMatch(/^[0-9a-f-]{36}$/);
    expect(onSubmitted).toHaveBeenCalledOnce();
    expect(screen.queryByRole("dialog")).toBeNull();
    const notice = screen.getByRole("status");
    expect(notice.textContent).toBe("Przyjęliśmy zgłoszenie R-100001/1. Potwierdzenie wyślemy e-mailem.");
    // Also after Radix moved the focus of the closed dialog (next task): the message keeps it.
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(document.activeElement).toBe(notice);
  });

  it("gives the focus back to the button that opened the form when it is closed without a request", async () => {
    show();
    openForm();

    fireEvent.click(within(dialog()).getByRole("button", { name: "Anuluj" }));
    // Radix moves the focus of a closed dialog in the next task.
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));

    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole("button", { name: "Zgłoś zwrot lub reklamację" }));
  });

  it("counts a typed number when the field is left, within the pieces the API gives", () => {
    show();
    openForm();
    const cap = within(dialog()).getByRole("spinbutton", { name: "Ilość: Czapka" }) as HTMLInputElement;

    fireEvent.change(cap, { target: { value: "" } });
    expect(cap.value).toBe("");
    fireEvent.change(cap, { target: { value: "9" } });
    fireEvent.blur(cap);

    expect(cap.value).toBe(String(delivered().lines.find((line) => line.variantId === CAP)?.requestableQuantity));
  });

  it("sends a guest's request with the token of the link", async () => {
    vi.mocked(submitReturnRequest).mockResolvedValue({ status: "ok", data: request() });
    show(delivered(), { orderId: ORDER_ID, accessToken: "token-1" });
    openForm();
    more("Czapka");

    await act(async () => send());

    expect(vi.mocked(submitReturnRequest).mock.calls[0][0]).toEqual({ orderId: ORDER_ID, accessToken: "token-1" });
  });

  it("shows a violation of the API at its line and moves the focus there", async () => {
    vi.mocked(submitReturnRequest).mockResolvedValue({ status: "invalid", violations: [{ propertyPath: "lines[0].quantity", title: "Ta liczba sztuk nie jest już dostępna." }] });
    show();
    openForm();
    more("Czapka");

    await act(async () => send());

    const cap = within(dialog()).getByRole("spinbutton", { name: "Ilość: Czapka" });
    expect(cap.getAttribute("aria-invalid")).toBe("true");
    expect(document.getElementById(cap.getAttribute("aria-describedby") ?? "")?.textContent).toBe("Ta liczba sztuk nie jest już dostępna.");
    expect(document.activeElement).toBe(cap);
  });

  it("sends a retry of the same content with the same key and a changed content with a new one", async () => {
    vi.mocked(submitReturnRequest).mockResolvedValue({ status: "failed" });
    show();
    openForm();
    more("Czapka");

    await act(async () => send());
    expect(within(dialog()).getByRole("alert").textContent).toBe("Nie udało się wysłać zgłoszenia. Spróbuj ponownie.");
    await act(async () => send());
    more("Buty szosowe Tarvik Asfalt 200, czarne, 42");
    await act(async () => send());

    const keys = vi.mocked(submitReturnRequest).mock.calls.map((call) => call[2]);
    expect(keys[1]).toBe(keys[0]);
    expect(keys[2]).not.toBe(keys[0]);
  });

  it("sends one request for a double click and keeps the fields while it runs", async () => {
    let answer: (value: Awaited<ReturnType<typeof submitReturnRequest>>) => void = () => {};
    vi.mocked(submitReturnRequest).mockReturnValue(new Promise((resolve) => (answer = resolve)));
    show();
    openForm();
    more("Czapka");

    const button = within(dialog()).getByRole("button", { name: "Wyślij zgłoszenie" });
    fireEvent.click(button);
    fireEvent.click(button);
    expect(button.textContent).toBe("Wysyłanie…");
    const cap = within(dialog()).getByRole("spinbutton", { name: "Ilość: Czapka" }) as HTMLInputElement;
    expect(cap.getAttribute("aria-disabled")).toBe("true");
    more("Czapka");
    expect(cap.value).toBe("1");
    await act(async () => answer({ status: "rate_limited", detail: "Spróbuj za godzinę." }));

    expect(submitReturnRequest).toHaveBeenCalledOnce();
    expect(within(dialog()).getByRole("alert").textContent).toBe("Spróbuj za godzinę.");
  });

  it("closes the form, tells why and reads the order again when the time of the kind is over", async () => {
    vi.mocked(submitReturnRequest).mockResolvedValue({ status: "conflict", windowClosed: true, detail: "Termin zwrotu minął." });
    show();
    openForm();
    more("Czapka");

    await act(async () => send());

    expect(screen.queryByRole("dialog")).toBeNull();
    expect(screen.getByRole("alert").textContent).toBe("Termin zwrotu minął.");
    expect(onSubmitted).toHaveBeenCalledOnce();
  });
});

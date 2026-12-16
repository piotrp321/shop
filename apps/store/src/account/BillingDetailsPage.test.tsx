// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { type BillingDetails, loadBillingDetails, removeBillingDetails, saveBillingDetails } from "@/api/client";
import { navigateTo } from "@/checkout/navigate";
import { BillingDetailsPage } from "./BillingDetailsPage";

vi.mock("@/api/client", () => ({ loadBillingDetails: vi.fn(), saveBillingDetails: vi.fn(), removeBillingDetails: vi.fn() }));
vi.mock("@/checkout/navigate", () => ({ navigateTo: vi.fn() }));

const LOGIN = `/auth/login?returnTo=${encodeURIComponent("/konto/dane-do-faktury")}`;
const COMPANY: BillingDetails = { type: "company", name: "Firma Żółw", nip: "5260250274", street: "ul. Długa 5/3", postalCode: "90-001", city: "Łódź", country: "PL" };

beforeEach(() => {
  vi.mocked(loadBillingDetails).mockReset();
  vi.mocked(saveBillingDetails).mockReset();
  vi.mocked(removeBillingDetails).mockReset();
  vi.mocked(navigateTo).mockReset();
});

afterEach(cleanup);

async function renderPage() {
  render(<BillingDetailsPage />);
  await act(async () => {});
}

const field = (name: string) => screen.getByLabelText(name) as HTMLInputElement;
const type = (name: string, value: string) => fireEvent.change(field(name), { target: { value } });
const click = (name: string) => act(async () => void fireEvent.click(screen.getByRole("button", { name })));

/** A promise and the function that settles it, for a request that is still running. */
function pending<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((settle) => (resolve = settle));
  return { promise, resolve };
}

describe("the billing details of the account", () => {
  it("shows what is loading and then the remembered details in the form", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "ok", data: COMPANY });
    render(<BillingDetailsPage />);
    expect(screen.getByText("Wczytywanie…")).toBeTruthy();
    await act(async () => {});

    expect(screen.getByRole("heading", { level: 2, name: "Dane do faktury" })).toBeTruthy();
    expect((screen.getByRole("radio", { name: "Firma" }) as HTMLInputElement).checked).toBe(true);
    expect(field("Nazwa firmy").value).toBe("Firma Żółw");
    expect(field("NIP").value).toBe("5260250274");
    expect(field("Ulica i numer").value).toBe("ul. Długa 5/3");
    expect(field("Kod pocztowy").value).toBe("90-001");
    expect(field("Miejscowość").value).toBe("Łódź");
    expect(screen.getByRole("button", { name: "Usuń dane" })).toBeTruthy();
  });

  it("says there are none and offers an empty form without the removal", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "not_found" });
    await renderPage();

    expect(screen.getByText("Nie masz zapamiętanych danych do faktury.")).toBeTruthy();
    expect(field("Nazwa firmy").value).toBe("");
    expect(screen.getByRole("button", { name: "Zapisz" })).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Usuń dane" })).toBeNull();
  });

  it("shows a failed read with a retry that reads again", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValueOnce({ status: "failed" }).mockResolvedValueOnce({ status: "ok", data: COMPANY });
    await renderPage();

    expect(screen.getByText("Nie udało się wczytać danych do faktury. Spróbuj ponownie.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Zapisz" })).toBeNull();
    await click("Spróbuj ponownie");

    expect(field("Nazwa firmy").value).toBe("Firma Żółw");
  });

  it("takes a customer without a session to the login, which brings them back", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "unauthorized" });
    await renderPage();

    expect(navigateTo).toHaveBeenCalledWith(LOGIN);
    expect(screen.queryByRole("button", { name: "Zapisz" })).toBeNull();
  });

  it("saves a person without a NIP, shows what the API saved and moves the focus to the message", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "not_found" });
    const saved: BillingDetails = { type: "person", name: "Anna Nowak", nip: null, street: "Krótka 3", postalCode: "30-001", city: "Kraków", country: "PL" };
    vi.mocked(saveBillingDetails).mockResolvedValue({ status: "ok", data: saved });
    await renderPage();

    fireEvent.click(screen.getByRole("radio", { name: "Osoba prywatna" }));
    expect(screen.queryByLabelText("NIP")).toBeNull();
    type("Imię i nazwisko", " Anna Nowak ");
    type("Ulica i numer", "Krótka 3");
    type("Kod pocztowy", "30-001");
    type("Miejscowość", "Kraków");
    await click("Zapisz");

    expect(saveBillingDetails).toHaveBeenCalledWith({ type: "person", name: " Anna Nowak ", street: "Krótka 3", postalCode: "30-001", city: "Kraków" });
    expect(field("Imię i nazwisko").value).toBe("Anna Nowak");
    const message = screen.getByText("Zapisaliśmy dane do faktury.");
    expect(document.activeElement).toBe(message.closest("[tabindex]"));
    expect(screen.getByRole("button", { name: "Usuń dane" })).toBeTruthy();
  });

  it("shows the violations of the API at their fields and moves the focus to the first one", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "ok", data: COMPANY });
    vi.mocked(saveBillingDetails).mockResolvedValue({
      status: "invalid",
      violations: [
        { propertyPath: "postalCode", title: "Podaj kod pocztowy w formacie 00-000." },
        { propertyPath: "nip", title: "NIP ma niepoprawną sumę kontrolną." },
      ],
    });
    await renderPage();

    type("NIP", "5260250275");
    await click("Zapisz");

    expect(screen.getByText("NIP ma niepoprawną sumę kontrolną.")).toBeTruthy();
    expect(screen.getByText("Podaj kod pocztowy w formacie 00-000.")).toBeTruthy();
    expect(field("NIP").getAttribute("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(field("NIP"));

    type("NIP", "5260250274");
    expect(screen.queryByText("NIP ma niepoprawną sumę kontrolną.")).toBeNull();
    expect(screen.getByText("Podaj kod pocztowy w formacie 00-000.")).toBeTruthy();
  });

  it("locks the form while the save runs and sends it once", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "ok", data: COMPANY });
    const save = pending<Awaited<ReturnType<typeof saveBillingDetails>>>();
    vi.mocked(saveBillingDetails).mockReturnValue(save.promise);
    await renderPage();

    await click("Zapisz");
    expect(field("Nazwa firmy").readOnly).toBe(true);
    expect(field("Nazwa firmy").getAttribute("aria-disabled")).toBe("true");
    expect(screen.getByRole("button", { name: "Zapisz" }).getAttribute("aria-disabled")).toBe("true");
    await click("Zapisz");
    await click("Usuń dane");
    expect(saveBillingDetails).toHaveBeenCalledTimes(1);
    expect(removeBillingDetails).not.toHaveBeenCalled();

    await act(async () => save.resolve({ status: "ok", data: COMPANY }));
    expect(field("Nazwa firmy").readOnly).toBe(false);
  });

  it("says a failed save, keeps what was typed and moves the focus to the message", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "ok", data: COMPANY });
    vi.mocked(saveBillingDetails).mockResolvedValue({ status: "failed" });
    await renderPage();

    type("Nazwa firmy", "Nowa nazwa");
    await click("Zapisz");

    const alert = screen.getByRole("alert");
    expect(alert.textContent).toContain("Nie udało się zapisać danych do faktury. Spróbuj ponownie.");
    expect(document.activeElement).toBe(alert);
    expect(field("Nazwa firmy").value).toBe("Nowa nazwa");
  });

  it("removes the details, empties the form and says so", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "ok", data: COMPANY });
    vi.mocked(removeBillingDetails).mockResolvedValue({ status: "ok" });
    await renderPage();

    await click("Usuń dane");

    expect(removeBillingDetails).toHaveBeenCalledTimes(1);
    expect(field("Nazwa firmy").value).toBe("");
    expect(screen.queryByRole("button", { name: "Usuń dane" })).toBeNull();
    const message = screen.getByText("Usunęliśmy dane do faktury.");
    expect(document.activeElement).toBe(message.closest("[tabindex]"));
  });

  it("takes the customer to the login when the session ended before a save", async () => {
    vi.mocked(loadBillingDetails).mockResolvedValue({ status: "ok", data: COMPANY });
    vi.mocked(saveBillingDetails).mockResolvedValue({ status: "unauthorized" });
    await renderPage();

    await click("Zapisz");

    expect(navigateTo).toHaveBeenCalledWith(LOGIN);
  });
});

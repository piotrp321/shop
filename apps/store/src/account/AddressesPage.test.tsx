// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { loadAddresses, makeAddressDefault, removeAddress, saveAddress, type SavedAddress } from "@/api/client";
import { navigateTo } from "@/checkout/navigate";
import { AddressesPage } from "./AddressesPage";

vi.mock("@/api/client", () => ({ loadAddresses: vi.fn(), saveAddress: vi.fn(), removeAddress: vi.fn(), makeAddressDefault: vi.fn() }));
vi.mock("@/checkout/navigate", () => ({ navigateTo: vi.fn() }));

const HOME: SavedAddress = { id: "00000000-0000-4000-8000-0000000000a1", fullName: "Jan Kowalski", phone: "600100200", street: "ul. Długa 5/3", postalCode: "90-001", city: "Łódź", country: "PL", isDefault: true };
const WORK: SavedAddress = { ...HOME, id: "00000000-0000-4000-8000-0000000000a2", street: "ul. Biurowa 7", isDefault: false };

beforeEach(() => {
  for (const mock of [loadAddresses, saveAddress, removeAddress, makeAddressDefault, navigateTo]) vi.mocked(mock).mockReset();
});

afterEach(cleanup);

async function renderPage() {
  render(<AddressesPage />);
  await act(async () => {});
}

const field = (name: string) => screen.getByLabelText(name) as HTMLInputElement;
const type = (name: string, value: string) => fireEvent.change(field(name), { target: { value } });
const click = (name: string | RegExp) => act(async () => void fireEvent.click(screen.getByRole("button", { name })));

describe("the addresses of the account", () => {
  it("lists the addresses with the default marked and says when there are none", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [HOME, WORK] } });
    await renderPage();

    const items = screen.getAllByRole("listitem");
    expect(items[0].textContent).toContain("Domyślny");
    expect(within(items[1]).getByRole("button", { name: /Ustaw jako domyślny/ })).toBeTruthy();
    cleanup();

    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [] } });
    await renderPage();
    expect(screen.getByText("Nie masz zapisanych adresów.")).toBeTruthy();
  });

  it("adds an address and shows the book the API answers, with the message focused", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [] } });
    vi.mocked(saveAddress).mockResolvedValue({ status: "ok", data: { items: [HOME] } });
    await renderPage();
    await click("Dodaj adres");
    expect(document.activeElement).toBe(field("Imię i nazwisko"));
    type("Imię i nazwisko", HOME.fullName);
    type("Telefon", HOME.phone);
    type("Ulica i numer", HOME.street);
    type("Kod pocztowy", HOME.postalCode);
    type("Miejscowość", HOME.city);
    await click("Zapisz adres");

    expect(saveAddress).toHaveBeenCalledWith(null, { fullName: HOME.fullName, phone: HOME.phone, street: HOME.street, postalCode: HOME.postalCode, city: HOME.city });
    expect(screen.getByRole("status").textContent).toBe("Dodaliśmy adres.");
    expect(document.activeElement?.id).toBe("account-address-notice");
    expect(screen.getAllByRole("listitem")).toHaveLength(1);
  });

  it("shows the violations of the API at the fields and focuses the first", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [] } });
    vi.mocked(saveAddress).mockResolvedValue({ status: "invalid", violations: [{ propertyPath: "postalCode", title: "Podaj kod pocztowy w formacie 00-000." }] });
    await renderPage();
    await click("Dodaj adres");
    await click("Zapisz adres");

    expect(field("Kod pocztowy").getAttribute("aria-invalid")).toBe("true");
    expect(screen.getByText("Podaj kod pocztowy w formacie 00-000.")).toBeTruthy();
    expect(document.activeElement).toBe(field("Kod pocztowy"));
  });

  it("shows the detail of a full book as an alert", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [HOME] } });
    vi.mocked(saveAddress).mockResolvedValue({ status: "conflict", detail: "Możesz zapisać najwyżej 20 adresów.", violations: [] });
    await renderPage();
    await click("Dodaj adres");
    await click("Zapisz adres");

    expect(screen.getByRole("alert").textContent).toBe("Możesz zapisać najwyżej 20 adresów.");
  });

  it("removes an address and makes another the default", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "ok", data: { items: [HOME, WORK] } });
    vi.mocked(makeAddressDefault).mockResolvedValue({ status: "ok", data: { items: [{ ...WORK, isDefault: true }, { ...HOME, isDefault: false }] } });
    vi.mocked(removeAddress).mockResolvedValue({ status: "ok", data: { items: [{ ...WORK, isDefault: true }] } });
    await renderPage();

    await click(/domyślny.*Biurowa 7/);
    expect(makeAddressDefault).toHaveBeenCalledWith(WORK.id);
    await click(/Usuń.*Długa 5\/3/);
    expect(removeAddress).toHaveBeenCalledWith(HOME.id);
    expect(screen.getAllByRole("listitem")).toHaveLength(1);
  });

  it("sends a customer whose session ended to the login", async () => {
    vi.mocked(loadAddresses).mockResolvedValue({ status: "unauthorized" });
    await renderPage();

    expect(navigateTo).toHaveBeenCalledWith(`/auth/login?returnTo=${encodeURIComponent("/konto/adresy")}`);
  });
});

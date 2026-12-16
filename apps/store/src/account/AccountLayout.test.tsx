// @vitest-environment jsdom
import { cleanup, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useSiteSwitches } from "@/components/SiteSwitches";
import { AccountLayout } from "./AccountLayout";

vi.mock("next/navigation", () => ({ usePathname: () => "/konto/zamowienia/0199a0b0-0000-7000-8000-000000000001" }));
vi.mock("@/components/SiteSwitches", () => ({ useSiteSwitches: vi.fn() }));

const switches = (customerAccounts: boolean, loaded = true) => vi.mocked(useSiteSwitches).mockReturnValue({ demoNotice: false, customerAccounts, loaded });
const page = vi.fn(() => <p>Strona konta</p>);

function Page() {
  return page();
}

beforeEach(() => page.mockClear());
afterEach(cleanup);

describe("the account pages", () => {
  it("show the menu of the account with the current page, the account console of Keycloak and the logout", () => {
    switches(true);
    render(
      <AccountLayout>
        <Page />
      </AccountLayout>,
    );

    expect(screen.getByRole("heading", { level: 1, name: "Moje konto" })).toBeTruthy();
    const menu = within(screen.getByRole("navigation", { name: "Konto" }));
    expect(menu.getByRole("link", { name: "Zamówienia" }).getAttribute("aria-current")).toBe("page");
    expect(menu.getByRole("link", { name: "Dane do faktury" }).getAttribute("href")).toBe("/konto/dane-do-faktury");
    expect(menu.getByRole("link", { name: "Dane do faktury" }).getAttribute("aria-current")).toBeNull();
    expect(menu.getByRole("link", { name: "Dane konta i usunięcie konta" }).getAttribute("href")).toBe("/auth/account");
    expect(menu.getByRole("button", { name: "Wyloguj się" }).closest("form")?.getAttribute("action")).toBe("/auth/logout");
    expect(screen.getByText("Strona konta")).toBeTruthy();
  });

  it("wait for the switches of the deployment before the page reads the account", () => {
    switches(true, false);
    render(
      <AccountLayout>
        <Page />
      </AccountLayout>,
    );

    expect(page).not.toHaveBeenCalled();
    expect(screen.getByText("Wczytywanie…")).toBeTruthy();
  });

  it("answer with the 404 view, without the page and so without the login, where customer accounts are off (#848)", () => {
    switches(false);
    render(
      <AccountLayout>
        <Page />
      </AccountLayout>,
    );

    expect(page).not.toHaveBeenCalled();
    expect(screen.getByRole("heading", { name: "Nie znaleźliśmy tej strony." })).toBeTruthy();
    expect(screen.queryByRole("navigation", { name: "Konto" })).toBeNull();
  });
});

// @vitest-environment jsdom
import { cleanup, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import type { AccountSessionResult } from "@/api/client";
import { SiteSwitchesProvider } from "@/components/SiteSwitches";
import { AccountMenu } from "./AccountMenu";
import { HeaderAccount } from "./header-account";

vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useSearchParams: () => new URLSearchParams("category=abc&page=2"),
}));

/** The menu in the header, whose `HeaderSession` gives it the account read with the summary of the cart (`null`: loading). */
const menu = (account: AccountSessionResult | null) => (
  <HeaderAccount value={account}>
    <AccountMenu />
  </HeaderAccount>
);
const renderMenu = (account: AccountSessionResult | null) => render(menu(account));

afterEach(cleanup);

describe("AccountMenu", () => {
  it("links to the login with the current path as returnTo when nobody is signed in", async () => {
    renderMenu({ status: "ok", session: null });

    const link = await screen.findByRole("link", { name: "Zaloguj się" });
    expect(link.getAttribute("href")).toBe(`/auth/login?returnTo=${encodeURIComponent("/?category=abc&page=2")}`);
    expect(screen.queryByText(/Zalogowany jako/)).toBeNull();
  });

  it("shows the name and a logout form that POSTs to /auth/logout", async () => {
    renderMenu({ status: "ok", session: { name: "Jan", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" } });

    expect(await screen.findByText("Zalogowany jako Jan")).toBeTruthy();
    const button = screen.getByRole("button", { name: "Wyloguj się" });
    expect(button.getAttribute("type")).toBe("submit");
    const form = button.closest("form")!;
    expect(form.getAttribute("method")).toBe("post");
    expect(form.getAttribute("action")).toBe("/auth/logout");
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();
  });

  it("shows neither while the session is loading", () => {
    renderMenu(null);

    expect(screen.queryByRole("link")).toBeNull();
    expect(screen.queryByRole("button")).toBeNull();
  });

  it("shows neither when the session cannot be checked", async () => {
    renderMenu({ status: "unavailable" });

    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(screen.queryByRole("link")).toBeNull();
    expect(screen.queryByRole("button")).toBeNull();
  });
});

describe("AccountMenu with the site switches", () => {
  const renderOnSite = (account: AccountSessionResult | null, customerAccounts: boolean) =>
    render(<SiteSwitchesProvider switches={{ demoNotice: false, customerAccounts, sentry: null }}>{menu(account)}</SiteSwitchesProvider>);

  it("hides the login link when the customer accounts are off", async () => {
    renderOnSite({ status: "ok", session: null }, false);

    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();
  });

  it("shows the login link when the customer accounts are on", async () => {
    renderOnSite({ status: "ok", session: null }, true);

    expect(await screen.findByRole("link", { name: "Zaloguj się" })).toBeTruthy();
  });

  it("still shows a signed-in customer and the logout form when the customer accounts are off", async () => {
    renderOnSite({ status: "ok", session: { name: "Jan", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" } }, false);

    expect(await screen.findByText("Zalogowany jako Jan")).toBeTruthy();
    expect(screen.getByRole("button", { name: "Wyloguj się" })).toBeTruthy();
  });
});

describe("AccountMenu: the order history", () => {
  it("links a signed-in customer to their orders", async () => {
    renderMenu({ status: "ok", session: { name: "Jan", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" } });

    const link = await screen.findByRole("link", { name: "Moje zamówienia" });
    expect(link.getAttribute("href")).toBe("/konto/zamowienia");
  });

  it("does not offer the orders to a visitor, while loading or when the session cannot be checked", async () => {
    renderMenu({ status: "ok", session: null });
    await screen.findByRole("link", { name: "Zaloguj się" });
    expect(screen.queryByRole("link", { name: "Moje zamówienia" })).toBeNull();
    cleanup();

    renderMenu(null);
    expect(screen.queryByRole("link", { name: "Moje zamówienia" })).toBeNull();
    cleanup();

    renderMenu({ status: "unavailable" });
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(screen.queryByRole("link", { name: "Moje zamówienia" })).toBeNull();
  });
});

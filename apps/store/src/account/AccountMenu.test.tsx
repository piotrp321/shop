// @vitest-environment jsdom
import { act, cleanup, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { type AccountSessionResult, loadSiteSwitches } from "@/api/client";
import { SiteSwitchesProvider } from "@/components/SiteSwitches";
import { AccountMenu } from "./AccountMenu";
import { HeaderAccount } from "./header-account";
import { announceSession } from "./session-events";

vi.mock("@/api/client", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/api/client")>()),
  loadSiteSwitches: vi.fn(),
}));
vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useSearchParams: () => new URLSearchParams("category=abc&page=2"),
}));

beforeEach(() => {
  vi.mocked(loadSiteSwitches).mockReset();
});

/** The menu in the header, whose `CartBadge` gives it the account read with the summary of the cart (`null`: loading). */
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
    expect(button.getAttribute("data-slot")).toBe("button");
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

// The checkout reads the session again after a changed buyer (docs/features/checkout/spec.md, „Zmiana kupującego”):
// the header shows what it read, without a request of its own (U3).
describe("AccountMenu after another part of the page read the session", () => {
  const JAN = { name: "Jan Kowalski", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" };
  const ANNA = { name: "Anna Nowak", email: "anna.nowak@example.com", buyer: "buyer-tag-of-anna" };
  const renderOnSite = (account: AccountSessionResult | null) => render(<SiteSwitchesProvider>{menu(account)}</SiteSwitchesProvider>);

  beforeEach(() => {
    vi.mocked(loadSiteSwitches).mockResolvedValue({ demoNotice: false, customerAccounts: true });
  });

  it("shows the account announced, then nobody, with the login link", async () => {
    renderOnSite({ status: "ok", session: JAN });
    expect(await screen.findByText("Zalogowany jako Jan Kowalski")).toBeTruthy();

    act(() => announceSession(ANNA));
    expect(screen.getByText("Zalogowany jako Anna Nowak")).toBeTruthy();
    expect(screen.queryByText(/Jan Kowalski/)).toBeNull();

    act(() => announceSession(null));
    expect(screen.getByRole("link", { name: "Zaloguj się" })).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Wyloguj się" })).toBeNull();
  });

  it("shows the account announced to a guest", async () => {
    renderOnSite({ status: "ok", session: null });
    await screen.findByRole("link", { name: "Zaloguj się" });

    act(() => announceSession(JAN));
    expect(screen.getByText("Zalogowany jako Jan Kowalski")).toBeTruthy();
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();
  });

  it("keeps the session announced while the read of the header was on its way, when that read answers later", async () => {
    const { rerender } = renderOnSite(null);

    act(() => announceSession(ANNA));
    rerender(<SiteSwitchesProvider>{menu({ status: "ok", session: JAN })}</SiteSwitchesProvider>);

    expect(screen.getByText("Zalogowany jako Anna Nowak")).toBeTruthy();
    expect(screen.queryByText(/Jan Kowalski/)).toBeNull();
  });
});

describe("AccountMenu with the site switches", () => {
  const renderOnSite = (account: AccountSessionResult | null) => render(<SiteSwitchesProvider>{menu(account)}</SiteSwitchesProvider>);

  it("hides the login link when the customer accounts are off", async () => {
    vi.mocked(loadSiteSwitches).mockResolvedValue({ demoNotice: false, customerAccounts: false });
    renderOnSite({ status: "ok", session: null });

    await vi.waitFor(() => expect(loadSiteSwitches).toHaveBeenCalled());
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();
  });

  it("shows the login link when the customer accounts are on", async () => {
    vi.mocked(loadSiteSwitches).mockResolvedValue({ demoNotice: false, customerAccounts: true });
    renderOnSite({ status: "ok", session: null });

    expect(await screen.findByRole("link", { name: "Zaloguj się" })).toBeTruthy();
  });

  it("does not show the login link before the switches are read, so it never flashes on a store without accounts", async () => {
    vi.mocked(loadSiteSwitches).mockReturnValue(new Promise(() => {}));
    renderOnSite({ status: "ok", session: null });

    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();
  });

  it("shows the login link when the switches cannot be read (the default state)", async () => {
    // loadSiteSwitches itself gives the defaults for a failed read.
    vi.mocked(loadSiteSwitches).mockResolvedValue({ demoNotice: false, customerAccounts: true });
    renderOnSite({ status: "ok", session: null });

    expect(await screen.findByRole("link", { name: "Zaloguj się" })).toBeTruthy();
  });

  it("still shows a signed-in customer and the logout form when the customer accounts are off", async () => {
    vi.mocked(loadSiteSwitches).mockResolvedValue({ demoNotice: false, customerAccounts: false });
    renderOnSite({ status: "ok", session: { name: "Jan", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" } });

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

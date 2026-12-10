// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/api/client", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/api/client")>()),
  loadMenu: vi.fn(),
}));
vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useSearchParams: () => new URLSearchParams(),
}));

import { HeaderAccount } from "@/account/header-account";
import { loadMenu } from "@/api/client";
import { TREE } from "./fixtures";
import { announcePanel } from "./header-panels";
import { menuDepartments, menuTree } from "./menu";
import { MobileMenu } from "./MobileMenu";

beforeEach(() => {
  vi.mocked(loadMenu).mockResolvedValue(menuTree(TREE));
});

afterEach(() => {
  cleanup();
  vi.mocked(loadMenu).mockReset();
});

const trigger = () => screen.getByRole("button", { name: "Menu" });

// The panel the button controls; `null` while it is closed (hidden).
const panel = () => {
  const element = document.getElementById(trigger().getAttribute("aria-controls")!)!;
  return element.hidden ? null : element;
};

async function open() {
  render(<MobileMenu departments={menuDepartments(TREE)} />);
  trigger().focus();
  await act(async () => fireEvent.click(trigger()));
  return panel()!;
}

describe("MobileMenu", () => {
  it("is a closed Menu button that reads nothing before it opens", () => {
    render(<MobileMenu departments={menuDepartments(TREE)} />);
    expect(trigger().getAttribute("aria-expanded")).toBe("false");
    expect(panel()).toBeNull();
    expect(loadMenu).not.toHaveBeenCalled();
  });

  it("opens a panel with the departments and the information pages, and the button says it is open", async () => {
    const dialog = await open();
    expect(trigger().getAttribute("aria-expanded")).toBe("true");
    const departments = within(dialog).getByRole("navigation", {
      name: "Działy",
    });
    expect(within(departments).getByRole("link", { name: "Bieganie" }).getAttribute("href")).toBe("/bieganie");
    expect(within(departments).getByRole("link", { name: "Rower" }).getAttribute("href")).toBe("/rower");
    const info = within(dialog).getByRole("navigation", { name: "Informacje" });
    expect(
      within(info)
        .getAllByRole("link")
        .map((link) => link.getAttribute("href")),
    ).toEqual(["/kontakt", "/dostawa-i-platnosci", "/zwroty-i-reklamacje", "/o-demo", "/regulamin", "/polityka-prywatnosci"]);
  });

  it("shows the levels 2 and 3 of a department under its button, read once from the menu", async () => {
    const dialog = await open();
    const toggle = within(dialog).getByRole("button", {
      name: "Kategorie: Bieganie",
    });
    const list = document.getElementById(toggle.getAttribute("aria-controls")!)!;
    expect(list.hidden).toBe(true);
    fireEvent.click(toggle);
    expect(toggle.getAttribute("aria-expanded")).toBe("true");
    expect(list.hidden).toBe(false);
    expect(
      within(list)
        .getAllByRole("link")
        .map((link) => link.getAttribute("href")),
    ).toEqual(["/bieganie/buty", "/bieganie/buty/trailowe", "/bieganie/odziez"]);
    expect(loadMenu).toHaveBeenCalledTimes(1);
  });

  it("closes with the same button", async () => {
    await open();
    fireEvent.click(trigger());
    expect(panel()).toBeNull();
    expect(trigger().getAttribute("aria-expanded")).toBe("false");
  });

  it("closes with Escape from inside and gives the focus back to the Menu button", async () => {
    const dialog = await open();
    const link = within(dialog).getByRole("link", { name: "Bieganie" });
    link.focus();
    fireEvent.keyDown(link, { key: "Escape" });
    expect(panel()).toBeNull();
    await waitFor(() => expect(document.activeElement).toBe(trigger()));
  });

  it("closes when the focus moves to something outside it, so no focus is hidden under it", async () => {
    render(
      <>
        <MobileMenu departments={menuDepartments(TREE)} />
        <button type="button">Poza</button>
      </>,
    );
    await act(async () => fireEvent.click(trigger()));
    const outside = screen.getByRole("button", { name: "Poza" });
    fireEvent.blur(within(panel()!).getByRole("link", { name: "Bieganie" }), { relatedTarget: outside });
    expect(panel()).toBeNull();
  });

  it("closes when „Moje zamówienia” of the signed-in account is followed", async () => {
    const session = { name: "Jan", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" };
    render(
      <HeaderAccount value={{ status: "ok", session }}>
        <MobileMenu departments={menuDepartments(TREE)} />
      </HeaderAccount>,
    );
    await act(async () => fireEvent.click(trigger()));
    const orders = within(panel()!).getByRole("link", { name: "Moje zamówienia" });
    orders.addEventListener("click", (event) => event.preventDefault());
    fireEvent.click(orders);
    expect(panel()).toBeNull();
  });

  it("closes when another panel of the header opens", async () => {
    await open();
    act(() => announcePanel("search"));
    expect(panel()).toBeNull();
  });
});

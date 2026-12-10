// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, describe, expect, it, vi } from "vitest";

vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useSearchParams: () => new URLSearchParams(),
  useRouter: () => ({ push: vi.fn() }),
}));
vi.mock("@/api/client", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/api/client")>()),
  loadMenu: vi.fn(() => new Promise(() => {})),
  loadCartSummary: vi.fn(() => new Promise(() => {})),
  loadAccountSession: vi.fn(() => new Promise(() => {})),
}));

import { isValidElement } from "react";
import { STORE_NAME } from "@/site";
import { TREE } from "./fixtures";
import { DepartmentLinks } from "./DepartmentLinks";
import { DepartmentsMenu } from "./DepartmentsMenu";
import { MobileMenu } from "./MobileMenu";
import { SearchBox } from "./SearchBox";
import { SiteHeader } from "./SiteHeader";

afterEach(cleanup);

const header = (categories: Parameters<typeof SiteHeader>[0]["categories"] = TREE) => <SiteHeader categories={categories} search={<SearchBox />} />;

/** The tab order of the page without a stylesheet: the document order of the interactive elements outside closed (hidden) panels. */
const tabOrder = () =>
  [...document.querySelectorAll<HTMLElement>("header a[href], header button, header input")].filter((element) => element.closest("[hidden]") === null).map((element) => {
    if (element.tagName === "INPUT") return "search field";
    if (element.getAttribute("type") === "submit") return "search button";
    return (element.getAttribute("aria-label") ?? element.textContent ?? "").trim();
  });

describe("SiteHeader", () => {
  it("has the brand, the search, the cart, the Menu button and then the departments in the document (tab) order, which is the visual order of a phone and of a wide screen", () => {
    render(header());
    const order = tabOrder();
    const position = (name: string | RegExp) => order.findIndex((entry) => (typeof name === "string" ? entry === name : name.test(entry)));
    expect(order.slice(0, 3)).toEqual(["Kontakt", "Dostawa i płatności", "Zwroty i reklamacje"]);
    expect(position(STORE_NAME)).toBe(3);
    expect(position("search field")).toBeGreaterThan(position(STORE_NAME));
    expect(position("search button")).toBeGreaterThan(position("search field"));
    expect(position(/Koszyk/)).toBeGreaterThan(position("search button"));
    expect(position("Menu")).toBeGreaterThan(position(/Koszyk/));
    expect(position("Wszystkie działy")).toBeGreaterThan(position("Menu"));
    expect(position("O demo")).toBe(order.length - 1);
  });

  it("keeps the department links in the HTML, without levels 2 and 3", () => {
    const html = renderToStaticMarkup(header());
    expect(html).toContain('href="/bieganie"');
    expect(html).toContain('href="/rower"');
    expect(html).not.toContain("/bieganie/buty");
    expect(html).not.toContain("Trailowe");
  });

  it("gives the menus (Client Components, so their props are in the RSC payload) only the departments, nothing of their subtrees", () => {
    const found: unknown[] = [];
    const walk = (value: unknown): void => {
      if (Array.isArray(value)) return value.forEach(walk);
      if (!isValidElement(value)) return;
      if ([DepartmentsMenu, DepartmentLinks, MobileMenu].includes(value.type as never)) found.push((value.props as { departments: unknown }).departments);
      walk((value.props as { children?: unknown }).children);
    };
    walk(SiteHeader({ categories: TREE, search: null }));
    const departments = [
      { id: "bieganie", name: "Bieganie", path: "bieganie" },
      { id: "rower", name: "Rower", path: "rower" },
    ];
    expect(found).toEqual([departments, departments, departments]);
  });

  it("has no departments button and no department links when the tree could not be read; the brand, the cart and the menu stay", () => {
    render(header(null));
    expect(screen.queryByRole("button", { name: "Wszystkie działy" })).toBeNull();
    expect(screen.queryByRole("link", { name: "Bieganie" })).toBeNull();
    expect(screen.getByRole("link", { name: STORE_NAME })).toBeTruthy();
    expect(screen.getByRole("button", { name: "Menu" })).toBeTruthy();
  });

  it("closes the open compact search when the departments panel opens, so the two panels are never open together (#370)", () => {
    render(header());
    const toggle = screen.getByRole("button", { name: "Wyszukiwarka" });
    fireEvent.click(toggle);
    expect(toggle.getAttribute("aria-expanded")).toBe("true");
    fireEvent.click(screen.getByRole("button", { name: "Wszystkie działy" }));
    expect(screen.getByRole("button", { name: "Wszystkie działy" }).getAttribute("aria-expanded")).toBe("true");
    expect(toggle.getAttribute("aria-expanded")).toBe("false");
    expect(screen.getByRole("search").getAttribute("data-state")).toBe("closed");
  });
});

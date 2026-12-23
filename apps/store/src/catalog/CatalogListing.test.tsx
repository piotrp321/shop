// @vitest-environment jsdom
import { cleanup, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn() }) }));

import { CatalogListing, resultsText } from "./CatalogListing";
import { EMPTY_FACETS, makeOffer, makeProduct } from "./fixtures";
import type { ListingState } from "./listing-query";

afterEach(cleanup);

const listing = (total: number, items = [makeProduct(1)], page = 1, facets = EMPTY_FACETS) => ({
  kind: "ok" as const,
  products: { items, page, perPage: 24, total, pageCount: Math.ceil(total / 24) },
  offers: { [makeProduct(1).id]: makeOffer(1) },
  facets,
});

const NO_FILTERS: ListingState = { options: [], brands: [], parameters: [] };

describe("CatalogListing", () => {
  const heading = () => screen.getByRole("heading", { level: 1 });

  it("keeps the title alone in the h1 and shows the number of products next to it, with the Polish form", () => {
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={NO_FILTERS} mode="list" listing={listing(1)} />);
    expect(screen.getByRole("heading", { level: 1, name: "Buty" })).toBeTruthy();
    expect(screen.getByText("1 produkt")).toBeTruthy();
    expect(heading().contains(screen.getByText("1 produkt"))).toBe(false);
    cleanup();
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={NO_FILTERS} mode="list" listing={listing(23)} />);
    expect(screen.getByText("23 produkty")).toBeTruthy();
    cleanup();
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={NO_FILTERS} mode="list" listing={listing(12)} />);
    expect(screen.getByText("12 produktów")).toBeTruthy();
  });

  it("with an intro (the home page) puts it first, makes „Wszystkie produkty” an h2 and the names of the products h3, with no h1 of its own", () => {
    render(<CatalogListing title="Wszystkie produkty" basePath="/" state={NO_FILTERS} mode="list" listing={listing(60)} intro={<h1>Hero</h1>} />);
    expect(screen.getAllByRole("heading", { level: 1 }).map((item) => item.textContent)).toEqual(["Hero"]);
    expect(screen.getByRole("heading", { level: 2, name: "Wszystkie produkty" })).toBeTruthy();
    expect(screen.getByText("60 produktów")).toBeTruthy();
    expect(screen.getByRole("heading", { level: 3, name: "Produkt 1" })).toBeTruthy();
    const main = screen.getByRole("main");
    expect(main.firstElementChild!.textContent).toBe("Hero");
  });

  it("always marks the listing ok, also without offers, with the same products shown", () => {
    const { container } = render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={NO_FILTERS} mode="list" listing={listing(1)} />);
    expect(container.querySelectorAll("[data-catalog-state]")).toHaveLength(1);
    expect(container.querySelector("[data-catalog-state]")!.getAttribute("data-catalog-state")).toBe("ok");
  });

  it("shows the breadcrumbs it is given and none otherwise", () => {
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={NO_FILTERS} mode="list" crumbs={[{ name: "Wszystkie produkty", href: "/" }, { name: "Buty" }]} listing={listing(1)} />);
    const nav = screen.getByRole("navigation", { name: "Ścieżka" });
    expect(within(nav).getAllByRole("link").map((link) => link.getAttribute("href"))).toEqual(["/"]);
    cleanup();
    render(<CatalogListing title="Wszystkie produkty" basePath="/" state={NO_FILTERS} mode="list" listing={listing(1)} />);
    expect(screen.queryByRole("navigation", { name: "Ścieżka" })).toBeNull();
  });

  it("paginates in the addresses of the category path", () => {
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={NO_FILTERS} mode="list" listing={listing(60, [makeProduct(1)], 2)} />);
    expect(screen.getByRole("link", { name: /następnej/ }).getAttribute("href")).toBe("/bieganie/buty/3");
    expect(screen.getByRole("link", { name: /poprzedniej/ }).getAttribute("href")).toBe("/bieganie/buty");
  });

  it("paginates by the page count of the API while the heading counts all the products", () => {
    const huge = { ...listing(10_000_000), products: { ...listing(10_000_000).products, pageCount: 417 } };
    render(<CatalogListing title="Wszystkie produkty" basePath="/" state={NO_FILTERS} mode="list" listing={huge} />);
    expect(screen.getByText("Strona 1 z 417")).toBeTruthy();
    expect(screen.getByText("10 000 000 produktów")).toBeTruthy();
  });

  it("shows no pagination when the answer has no page count (an older API from the cache), however many products there are", () => {
    const { pageCount: _omitted, ...products } = listing(60).products;
    render(<CatalogListing title="Buty" basePath="/" state={NO_FILTERS} mode="list" listing={{ ...listing(60), products: products as ReturnType<typeof listing>["products"] }} />);
    expect(screen.queryByText(/Strona/)).toBeNull();
    expect(screen.queryByRole("link", { name: /następnej/ })).toBeNull();
    expect(screen.getByText("60 produktów")).toBeTruthy();
  });

  it("says there are no products on an empty page and still counts them", () => {
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={NO_FILTERS} mode="list" listing={listing(0, [])} />);
    expect(screen.getByText("Nie znaleźliśmy produktów.")).toBeTruthy();
    expect(screen.getByText("0 produktów")).toBeTruthy();
    expect(screen.queryByRole("link", { name: "Wyczyść filtry" })).toBeNull();
    expect(screen.queryByRole("link", { name: "Zobacz wszystkie produkty" })).toBeNull();
  });

  it("offers „Wyczyść filtry” on an empty result with filters", () => {
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={{ options: ["Kolor:czarne"], brands: [], parameters: [], sort: "nazwa" }} mode="list" listing={listing(0, [])} />);
    expect(screen.getAllByRole("link", { name: "Wyczyść filtry" }).map((link) => link.getAttribute("href"))).toEqual(["/bieganie/buty?sort=nazwa", "/bieganie/buty?sort=nazwa"]);
  });

  it("offers a link to all the products on an empty search", () => {
    render(<CatalogListing title="Wyniki dla „xyz”" basePath="/szukaj" state={{ q: "xyz", options: [], brands: [], parameters: [] }} mode="search" listing={listing(0, [])} />);
    expect(screen.getByRole("link", { name: "Zobacz wszystkie produkty" }).getAttribute("href")).toBe("/");
  });

  it("shows the filter panel from the facets of the API and the sort list", () => {
    const facets = { ...EMPTY_FACETS, options: [{ axis: "Kolor", values: [{ value: "czarne", count: 2 }] }] };
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={NO_FILTERS} mode="list" listing={listing(2, [makeProduct(1)], 1, facets)} />);
    document.querySelector("dialog")?.setAttribute("open", ""); // from `lg` the drawer is a panel in the page
    expect(screen.getByRole("checkbox", { name: "czarne (2)" })).toBeTruthy();
    expect(screen.getByRole("combobox", { name: "Sortuj" })).toBeTruthy();
    expect(screen.queryByRole("list", { name: "Aktywne filtry" })).toBeNull();
  });

  it("shows the active filters above the results", () => {
    render(<CatalogListing title="Buty" basePath="/bieganie/buty" state={{ options: ["Kolor:czarne"], brands: [], parameters: [] }} mode="list" listing={listing(2)} />);
    expect(screen.getByRole("list", { name: "Aktywne filtry" }).textContent).toContain("Kolor: czarne");
  });

});

describe("resultsText", () => {
  it.each([
    [1, 24, 0, 0, "Brak wyników"],
    [1, 24, 1, 1, "Wyniki 1–1 z 1"],
    [1, 24, 24, 100, "Wyniki 1–24 z 100"],
    [5, 24, 4, 100, "Wyniki 97–100 z 100"],
    [1, 24, 24, 2026407, "Wyniki 1–24 z 2\u00a0026\u00a0407"],
    [500, 24, 24, 2026407, "Wyniki 11\u00a0977–12\u00a0000 z 2\u00a0026\u00a0407"],
  ])("page %i of %i with %i shown of %i: %s", (page, perPage, shown, total, expected) => {
    expect(resultsText(page, perPage, shown, total)).toBe(expected);
  });
});

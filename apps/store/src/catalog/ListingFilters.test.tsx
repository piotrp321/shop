// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const push = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({ useRouter: () => ({ push }) }));

import { EMPTY_FACETS } from "./fixtures";
import { FiltersButton, ListingFilters } from "./ListingFilters";
import { ListingProvider } from "./listing-context";
import type { ListingState, ProductFacets } from "./listing-query";

beforeEach(() => push.mockReset());
afterEach(cleanup);

const FACETS: ProductFacets = {
  categories: [
    { id: "00000000-0000-4000-8000-000000000001", name: "Buty", slug: "buty", path: "bieganie/buty", count: 7 },
    { id: "00000000-0000-4000-8000-000000000002", name: "Odzież", slug: "odziez", path: "bieganie/odziez", count: 3 },
  ],
  options: [
    { axis: "Kolor", values: [{ value: "czarne", count: 4 }, { value: "białe", count: 0 }] },
    { axis: "Rozmiar", values: [{ value: "42", count: 5 }] },
  ],
  brands: [{ value: "Puls", count: 5 }, { value: "Żółw", count: 2 }],
  parameters: [
    { name: "Materiał", values: [{ value: "bawełna", count: 3 }, { value: "len: 100%", count: 1 }] },
    { name: "Kraj: pochodzenia", values: [{ value: "PL", count: 1 }] },
  ],
  price: { min: 24900, max: 49900 },
  availableCount: 6,
  total: 7,
  reachable: 7,
};

function setup(state: Partial<ListingState> = {}, facets: ProductFacets = FACETS, over: { basePath?: string; mode?: "list" | "search" } = {}) {
  const full: ListingState = { options: [], brands: [], parameters: [], ...state };
  render(
    <ListingProvider basePath={over.basePath ?? "/bieganie"} state={full}>
      <ListingFilters mode={over.mode ?? "list"} facets={facets} total={24} />
    </ListingProvider>,
  );
  // From `lg` the drawer is a panel in the page: shown as an open dialog.
  document.querySelector("dialog")?.setAttribute("open", "");
}

const box = (name: string) => screen.getByRole("checkbox", { name }) as HTMLInputElement;
const priceFrom = () => screen.getByLabelText("Cena od") as HTMLInputElement;
const priceTo = () => screen.getByLabelText("Cena do") as HTMLInputElement;

describe("ListingFilters: the panel", () => {
  it("lists the subcategories with their counts as links to their pages, keeping the filters", () => {
    setup({ options: ["Kolor:czarne"], brands: [], parameters: [], sort: "cena-rosnaco", page: "2" });
    const nav = screen.getByRole("navigation", { name: "Kategorie" });
    const links = [
      ["Buty (7)", "/bieganie/buty?sort=cena-rosnaco&o=Kolor%3Aczarne"],
      ["Odzież (3)", "/bieganie/odziez?sort=cena-rosnaco&o=Kolor%3Aczarne"],
    ];
    expect(within(nav).getAllByRole("link")).toHaveLength(links.length);
    for (const [name, href] of links) expect(within(nav).getByRole("link", { name }).getAttribute("href")).toBe(href);
  });

  it("links the categories of a search to the same search with `kategoria`", () => {
    setup({ q: "kurtka", available: "1" }, FACETS, { basePath: "/szukaj/kurtka", mode: "search" });
    const links = within(screen.getByRole("navigation", { name: "Kategorie" })).getAllByRole("link");
    expect(links[0].getAttribute("href")).toBe("/szukaj/kurtka?dostepne=1&kategoria=bieganie%2Fbuty");
  });

  it("shows a group of checkboxes with the counts for every axis, the selected values checked, a value with 0 included", () => {
    setup({ options: ["Kolor:czarne"], brands: [], parameters: [] });
    expect(screen.getByRole("group", { name: "Kolor" })).toBeTruthy();
    expect(screen.getByRole("group", { name: "Rozmiar" })).toBeTruthy();
    expect(box("czarne (4)").checked).toBe(true);
    expect(box("białe (0)").checked).toBe(false);
    expect(box("42 (5)").checked).toBe(false);
    expect(box("czarne (4)").getAttribute("name")).toBe("o");
    expect(box("czarne (4)").getAttribute("value")).toBe("Kolor:czarne");
    expect(box("42 (5)").getAttribute("value")).toBe("Rozmiar:42");
  });

  it("shows the price fields with the values of the address, the range from the API as a hint and „Tylko dostępne” with its count", () => {
    setup({ priceFrom: "250", priceTo: "400", available: "1" });
    expect(priceFrom().value).toBe("250");
    expect(priceTo().value).toBe("400");
    expect(priceFrom().getAttribute("name")).toBe("cena-od");
    expect(priceTo().getAttribute("name")).toBe("cena-do");
    expect(screen.getByText(/249,00\s*zł/).textContent).toMatch(/499,00\s*zł/);
    expect(box("Tylko dostępne (6)").checked).toBe(true);
    expect(box("Tylko dostępne (6)").getAttribute("name")).toBe("dostepne");
    expect(box("Tylko dostępne (6)").getAttribute("value")).toBe("1");
  });

  it("leaves out the sections the API has nothing for", () => {
    setup({}, { ...EMPTY_FACETS });
    expect(screen.queryByRole("navigation", { name: "Kategorie" })).toBeNull();
    expect(screen.queryAllByRole("group").filter((group) => group.tagName === "FIELDSET")).toHaveLength(1); // the price fields stay: they work without hints
    expect(screen.queryByText(/zł$/)).toBeNull();
  });

  it("is a GET form to the listing address (the phrase is in the path) carrying the category of the search", () => {
    const html = renderToStaticMarkup(
      <ListingProvider basePath="/szukaj/kurtka%20zimowa" state={{ q: "kurtka zimowa", options: [], brands: [], parameters: [], category: "bieganie/buty" }}>
        <ListingFilters mode="search" facets={FACETS} total={24} />
      </ListingProvider>,
    );
    expect(html).toMatch(/<form[^>]*id="listing-filters"/);
    expect(html).toMatch(/<form[^>]*method="get"/);
    expect(html).toMatch(/<form[^>]*action="\/szukaj\/kurtka%20zimowa"/);
    expect(html).not.toContain('name="q"');
    expect(html).toContain('<input type="hidden" name="kategoria" value="bieganie/buty"/>');
  });

  it("has the „Pokaż wyniki” button for a browser without JavaScript, and no hidden phrase on a listing", () => {
    const html = renderToStaticMarkup(
      <ListingProvider basePath="/bieganie" state={{ options: [], brands: [], parameters: [] }}>
        <ListingFilters mode="list" facets={FACETS} total={24} />
      </ListingProvider>,
    );
    expect(html).toMatch(/<noscript>.*<button[^>]*type="submit"[^>]*>Pokaż wyniki<\/button>.*<\/noscript>/);
    expect(html).not.toContain('name="q"');
    expect(html).not.toContain('name="kategoria"');
  });
});

describe("ListingFilters: navigation", () => {
  it("navigates at once when a value is checked, keeping the rest and dropping the page", () => {
    setup({ options: ["Kolor:czarne"], brands: [], parameters: [], sort: "nazwa", page: "3" });
    fireEvent.click(box("42 (5)"));
    expect(push).toHaveBeenCalledExactlyOnceWith("/bieganie?sort=nazwa&o=Kolor%3Aczarne&o=Rozmiar%3A42");
  });

  it("navigates at once on „Tylko dostępne”, both ways", () => {
    setup({ page: "2" });
    fireEvent.click(box("Tylko dostępne (6)"));
    expect(push).toHaveBeenLastCalledWith("/bieganie?dostepne=1");
    cleanup();
    setup({ available: "1" });
    fireEvent.click(box("Tylko dostępne (6)"));
    expect(push).toHaveBeenLastCalledWith("/bieganie");
  });

  it("applies the price on Enter, in whole zloty as typed, from both fields, without submitting the form", () => {
    setup({ options: ["Kolor:czarne"], brands: [], parameters: [], page: "2" });
    fireEvent.change(priceFrom(), { target: { value: "100" } });
    fireEvent.change(priceTo(), { target: { value: " 250 " } });
    expect(push).not.toHaveBeenCalled(); // typing does not navigate
    const notPrevented = fireEvent.keyDown(priceTo(), { key: "Enter" });
    expect(notPrevented).toBe(false); // the default action (submitting the form) is cancelled
    expect(push).toHaveBeenCalledExactlyOnceWith("/bieganie?cena-od=100&cena-do=250&o=Kolor%3Aczarne");
  });

  it("applies the price when the form is submitted too (a submit button, an assistive technology)", () => {
    setup();
    fireEvent.change(priceFrom(), { target: { value: "100" } });
    expect(fireEvent.submit(priceFrom().form!)).toBe(false);
    expect(push).toHaveBeenCalledExactlyOnceWith("/bieganie?cena-od=100");
  });

  it("applies the price when a field loses focus", () => {
    setup();
    fireEvent.change(priceFrom(), { target: { value: "100" } });
    fireEvent.blur(priceFrom());
    expect(push).toHaveBeenCalledExactlyOnceWith("/bieganie?cena-od=100");
  });

  it("does not navigate when the focus moves from one price field to the other, nor when nothing changed", () => {
    setup({ priceFrom: "100" });
    fireEvent.blur(priceFrom());
    expect(push).not.toHaveBeenCalled();
    fireEvent.change(priceFrom(), { target: { value: "120" } });
    fireEvent.blur(priceFrom(), { relatedTarget: priceTo() });
    expect(push).not.toHaveBeenCalled();
    fireEvent.change(priceTo(), { target: { value: "300" } });
    fireEvent.blur(priceTo());
    expect(push).toHaveBeenCalledExactlyOnceWith("/bieganie?cena-od=120&cena-do=300");
  });

  it("removes a price that was cleared", () => {
    setup({ priceFrom: "100", priceTo: "200" });
    fireEvent.change(priceFrom(), { target: { value: "" } });
    fireEvent.blur(priceFrom());
    expect(push).toHaveBeenCalledExactlyOnceWith("/bieganie?cena-do=200");
  });

  it("sends a value that is not whole zloty as typed, for the API to reject", () => {
    setup();
    fireEvent.change(priceFrom(), { target: { value: "12,5" } });
    fireEvent.blur(priceFrom());
    expect(push).toHaveBeenCalledExactlyOnceWith("/bieganie?cena-od=12%2C5");
  });

  it("keeps the phrase and the category of a search in every address", () => {
    setup({ q: "kurtka", category: "bieganie" }, FACETS, { basePath: "/szukaj/kurtka", mode: "search" });
    fireEvent.click(box("42 (5)"));
    expect(push).toHaveBeenCalledExactlyOnceWith("/szukaj/kurtka?o=Rozmiar%3A42&kategoria=bieganie");
  });
});

describe("ListingFilters: narrow screens", () => {
  it("opens the drawer from „Filtry” of the toolbar, with the number of filters in force, and closes it from „Pokaż …”", () => {
    HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
      this.setAttribute("open", "");
    };
    HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
      this.removeAttribute("open");
    };
    render(
      <ListingProvider basePath="/bieganie" state={{ options: ["Kolor:czarne"], brands: [], parameters: [], available: "1" }}>
        <FiltersButton count={2} />
        <ListingFilters mode="list" facets={FACETS} total={24} />
      </ListingProvider>,
    );
    const button = screen.getByRole("button", { name: /^Filtry/ });
    expect(button.textContent).toBe("Filtry 2 aktywne");
    expect(button.getAttribute("aria-controls")).toBe("listing-filters-dialog");
    fireEvent.click(button);
    const dialog = screen.getByRole("dialog", { name: "Filtry" }) as HTMLDialogElement;
    expect(dialog.open).toBe(true);
    expect(screen.getByRole("link", { name: "Wyczyść wszystko" }).getAttribute("href")).toBe("/bieganie");
    fireEvent.click(screen.getByRole("button", { name: "Pokaż 24 produkty" }));
    expect(dialog.open).toBe(false);
  });
});

describe("ListingFilters: brands and parameters", () => {
  it("shows a group „Marka” with the brands and their counts and a group for every parameter, the chosen values checked", () => {
    setup({ brands: ["Puls"], parameters: ["Materiał:len: 100%"] });
    expect(screen.getByRole("group", { name: "Marka" })).toBeTruthy();
    expect(screen.getByRole("group", { name: "Materiał" })).toBeTruthy();
    expect(box("Puls (5)").checked).toBe(true);
    expect(box("Żółw (2)").checked).toBe(false);
    expect(box("bawełna (3)").checked).toBe(false);
    expect(box("len: 100% (1)").checked).toBe(true);
  });

  it("names the fields `marka` and `parametr`, so a form without JavaScript sends what the address takes", () => {
    setup();
    expect(box("Puls (5)").getAttribute("name")).toBe("marka");
    expect(box("Puls (5)").getAttribute("value")).toBe("Puls");
    expect(box("len: 100% (1)").getAttribute("name")).toBe("parametr");
    expect(box("len: 100% (1)").getAttribute("value")).toBe("Materiał:len: 100%");
  });

  it("puts the brands after the categories and before the axes of the variants", () => {
    setup();
    const heads = screen.getAllByText(/^(Kategorie|Marka|Kolor|Rozmiar|Materiał|Cena \(zł\))$/, { selector: "summary" }).map((head) => head.textContent);
    expect(heads).toEqual(["Kategorie", "Marka", "Kolor", "Rozmiar", "Materiał", "Cena (zł)"]);
  });

  it("does not offer a parameter whose name has a colon: the API would split its token on that colon", () => {
    setup();
    expect(screen.queryByRole("group", { name: "Kraj: pochodzenia" })).toBeNull();
    expect(screen.queryByRole("checkbox", { name: /PL/ })).toBeNull();
  });

  it.each([
    ["checks a brand", "Żółw (2)", "/bieganie?sort=nazwa&o=Kolor%3Aczarne&marka=Puls&marka=%C5%BB%C3%B3%C5%82w"],
    ["checks a parameter value", "len: 100% (1)", "/bieganie?sort=nazwa&o=Kolor%3Aczarne&marka=Puls&parametr=Materia%C5%82%3Alen%3A+100%25"],
    ["unchecks a brand", "Puls (5)", "/bieganie?sort=nazwa&o=Kolor%3Aczarne"],
  ])("navigates at once when the visitor %s, keeping the rest and dropping the page", (_name, label, href) => {
    setup({ options: ["Kolor:czarne"], brands: ["Puls"], parameters: [], sort: "nazwa", page: "2" });
    fireEvent.click(box(label));
    expect(push).toHaveBeenCalledExactlyOnceWith(href);
  });

  it("scrolls a long list inside its group (the filter-scroll of the template) and leaves a short one as it is", () => {
    const many = Array.from({ length: 12 }, (_, index) => ({ value: `Marka ${index}`, count: index }));
    setup({}, { ...FACETS, brands: many });
    expect(box("Marka 0 (0)").closest(".filter-scroll")).not.toBeNull();
    expect(box("czarne (4)").closest(".filter-scroll")).toBeNull();
  });

  it("shows a selected brand with a count of 0, which the API keeps in the list", () => {
    setup({ brands: ["Nieznana"] }, { ...FACETS, brands: [{ value: "Nieznana", count: 0 }] });
    expect(box("Nieznana (0)").checked).toBe(true);
  });

  // The limits of the API (20 brands; 50 values of 5 different names for parameters and options): past them the listing
  // would be a 400 „Nieprawidłowy filtr”, so the panel offers no more and says why.
  it("offers no 21st brand: the unchecked brands are disabled, the checked ones may still be unchecked", () => {
    const brands = Array.from({ length: 21 }, (_, index) => ({ value: `M${index}`, count: 1 }));
    setup({ brands: brands.slice(0, 20).map((brand) => brand.value) }, { ...FACETS, brands });
    expect(box("M20 (1)").disabled).toBe(true);
    expect(box("M0 (1)").disabled).toBe(false);
    expect(screen.getByText("Można wybrać najwyżej 20 marek.")).toBeTruthy();
  });

  it("offers no parameter of a 6th name but more values of the 5 chosen ones", () => {
    const parameters = Array.from({ length: 6 }, (_, index) => ({ name: `P${index}`, values: [{ value: "a", count: 1 }, { value: "b", count: 1 }] }));
    setup({ parameters: parameters.slice(0, 5).map((parameter) => `${parameter.name}:a`) }, { ...FACETS, parameters });
    const group = (name: string) => within(screen.getByRole("group", { name }));
    expect((group("P5").getByRole("checkbox", { name: "a (1)" }) as HTMLInputElement).disabled).toBe(true);
    expect((group("P0").getByRole("checkbox", { name: "b (1)" }) as HTMLInputElement).disabled).toBe(false);
    expect(group("P5").getByText("Można wybrać najwyżej 50 wartości z 5 różnych parametrów.")).toBeTruthy();
    expect(group("P0").queryByText(/Można wybrać/)).toBeNull();
  });

  it("offers no 51st option value, even of a chosen axis", () => {
    const values = Array.from({ length: 51 }, (_, index) => ({ value: `v${index}`, count: 1 }));
    setup({ options: values.slice(0, 50).map((value) => `Kolor:${value.value}`) }, { ...FACETS, options: [{ axis: "Kolor", values }] });
    expect(box("v50 (1)").disabled).toBe(true);
    expect(box("v0 (1)").disabled).toBe(false);
    expect(screen.getByText("Można wybrać najwyżej 50 opcji z 5 różnych cech.")).toBeTruthy();
  });
});

// @vitest-environment jsdom
import { cleanup, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it } from "vitest";
import { CatalogPagination, pageWindow } from "./Pagination";

afterEach(cleanup);

const hrefFor = (n: number) => (n > 1 ? `/?page=${n}` : "/");

describe("CatalogPagination", () => {
  it("renders nothing when everything fits on one page", () => {
    const { container } = render(<CatalogPagination page={1} pageCount={1} hrefFor={hrefFor} />);
    expect(container.innerHTML).toBe("");
  });

  it("links only forward on the first page", () => {
    render(<CatalogPagination page={1} pageCount={3} hrefFor={hrefFor} />);
    expect(screen.queryByRole("link", { name: /poprzedniej/ })).toBeNull();
    expect(screen.getByRole("link", { name: /następnej/ }).getAttribute("href")).toBe("/?page=2");
  });

  it("links both ways on a middle page", () => {
    render(<CatalogPagination page={2} pageCount={3} hrefFor={hrefFor} />);
    expect(screen.getByRole("link", { name: /poprzedniej/ }).getAttribute("href")).toBe("/");
    expect(screen.getByRole("link", { name: /następnej/ }).getAttribute("href")).toBe("/?page=3");
  });

  it("links only back on the last page", () => {
    render(<CatalogPagination page={3} pageCount={3} hrefFor={hrefFor} />);
    expect(screen.getByRole("link", { name: /poprzedniej/ }).getAttribute("href")).toBe("/?page=2");
    expect(screen.queryByRole("link", { name: /następnej/ })).toBeNull();
  });

  it("leads back to the last real page from a page past the end", () => {
    render(<CatalogPagination page={999} pageCount={3} hrefFor={hrefFor} />);
    expect(screen.getByRole("link", { name: /poprzedniej/ }).getAttribute("href")).toBe("/?page=3");
    expect(screen.queryByRole("link", { name: /następnej/ })).toBeNull();
  });

  it("renders nothing without a numeric page count (an older API answer from the cache), never „z undefined”", () => {
    for (const pageCount of [undefined, null, "417", Number.NaN]) {
      const { container } = render(<CatalogPagination page={1} pageCount={pageCount as unknown as number} hrefFor={hrefFor} />);
      expect(container.innerHTML).toBe("");
      cleanup();
    }
  });

  it("renders nothing for a page count of 0 or 1", () => {
    for (const pageCount of [0, 1]) {
      const { container } = render(<CatalogPagination page={1} pageCount={pageCount} hrefFor={hrefFor} />);
      expect(container.innerHTML).toBe("");
      cleanup();
    }
  });

  it("shows the current page and the page count", () => {
    render(<CatalogPagination page={2} pageCount={3} hrefFor={hrefFor} />);
    expect(screen.getByText("Strona 2 z 3")).toBeTruthy();
  });

  it("names the links so that the name contains the text they show (WCAG 2.5.3), and still says where they lead", () => {
    render(<CatalogPagination page={2} pageCount={3} hrefFor={hrefFor} />);
    for (const [name, visible] of [[/poprzedniej strony/i, "Poprzednia"], [/następnej strony/i, "Następna"]] as const) {
      const link = screen.getByRole("link", { name });
      expect(link.textContent!.trim()).toBe(visible);
      expect(link.getAttribute("aria-label")!.toLowerCase()).toContain(visible.toLowerCase());
    }
    // The E2E tests find the links by these words (a substring match, any case).
    expect(screen.getByRole("link", { name: /przejdź do następnej strony/i })).toBeTruthy();
    expect(screen.getByRole("link", { name: /przejdź do poprzedniej strony/i })).toBeTruthy();
  });

  it("links the numbers of the pages around the current one, the current one marked and not a second link elsewhere", () => {
    render(<CatalogPagination page={5} pageCount={9} hrefFor={hrefFor} />);
    const numbers = screen.getAllByRole("link", { name: /^Strona \d+$/ });
    expect(numbers.map((link) => link.textContent)).toEqual(["1", "4", "5", "6", "9"]);
    expect(screen.getByRole("link", { name: "Strona 5" }).getAttribute("aria-current")).toBe("page");
    expect(screen.getByRole("link", { name: "Strona 9" }).getAttribute("href")).toBe("/?page=9");
  });
});

describe("pageWindow", () => {
  it.each([
    [1, 2, [1, 2]],
    [1, 9, [1, 2, null, 9]],
    [3, 9, [1, 2, 3, 4, null, 9]],
    [5, 9, [1, null, 4, 5, 6, null, 9]],
    [9, 9, [1, null, 8, 9]],
    [4, 5, [1, 2, 3, 4, 5]],
    [10, 9, [1, null, 9]],
  ])("page %i of %i", (page, pageCount, expected) => {
    expect(pageWindow(page, pageCount)).toEqual(expected);
  });
});

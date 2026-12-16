// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { makeOffer, makeProduct } from "./fixtures";
import { SimilarProducts } from "./SimilarProducts";

const scrollBy = vi.fn();
beforeEach(() => {
  vi.stubGlobal("ResizeObserver", class { observe() {} disconnect() {} unobserve() {} });
  // jsdom has no layout: a rail of 3000 px in a view of 1000 px, and the scroll of an element.
  Object.defineProperty(HTMLElement.prototype, "scrollBy", { configurable: true, value: scrollBy });
  Object.defineProperty(HTMLElement.prototype, "clientWidth", { configurable: true, value: 1000 });
  Object.defineProperty(HTMLElement.prototype, "scrollWidth", { configurable: true, value: 3000 });
  scrollBy.mockReset();
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  for (const name of ["scrollBy", "clientWidth", "scrollWidth"]) delete (HTMLElement.prototype as unknown as Record<string, unknown>)[name];
});

const PRODUCTS = [makeProduct(2), makeProduct(3), makeProduct(4)];
const OFFERS = Object.fromEntries(PRODUCTS.map((product, index) => [product.id, makeOffer(index + 2)]));

describe("SimilarProducts", () => {
  it("renders nothing, not even the head, without similar products", () => {
    const { container } = render(<SimilarProducts products={[]} offers={{}} />);
    expect(container.innerHTML).toBe("");
  });

  it("is a labelled section „Podobne produkty” with a tile of the listing for every product, linking to the product page", () => {
    render(<SimilarProducts products={PRODUCTS} offers={OFFERS} />);
    const shelf = screen.getByRole("region", { name: "Podobne produkty" });
    expect(within(shelf).getByRole("heading", { level: 2, name: "Podobne produkty" })).toBeTruthy();
    const tiles = within(shelf).getAllByRole("listitem");
    expect(tiles).toHaveLength(3);
    expect(within(shelf).getAllByRole("heading", { level: 3 }).map((heading) => heading.textContent)).toEqual(["Produkt 2", "Produkt 3", "Produkt 4"]);
    expect(within(tiles[0]).getAllByRole("link")[0].getAttribute("href")).toBe("/p2-produkt-2");
  });

  it("has the two arrows of the rail, labelled, the one at the start of the rail greyed (aria-disabled) and the other not", () => {
    render(<SimilarProducts products={PRODUCTS} offers={OFFERS} />);
    expect(screen.getByRole("button", { name: "Poprzednie produkty" }).getAttribute("aria-disabled")).toBe("true");
    expect(screen.getByRole("button", { name: "Następne produkty" }).getAttribute("aria-disabled")).toBe("false");
  });

  it("scrolls the rail by what is in view on the arrow, smoothly, and without motion for a visitor who asked for less", () => {
    const matchMedia = vi.fn(() => ({ matches: false }));
    vi.stubGlobal("matchMedia", matchMedia);
    render(<SimilarProducts products={PRODUCTS} offers={OFFERS} />);
    fireEvent.click(screen.getByRole("button", { name: "Następne produkty" }));
    expect(scrollBy).toHaveBeenLastCalledWith({ left: 900, behavior: "smooth" });
    matchMedia.mockReturnValue({ matches: true });
    fireEvent.click(screen.getByRole("button", { name: "Następne produkty" }));
    expect(scrollBy).toHaveBeenLastCalledWith({ left: 900, behavior: "auto" });
    fireEvent.click(screen.getByRole("button", { name: "Poprzednie produkty" }));
    expect(scrollBy).toHaveBeenCalledTimes(2); // at the start: nothing to scroll back
  });
});

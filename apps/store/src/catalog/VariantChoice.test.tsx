// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { addCartItem } from "@/api/client";
import { makeDetails, makeOffer, makeVariant, variantId } from "./fixtures";
import { VariantChoice } from "./VariantChoice";

vi.mock("@/api/client", () => ({ addCartItem: vi.fn() }));

const cart = { id: "c", lines: [], totals: { subtotalGross: 0, discountGross: 0, gross: 0, currency: "PLN" as const, itemCount: 1 }, hasExcludedLines: false, discount: null, cartPromotion: null, freeDelivery: null, delivery: null };

beforeEach(() => {
  vi.mocked(addCartItem).mockReset();
  vi.mocked(addCartItem).mockResolvedValue({ status: "ok", data: cart });
});
afterEach(cleanup);

type Row = [color: string, size: string, purchasable: boolean];

function shoes(rows: Row[]) {
  const details = makeDetails(1, {
    variantAxes: ["Kolor", "Rozmiar"],
    variants: rows.map(([color, size], index) => ({ variantId: variantId(1, index + 1), label: `${color}, ${size}`, values: [color, size], sku: "", ean: "", gtin: "" })),
  });
  const offer = makeOffer(1, {
    variantAxes: ["Kolor", "Rozmiar"],
    fromGross: 30000,
    hasPriceRange: true,
    variants: rows.map(([color, size, purchasable], index) =>
      makeVariant(1, index + 1, {
        label: `${color}, ${size}`,
        purchasable,
        gross: 30000 + index * 2000,
        level: index % 2 === 0 ? "in_stock" : "low_stock",
      }),
    ),
  });
  return { details, offer };
}

function renderChoice(rows: Row[]) {
  const { details, offer } = shoes(rows);
  return render(
    <VariantChoice axes={details.variantAxes} detailsVariants={details.variants} offer={offer}>
      <p data-testid="price">od 300,00&nbsp;zł</p>
    </VariantChoice>,
  );
}

const value = (name: string) => screen.getByRole("button", { name }) as HTMLButtonElement;
const click = (name: string) => fireEvent.click(value(name));
const addButton = () => screen.getByRole("button", { name: "Do koszyka" }) as HTMLButtonElement;
const pressed = (name: string) => value(name).getAttribute("aria-pressed");

const FOUR: Row[] = [
  ["czarne", "42", true],
  ["czarne", "44", false],
  ["białe", "42", false],
  ["białe", "44", true],
];

describe("VariantChoice", () => {
  it("offers one group of values per axis, named after the axis, in the order of first appearance", () => {
    renderChoice([
      ["niebieskie", "42", true],
      ["czarne", "41", true],
      ["czarne", "42", true],
    ]);
    const groups = screen.getAllByRole("group");
    expect(groups.map((group) => group.getAttribute("aria-label") ?? group.querySelector("legend")?.textContent)).toEqual(["Kolor", "Rozmiar"]);
    expect(within(groups[0]).getAllByRole("button").map((button) => button.textContent)).toEqual(["niebieskie", "czarne"]);
    expect(within(groups[1]).getAllByRole("button").map((button) => button.textContent)).toEqual(["42", "41"]);
  });

  it("starts without a choice: the price of the product, a disabled button and the later axis waiting", () => {
    renderChoice(FOUR);
    expect(screen.getByTestId("price").textContent).toBe("od 300,00 zł");
    expect(screen.queryByTestId("availability")).toBeNull();
    expect(addButton().getAttribute("aria-disabled")).toBe("true");
    expect(pressed("czarne")).toBe("false");
    expect(value("42").getAttribute("aria-disabled")).toBe("true");
    expect(value("44").getAttribute("aria-disabled")).toBe("true");
  });

  it("says under the button what to choose, as its description, until a variant is chosen", () => {
    renderChoice(FOUR);
    const hint = screen.getByText("Wybierz kolor i rozmiar.");
    expect(addButton().getAttribute("aria-describedby")).toBe(hint.id);

    click("białe");
    click("44");
    expect(screen.queryByText("Wybierz kolor i rozmiar.")).toBeNull();
    expect(addButton().getAttribute("aria-describedby")).toBeNull();
  });

  it("disables a value of the first axis without a purchasable variant, with a note", () => {
    renderChoice([
      ["czarne", "42", true],
      ["zielone", "42", false],
    ]);
    expect(value("czarne").getAttribute("aria-disabled")).toBeNull();
    const green = screen.getByRole("button", { name: "zielone niedostępny" }) as HTMLButtonElement;
    expect(green.getAttribute("aria-disabled")).toBe("true");
  });

  it("computes the later axis against the choice of the earlier one", () => {
    renderChoice(FOUR);
    click("czarne");
    expect(value("42").getAttribute("aria-disabled")).toBeNull();
    expect((screen.getByRole("button", { name: "44 niedostępny" }) as HTMLButtonElement).getAttribute("aria-disabled")).toBe("true");
    click("białe");
    expect(value("44").getAttribute("aria-disabled")).toBeNull();
    expect((screen.getByRole("button", { name: "42 niedostępny" }) as HTMLButtonElement).getAttribute("aria-disabled")).toBe("true");
  });

  it("shows the price and the level of the chosen variant and enables the button", () => {
    renderChoice(FOUR);
    click("białe");
    click("44");
    // The fourth variant: 30000 + 3 * 2000, level low_stock (odd index).
    expect(screen.getByTestId("price").textContent).toBe("360,00 zł");
    expect(screen.getByTestId("availability").textContent).toBe("Ostatnie sztuki");
    expect(addButton().getAttribute("aria-disabled")).toBeNull();
  });

  it("goes back to the price of the product and a disabled button when a change clears the later choice", () => {
    renderChoice(FOUR);
    click("czarne");
    click("42");
    expect(screen.getByTestId("price").textContent).toBe("300,00 zł");
    click("białe");
    expect(pressed("białe")).toBe("true");
    // 42 is no longer purchasable with białe: cleared and disabled.
    expect(pressed("42 niedostępny")).toBe("false");
    expect(screen.getByTestId("price").textContent).toBe("od 300,00 zł");
    expect(screen.queryByTestId("availability")).toBeNull();
    expect(addButton().getAttribute("aria-disabled")).toBe("true");
  });

  it("adds one unit of the chosen variant", () => {
    renderChoice(FOUR);
    click("białe");
    click("44");
    fireEvent.click(addButton());
    expect(addCartItem).toHaveBeenCalledExactlyOnceWith(variantId(1, 4), 1);
  });

  it("adds nothing while the choice is not complete", () => {
    renderChoice(FOUR);
    click("czarne");
    fireEvent.click(addButton());
    expect(addCartItem).not.toHaveBeenCalled();
  });

  describe("a product with one variant", () => {
    it("shows the values as text, with no choice, and the button adds that variant", () => {
      const { details, offer } = shoes([["czarne", "42", true]]);
      render(
        <VariantChoice axes={details.variantAxes} detailsVariants={details.variants} offer={offer}>
          <p data-testid="price">300,00&nbsp;zł</p>
        </VariantChoice>,
      );
      expect(screen.getByText("Kolor: czarne")).toBeTruthy();
      expect(screen.getByText("Rozmiar: 42")).toBeTruthy();
      expect(screen.getAllByRole("button").map((button) => button.textContent)).toEqual(["Do koszyka"]);
      expect(screen.getByTestId("price").textContent).toBe("300,00 zł");
      expect(screen.getByTestId("availability").textContent).toBe("Dostępny");
      fireEvent.click(addButton());
      expect(addCartItem).toHaveBeenCalledExactlyOnceWith(variantId(1, 1), 1);
    });

    it("says nothing to choose when the only variant cannot be bought", () => {
      const { details, offer } = shoes([["czarne", "42", false]]);
      render(
        <VariantChoice axes={details.variantAxes} detailsVariants={details.variants} offer={offer}>
          <p data-testid="price">300,00&nbsp;zł</p>
        </VariantChoice>,
      );
      expect(screen.queryByText(/^Wybierz/)).toBeNull();
      expect(addButton().getAttribute("aria-describedby")).toBeNull();
    });

    it("shows no values for the default variant of a product without axes", () => {
      render(
        <VariantChoice axes={makeDetails(1).variantAxes} detailsVariants={makeDetails(1).variants} offer={makeOffer(1)}>
          <p data-testid="price">123,00&nbsp;zł</p>
        </VariantChoice>,
      );
      expect(screen.queryByRole("group")).toBeNull();
      expect(addButton().getAttribute("aria-disabled")).toBeNull();
      fireEvent.click(addButton());
      expect(addCartItem).toHaveBeenCalledExactlyOnceWith(variantId(1, 1), 1);
    });
  });
});

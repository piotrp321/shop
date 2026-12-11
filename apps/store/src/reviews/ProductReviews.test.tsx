// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { loadReviewsPage } from "@/api/client";
import { makeRatedReviews, makeReview } from "@/catalog/fixtures";
import { ProductReviews } from "./ProductReviews";

vi.mock("@/api/client", async (original) => ({
  ...(await original<object>()),
  loadReviewsPage: vi.fn(),
  loadOwnReview: vi.fn(() => new Promise(() => {})),
}));

const PRODUCT = "00000000-0000-4000-8000-000000000001";
const FIRST = { ...makeRatedReviews(), nextPage: 2 };

beforeEach(() => vi.mocked(loadReviewsPage).mockReset());
afterEach(cleanup);

const reviews = () => screen.getAllByTestId("review");
const more = () => screen.queryByRole("button", { name: "Pokaż więcej opinii" });

describe("ProductReviews", () => {
  it("shows the summary of the API: the average, the count and the share of each rating", () => {
    render(<ProductReviews productId={PRODUCT} reviews={FIRST} />);

    const summary = screen.getByTestId("rating-summary");
    expect(within(summary).getByText("4,5")).toBeTruthy();
    expect(within(summary).getByText("Ocena 4,5 na 5")).toBeTruthy();
    expect(summary.textContent).toContain("Na podstawie 2 opinii");
    const bars = within(screen.getByRole("list", { name: "Rozkład ocen" })).getAllByRole("listitem");
    expect(bars.map((bar) => bar.textContent)).toEqual(["5 ★gwiazdek:50%", "4 ★gwiazdki:50%", "3 ★gwiazdki:0%", "2 ★gwiazdki:0%", "1 ★gwiazdka:0%"]);
  });

  it("shows each review with the signature, „Potwierdzony zakup”, the day in Warsaw, the rating and the text", () => {
    render(<ProductReviews productId={PRODUCT} reviews={FIRST} />);

    const [first, second] = reviews();
    expect(within(first).getByText("Klient 1.")).toBeTruthy();
    expect(within(first).getByText("Potwierdzony zakup")).toBeTruthy();
    expect(within(first).getByText("12 października 2026")).toBeTruthy();
    expect(within(first).getByText("Ocena 5,0 na 5")).toBeTruthy();
    expect(within(first).getByText("Opinia 1")).toBeTruthy();
    expect(within(second).getByText("Ocena 4,0 na 5")).toBeTruthy();
    expect(second.querySelector("p.whitespace-pre-line")).toBeNull();
  });

  it("shows a text as text, with its lines and no markup", () => {
    const body = "<b>Dobre</b>\nDruga linia";
    render(<ProductReviews productId={PRODUCT} reviews={{ ...FIRST, items: [makeReview(1, { body })] }} />);

    const text = screen.getByText((_, element) => element?.tagName === "P" && element.textContent === body);
    expect(text.querySelector("b")).toBeNull();
  });

  it("says a product has no reviews yet, without a summary and a button", () => {
    render(<ProductReviews productId={PRODUCT} reviews={{ ...makeRatedReviews(), summary: { average: null, count: 0, stars: [] }, items: [], nextPage: null }} />);

    expect(screen.getByText("Ten produkt nie ma jeszcze opinii.")).toBeTruthy();
    expect(screen.queryByRole("list", { name: "Rozkład ocen" })).toBeNull();
    expect(more()).toBeNull();
  });

  it("adds the next page without the reviews already shown, moves the focus to the first added one and hides the button after the last page", async () => {
    vi.mocked(loadReviewsPage).mockResolvedValue({ status: "ok", data: { ...FIRST, items: [makeReview(2), makeReview(3), makeReview(4)], nextPage: null } });
    render(<ProductReviews productId={PRODUCT} reviews={FIRST} />);

    await act(async () => fireEvent.click(more()!));

    expect(loadReviewsPage).toHaveBeenCalledWith(PRODUCT, 2);
    expect(reviews().map((review) => review.querySelector("p")?.firstChild?.textContent)).toEqual(["Klient 1.", "Anna N.", "Klient 3.", "Klient 4."]);
    expect(document.activeElement).toBe(reviews()[2]);
    expect(more()).toBeNull();
  });

  it("sends one request for a double click", async () => {
    let resolve: (value: Awaited<ReturnType<typeof loadReviewsPage>>) => void = () => {};
    vi.mocked(loadReviewsPage).mockReturnValue(new Promise((done) => (resolve = done)));
    render(<ProductReviews productId={PRODUCT} reviews={FIRST} />);

    const button = more()!;
    fireEvent.click(button);
    expect(button.getAttribute("aria-disabled")).toBe("true");
    fireEvent.click(button);
    await act(async () => resolve({ status: "failed" }));

    expect(loadReviewsPage).toHaveBeenCalledTimes(1);
  });

  it("says that the next page failed and keeps the button for another try", async () => {
    vi.mocked(loadReviewsPage).mockResolvedValue({ status: "failed" });
    render(<ProductReviews productId={PRODUCT} reviews={FIRST} />);

    await act(async () => fireEvent.click(more()!));

    expect(screen.getByRole("alert").textContent).toBe("Nie udało się wczytać kolejnych opinii. Spróbuj ponownie.");
    expect(reviews()).toHaveLength(2);
    expect(more()).not.toBeNull();
  });
});

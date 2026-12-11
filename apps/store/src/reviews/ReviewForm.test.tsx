// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { loadOwnReview, type OwnReview, saveOwnReview } from "@/api/client";
import { ReviewForm } from "./ReviewForm";

vi.mock("@/api/client", async (original) => ({ ...(await original<object>()), loadOwnReview: vi.fn(), saveOwnReview: vi.fn() }));

const PRODUCT = "00000000-0000-4000-8000-000000000001";
const PENDING: OwnReview = { rating: 4, body: "Wygodne.", status: "pending", submittedAt: "2026-12-11T10:00:00+00:00" };

beforeEach(() => {
  vi.mocked(loadOwnReview).mockReset();
  vi.mocked(saveOwnReview).mockReset();
});
afterEach(cleanup);

async function renderWith(state: Awaited<ReturnType<typeof loadOwnReview>>) {
  vi.mocked(loadOwnReview).mockResolvedValue(state);
  await act(async () => render(<ReviewForm productId={PRODUCT} />));
}

const star = (name: string) => screen.getByRole("radio", { name }) as HTMLInputElement;
const text = () => screen.getByLabelText("Treść (opcjonalnie)") as HTMLTextAreaElement;
const submit = () => screen.getByRole("button", { name: /Wystaw opinię|Zapisz zmiany/ });

describe("ReviewForm", () => {
  it("invites a guest to log in and come back to the reviews of the product", async () => {
    window.history.replaceState(null, "", "/p1-namiot");
    await renderWith({ status: "unauthorized" });

    expect(screen.getByRole("link", { name: "Zaloguj się" }).getAttribute("href")).toBe(`/auth/login?returnTo=${encodeURIComponent("/p1-namiot#opinie")}`);
    expect(screen.queryByRole("radiogroup")).toBeNull();
  });

  it("tells a customer without a delivered product who may review it, without a form", async () => {
    await renderWith({ status: "ok", data: { eligible: false, review: null } });

    expect(screen.getByText("Opinię wystawia klient, który kupił ten produkt i go otrzymał.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Wystaw opinię" })).toBeNull();
  });

  it("shows the review of the customer with its status, ready to be changed", async () => {
    await renderWith({ status: "ok", data: { eligible: true, review: { ...PENDING, status: "rejected" } } });

    expect(screen.getByTestId("own-review-status").textContent).toBe("Odrzucona");
    expect(star("4 gwiazdki").checked).toBe(true);
    expect(text().value).toBe("Wygodne.");
    expect(screen.getByText("8 / 2000 znaków")).toBeTruthy();
    expect(submit().textContent).toBe("Zapisz zmiany");
  });

  it("sends the rating and the text, shows the new status and moves the focus to the thanks", async () => {
    await renderWith({ status: "ok", data: { eligible: true, review: null } });
    vi.mocked(saveOwnReview).mockResolvedValue({ status: "ok", data: PENDING });

    fireEvent.click(star("4 gwiazdki"));
    fireEvent.change(text(), { target: { value: "Wygodne." } });
    await act(async () => fireEvent.click(submit()));

    expect(saveOwnReview).toHaveBeenCalledWith(PRODUCT, { rating: 4, body: "Wygodne." });
    expect(screen.getByTestId("own-review-status").textContent).toBe("Oczekuje na moderację");
    expect(document.activeElement).toBe(screen.getByRole("status"));
    expect(screen.getByRole("status").textContent).toBe("Dziękujemy! Opinia pojawi się w sklepie po moderacji.");
  });

  it("locks the fields while the save runs and sends one request for a double submit", async () => {
    await renderWith({ status: "ok", data: { eligible: true, review: PENDING } });
    let resolve: (value: Awaited<ReturnType<typeof saveOwnReview>>) => void = () => {};
    vi.mocked(saveOwnReview).mockReturnValue(new Promise((done) => (resolve = done)));

    fireEvent.click(submit());
    fireEvent.click(submit());

    expect(submit().getAttribute("aria-disabled")).toBe("true");
    expect(text().readOnly).toBe(true);
    expect(star("5 gwiazdek").getAttribute("aria-disabled")).toBe("true");
    fireEvent.click(star("5 gwiazdek"));
    expect(star("4 gwiazdki").checked).toBe(true);
    await act(async () => resolve({ status: "failed" }));
    expect(saveOwnReview).toHaveBeenCalledTimes(1);
    expect(text().readOnly).toBe(false);
  });

  it("shows the violations of the API at their fields and moves the focus to the first", async () => {
    await renderWith({ status: "ok", data: { eligible: true, review: null } });
    vi.mocked(saveOwnReview).mockResolvedValue({
      status: "invalid",
      detail: "x",
      violations: [
        { propertyPath: "body", title: "Treść może mieć najwyżej 2000 znaków." },
        { propertyPath: "rating", title: "Wybierz ocenę." },
      ],
    });

    await act(async () => fireEvent.click(submit()));

    expect(screen.getByText("Wybierz ocenę.")).toBeTruthy();
    expect(screen.getByText("Treść może mieć najwyżej 2000 znaków.")).toBeTruthy();
    expect(text().getAttribute("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(star("1 gwiazdka"));
  });

  it.each([
    ["a refusal of the API", { status: "refused", detail: "Opinię wystawia klient po dostarczeniu produktu." }, "Opinię wystawia klient po dostarczeniu produktu."],
    ["the limit of writes", { status: "rate_limited", detail: "Za dużo zapisów opinii." }, "Za dużo zapisów opinii."],
    ["a failure", { status: "failed" }, "Nie udało się zapisać opinii. Spróbuj ponownie."],
  ] as const)("says %s in an alert with the focus", async (_name, result, message) => {
    await renderWith({ status: "ok", data: { eligible: true, review: PENDING } });
    vi.mocked(saveOwnReview).mockResolvedValue(result);

    await act(async () => fireEvent.click(submit()));

    expect(screen.getByRole("alert").textContent).toBe(message);
    expect(document.activeElement).toBe(screen.getByRole("alert"));
  });

  it("offers another try after a failed read", async () => {
    await renderWith({ status: "failed" });
    vi.mocked(loadOwnReview).mockResolvedValue({ status: "ok", data: { eligible: false, review: null } });

    await act(async () => fireEvent.click(screen.getByRole("button", { name: "Spróbuj ponownie" })));

    expect(loadOwnReview).toHaveBeenCalledTimes(2);
    expect(screen.getByText("Opinię wystawia klient, który kupił ten produkt i go otrzymał.")).toBeTruthy();
  });
});

// @vitest-environment jsdom
import { act, cleanup, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { loadAccountWishlist } from "@/api/client";
import { resetWishlistForTests, startWishlist, toggleWishlist } from "./wishlist-store";
import { WishlistLive } from "./WishlistLive";

vi.mock("@/api/client", () => ({
  loadAccountWishlist: vi.fn(),
  addToAccountWishlist: vi.fn(),
  removeFromAccountWishlist: vi.fn(),
  mergeAccountWishlist: vi.fn(),
}));

const A = "00000000-0000-4000-8000-00000000000a";

beforeEach(() => {
  vi.resetAllMocks();
  window.localStorage.clear();
  resetWishlistForTests();
});

afterEach(cleanup);

describe("WishlistLive", () => {
  it("announces a change and shows nothing", () => {
    startWishlist(null);
    render(<WishlistLive />);
    act(() => toggleWishlist(A, "Czajnik"));
    expect(screen.getByRole("status").textContent).toContain("Dodano do ulubionych: Czajnik");
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("shows a refusal to everybody", () => {
    window.localStorage.setItem("shop.wishlist", JSON.stringify(Array.from({ length: 500 }, (_, index) => `00000000-0000-4000-8000-${String(index).padStart(12, "0")}`)));
    startWishlist(null);
    render(<WishlistLive />);
    act(() => toggleWishlist(A, "Czajnik"));
    expect(screen.getByRole("alert").textContent).toContain("Możesz mieć najwyżej 500 ulubionych produktów");
  });

  it("keeps an unread list on the screen with a button that tries again", async () => {
    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "failed" });
    startWishlist({ name: "Jan", email: "jan@example.com", buyer: "x" });
    render(<WishlistLive />);
    await act(() => new Promise<void>((resolve) => setTimeout(resolve, 0)));
    expect(screen.getByRole("alert").textContent).toContain("Nie udało się wczytać ulubionych produktów");

    vi.mocked(loadAccountWishlist).mockResolvedValue({ status: "ok", productIds: [A] });
    await act(async () => screen.getByRole("button", { name: "Spróbuj ponownie" }).click());
    await act(() => new Promise<void>((resolve) => setTimeout(resolve, 0)));
    expect(screen.queryByRole("alert")).toBeNull();
  });
});

// @vitest-environment jsdom
import { act, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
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
  window.localStorage.clear();
  resetWishlistForTests();
});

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
});

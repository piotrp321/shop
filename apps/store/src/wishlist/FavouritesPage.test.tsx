// @vitest-environment jsdom
import { cleanup, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { loadWishlistProducts } from "@/api/client";
import { FavouritesPage } from "./FavouritesPage";
import { resetWishlistForTests, startWishlist } from "./wishlist-store";

vi.mock("@/api/client", () => ({ loadWishlistProducts: vi.fn() }));
vi.mock("@/catalog/ProductTile", () => ({ ProductTile: ({ product }: { product: { name: string } }) => <p>{product.name}</p> }));

afterEach(cleanup);

const A = "00000000-0000-4000-8000-00000000000a";

beforeEach(() => {
  window.localStorage.clear();
  resetWishlistForTests();
  vi.resetAllMocks();
});

describe("FavouritesPage", () => {
  it("says so when there is nothing saved and asks nothing of the API", async () => {
    startWishlist(null);
    render(<FavouritesPage />);
    expect(await screen.findByTestId("wishlist-empty")).toBeTruthy();
    expect(loadWishlistProducts).not.toHaveBeenCalled();
  });

  it("shows the tiles of the saved products", async () => {
    window.localStorage.setItem("shop.wishlist", JSON.stringify([A]));
    vi.mocked(loadWishlistProducts).mockResolvedValue({ status: "ok", items: [{ product: { id: A, name: "Czajnik" }, offer: {} } as never] });
    startWishlist(null);
    render(<FavouritesPage />);
    expect(await screen.findByText("Czajnik")).toBeTruthy();
    expect(loadWishlistProducts).toHaveBeenCalledWith([A]);
  });

  it("offers a retry when the read fails", async () => {
    window.localStorage.setItem("shop.wishlist", JSON.stringify([A]));
    vi.mocked(loadWishlistProducts).mockResolvedValue({ status: "failed" });
    startWishlist(null);
    render(<FavouritesPage />);
    expect((await screen.findByRole("alert")).textContent).toContain("Nie udało się");
  });
});

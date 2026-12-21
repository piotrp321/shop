import { beforeEach, describe, expect, it, vi } from "vitest";

const loadCategoryTreeForRequest = vi.fn();
vi.mock("@/catalog/category-tree", () => ({ loadCategoryTreeForRequest }));
vi.mock("@/cart/CartPage", () => ({ CartPage: () => null }));

const { default: Cart, metadata } = await import("./page");

beforeEach(() => {
  loadCategoryTreeForRequest.mockReset();
});

describe("the cart page", () => {
  it("is kept out of search engines", () => {
    expect(metadata.robots).toEqual({ index: false, follow: false });
  });

  it("has its own title", () => {
    expect(metadata.title).toBe("Koszyk | Worf");
  });

  it("is rendered once the category tree is read", async () => {
    loadCategoryTreeForRequest.mockResolvedValue([]);

    await expect(Cart()).resolves.toBeTruthy();
    expect(loadCategoryTreeForRequest).toHaveBeenCalledTimes(1);
  });

  it("fails when the category tree cannot be read, so Varnish keeps no shell without the menu", async () => {
    loadCategoryTreeForRequest.mockRejectedValue(new Error("GET /api/v1/categories failed with status 503."));

    await expect(Cart()).rejects.toThrow("503");
  });
});

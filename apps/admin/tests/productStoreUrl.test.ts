import { describe, expect, it } from "vitest";
import { productStoreUrl } from "@/products/storeUrl";

describe("productStoreUrl", () => {
  it("joins the store, the public number and the slug of the API: /p{publicId}-{slug}", () => {
    expect(productStoreUrl("http://store.test", { publicId: 123456, slug: "samsung-galaxy-s25" })).toBe("http://store.test/p123456-samsung-galaxy-s25");
  });

  it("encodes a slug so that it stays one path segment", () => {
    expect(productStoreUrl("http://store.test", { publicId: 7, slug: "a/b?c" })).toBe("http://store.test/p7-a%2Fb%3Fc");
  });
});

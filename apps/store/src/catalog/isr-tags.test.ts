import { describe, expect, it } from "vitest";
import { CATALOG_TAG, nextCacheTagOf } from "./isr-tags";

describe("the tags of the Next.js cache", () => {
  it("are the names of the API, so a change of a product revalidates the entries of that product only", () => {
    expect(CATALOG_TAG).toBe("catalog");
    expect(nextCacheTagOf("catalog")).toBe("catalog");
    expect(nextCacheTagOf("product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60")).toBe("product-0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60");
    expect(nextCacheTagOf("product-slug-kurtka-puchowa-2")).toBe("product-slug-kurtka-puchowa-2");
  });
});

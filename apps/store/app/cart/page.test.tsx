import { describe, expect, it } from "vitest";
import { metadata, revalidate } from "./page";

describe("the cart page", () => {
  it("is kept out of search engines", () => {
    expect(metadata.robots).toEqual({ index: false, follow: false });
  });

  it("has its own title", () => {
    expect(metadata.title).toBe("Koszyk");
  });

  // store-checkout serves /cart and gets no revalidation from the API (docs/features/overload-protection/spec.md, R6):
  // only the age of the page brings the menu into the HTML prerendered without it.
  it("is regenerated in the background a minute after its last render, so store-checkout gets the menu soon after a start", () => {
    expect(revalidate).toBe(60);
  });
});

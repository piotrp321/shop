import { describe, expect, it } from "vitest";
import { problemDetail, problemType, violationsOf } from "@/api/problem";

describe("problem details readers", () => {
  it("read the detail only when it is a non-empty string", () => {
    expect(problemDetail({ detail: "Za dużo." })).toBe("Za dużo.");
    expect(problemDetail({ detail: "" })).toBeNull();
    expect(problemDetail({ detail: 5 })).toBeNull();
    expect(problemDetail(null)).toBeNull();
    expect(problemDetail("text")).toBeNull();
  });

  it("strip the prefix of the shop's problem types and keep any other type", () => {
    expect(problemType({ type: "tag:piotrp321.github.io,2026:shop/problems/product-modified" })).toBe("product-modified");
    expect(problemType({ type: "about:blank" })).toBe("about:blank");
    expect(problemType({ type: "" })).toBeNull();
    expect(problemType({})).toBeNull();
  });

  it("keep violations with a title and give a violation without a path the path of no field", () => {
    const body = {
      violations: [
        { propertyPath: "name", title: "Za długa." },
        { propertyPath: "slug", title: "" },
        { propertyPath: "slug" },
        { title: "Ogólny błąd." },
        null,
        "text",
      ],
    };
    expect(violationsOf(body)).toEqual([
      { propertyPath: "name", title: "Za długa." },
      { propertyPath: "", title: "Ogólny błąd." },
    ]);
    expect(violationsOf({ violations: "x" })).toEqual([]);
    expect(violationsOf(undefined)).toEqual([]);
  });
});

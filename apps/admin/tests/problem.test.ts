import { describe, expect, it } from "vitest";
import { fieldMessages, problemDetail, problemType, splitViolations, violationsOf } from "@/api/problem";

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

  it("split violations into those of a field and a message of the rest, the detail or the fallback", () => {
    const isField = (path: string) => path === "name";
    const body = {
      detail: "Szczegóły.",
      violations: [
        { propertyPath: "name", title: "Za długa." },
        { propertyPath: "", title: "Ogólny błąd." },
        { propertyPath: "name", title: "Zajęta." },
        { propertyPath: "other", title: "Inny." },
      ],
    };
    expect(splitViolations(body, isField, "Odrzucono.")).toEqual({
      fields: [
        { propertyPath: "name", title: "Za długa." },
        { propertyPath: "name", title: "Zajęta." },
      ],
      message: "Ogólny błąd. Inny.",
    });
    expect(splitViolations({ violations: [{ propertyPath: "name", title: "Za długa." }] }, isField, "Odrzucono.").message).toBeNull();
    expect(splitViolations({ detail: "Za dużo." }, isField, "Odrzucono.")).toEqual({ fields: [], message: "Za dużo." });
    expect(splitViolations({}, isField, "Odrzucono.")).toEqual({ fields: [], message: "Odrzucono." });
  });

  it("join the titles of the violations per path", () => {
    expect(
      fieldMessages([
        { propertyPath: "name", title: "Za długa." },
        { propertyPath: "slug", title: "Zajęty." },
        { propertyPath: "name", title: "Zajęta." },
      ]),
    ).toEqual({ name: "Za długa. Zajęta.", slug: "Zajęty." });
  });
});

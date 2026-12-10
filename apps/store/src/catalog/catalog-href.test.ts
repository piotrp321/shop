import { describe, expect, it } from "vitest";
import { catalogHref, categoryHref, parseCatalogPath, productHref, searchHref, withQuery } from "./catalog-href";
import { parseSearchPath } from "./search-path";

describe("addresses", () => {
  it("put the page in the path and leave the first one out", () => {
    expect(catalogHref()).toBe("/");
    expect(catalogHref({ page: 1 })).toBe("/");
    expect(catalogHref({ page: 3 })).toBe("/3");
    expect(categoryHref("bieganie/buty")).toBe("/bieganie/buty");
    expect(categoryHref("bieganie/buty", 2)).toBe("/bieganie/buty/2");
  });

  it("encode the phrase of a search as one segment", () => {
    expect(searchHref("buty do biegania")).toBe("/szukaj/buty%20do%20biegania");
    expect(searchHref(".")).toBe("/szukaj");
    expect(searchHref("..", 2)).toBe("/szukaj");
    expect(searchHref("...")).toBe("/szukaj/...");
    expect(searchHref("żółć/50% + ?#", 2)).toBe("/szukaj/%C5%BC%C3%B3%C5%82%C4%87%2F50%25%20%2B%20%3F%23/2");
    expect(searchHref("")).toBe("/szukaj");
  });

  it("give a product its public id and slug", () => {
    expect(productHref({ publicId: 9007199254740991, slug: "buty-x" })).toBe("/p9007199254740991-buty-x");
  });

  it("keep every parameter of the query on a redirect", () => {
    expect(withQuery("/a", { o: ["x", "y"], sort: "cena-rosnaco", skip: undefined })).toBe("/a?o=x&o=y&sort=cena-rosnaco");
    expect(withQuery("/a", {})).toBe("/a");
  });
});

describe("parseCatalogPath", () => {
  it.each([
    [["p12-buty-x"], { kind: "product", publicId: "12", slug: "buty-x" }],
    [["p12"], { kind: "product", publicId: "12", slug: undefined }],
    [["p12-Inny-Slug"], { kind: "product", publicId: "12", slug: "Inny-Slug" }],
    [["2"], { kind: "listing", slugs: [], page: 2 }],
    [["bieganie", "buty"], { kind: "listing", slugs: ["bieganie", "buty"], page: undefined }],
    [["bieganie", "buty", "3"], { kind: "listing", slugs: ["bieganie", "buty"], page: 3 }],
    [["a", "b", "c", "d", "2"], { kind: "listing", slugs: ["a", "b", "c", "d"], page: 2 }],
    [["1"], { kind: "first-page", path: "/" }],
    [["bieganie", "1"], { kind: "first-page", path: "/bieganie" }],
  ])("reads %j", (segments, expected) => {
    expect(parseCatalogPath(segments)).toEqual(expected);
  });

  it.each([[["0"]], [["1234567890"]], [["bieganie", "02"]], [["Bieganie"]], [["a b"]], [["a", "b", "c", "d", "e"]]])("does not know %j", (segments) => {
    expect(parseCatalogPath(segments)).toEqual({ kind: "not-found" });
  });

  it("leaves what is no product address to the category tree", () => {
    expect(parseCatalogPath(["p0-x"])).toEqual({ kind: "listing", slugs: ["p0-x"], page: undefined });
    expect(parseCatalogPath(["bieganie", "p12-x"])).toEqual({ kind: "listing", slugs: ["bieganie", "p12-x"], page: undefined });
  });
});

describe("parseSearchPath", () => {
  it("decodes the phrase and reads the page", () => {
    expect(parseSearchPath("buty%20do%20biegania")).toEqual({ kind: "search", phrase: "buty do biegania", page: undefined });
    expect(parseSearchPath("%C5%BC%C3%B3%C5%82%C4%87%2F50%25", ["2"])).toEqual({ kind: "search", phrase: "żółć/50%", page: 2 });
  });

  it("redirects a phrase that is not normalised and the first page with its number", () => {
    expect(parseSearchPath("%20buty%20")).toEqual({ kind: "redirect", phrase: "buty", page: undefined });
    expect(parseSearchPath("buty", ["1"])).toEqual({ kind: "redirect", phrase: "buty", page: undefined });
    expect(parseSearchPath("a".repeat(101), ["2"])).toEqual({ kind: "redirect", phrase: "a".repeat(100), page: 2 });
  });

  it("does not know a segment that does not decode, a bad page or more segments", () => {
    expect(parseSearchPath("%E0%A4%A")).toEqual({ kind: "not-found" });
    expect(parseSearchPath("buty", ["02"])).toEqual({ kind: "not-found" });
    expect(parseSearchPath("buty", ["2", "3"])).toEqual({ kind: "not-found" });
  });
});

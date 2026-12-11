import { renderToStaticMarkup } from "react-dom/server";
import { beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/catalog/category-tree", () => ({ loadCategoryTreeForRequest: vi.fn() }));

import { loadCategoryTreeForRequest as loadTree } from "@/catalog/category-tree";
import { TREE } from "@/catalog/fixtures";
import SearchForm, { metadata } from "./page";

type Query = Record<string, string | string[]>;
const props = (query: Query = {}) => ({ searchParams: Promise.resolve(query) }) as unknown as Parameters<typeof SearchForm>[0];
const digestOf = async (query: Query) => ((await SearchForm(props(query)).catch((error: unknown) => error)) as { digest?: string }).digest;

beforeEach(() => {
  vi.mocked(loadTree).mockReset().mockResolvedValue(TREE);
});

describe("the target of the search form without JavaScript (/szukaj?q=)", () => {
  it("redirects temporarily (307) to the address of the normalised phrase", async () => {
    expect(await digestOf({ q: "  kurtka zimowa/x " })).toBe("NEXT_REDIRECT;replace;/szukaj/kurtka%20zimowa%2Fx;307;");
    expect(await digestOf({ q: ["kurtka", "plecak"] })).toBe("NEXT_REDIRECT;replace;/szukaj/kurtka;307;");
  });

  it("drops the other parameters of the query", async () => {
    expect(await digestOf({ q: "kurtka", sort: "nazwa", page: "2" })).toBe("NEXT_REDIRECT;replace;/szukaj/kurtka;307;");
  });

  it.each<Query>([{}, { q: "" }, { q: "   " }])("says to type 2 characters, without a redirect, for %j", async (query) => {
    expect(renderToStaticMarkup(await SearchForm(props(query)))).toContain("Wpisz co najmniej 2 znaki.");
  });

  it("is noindex, follow, with the title Wyszukiwanie and no canonical address", () => {
    expect(metadata).toMatchObject({ title: "Wyszukiwanie | Worf", robots: { index: false, follow: true } });
    expect(metadata).not.toHaveProperty("alternates");
  });

  it("fails (the error page) when the category tree cannot be read, so Varnish keeps no page without the menu", async () => {
    vi.mocked(loadTree).mockRejectedValue(new Error("GET /api/v1/categories failed with status 503."));
    await expect(SearchForm(props())).rejects.toThrow(/503/);
  });
});

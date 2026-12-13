import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/catalog/load-catalog", () => ({ readSearchSuggestions: vi.fn() }));

import { readSearchSuggestions } from "@/catalog/load-catalog";
import { GET } from "./route";

const get = (query: string) => GET(new NextRequest(`http://store.test/api/search-suggestions${query}`));
const ANSWER = { products: [], categories: [{ id: "c", name: "Buty", slug: "buty", path: "bieganie/buty" }] };

beforeEach(() => {
  vi.mocked(readSearchSuggestions).mockReset().mockResolvedValue(ANSWER);
  vi.spyOn(console, "error").mockImplementation(() => {});
});

describe("GET /api/search-suggestions", () => {
  it("passes the suggestions of the API on, for the trimmed phrase, cacheable for a minute", async () => {
    const response = await get("?q=%20%20%C5%BC%C3%B3%C5%82w%20%20buty%20");
    expect(response.status).toBe(200);
    expect(await response.json()).toEqual(ANSWER);
    expect(readSearchSuggestions).toHaveBeenCalledExactlyOnceWith("żółw  buty");
    expect(response.headers.get("Cache-Control")).toBe("public, max-age=60");
  });

  it.each(["", "?q=", "?q=b", "?q=%20b%20"])("answers an empty list for a phrase that is too short (%j) without asking the API", async (query) => {
    const response = await get(query);
    expect(await response.json()).toEqual({ products: [], categories: [] });
    expect(readSearchSuggestions).not.toHaveBeenCalled();
  });

  it("answers an empty list for a phrase the API refuses", async () => {
    vi.mocked(readSearchSuggestions).mockResolvedValue(null);
    const response = await get("?q=buty");
    expect(response.status).toBe(200);
    expect(await response.json()).toEqual({ products: [], categories: [] });
  });

  it("answers 503 with a Polish detail, never cached, when the read fails", async () => {
    vi.mocked(readSearchSuggestions).mockRejectedValue(new Error("boom"));
    const response = await get("?q=buty");
    expect(response.status).toBe(503);
    expect(await response.json()).toEqual({ detail: "Nie udało się wczytać podpowiedzi." });
    expect(response.headers.get("Cache-Control")).toBe("private, no-store");
  });
});

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { TREE } from "@/catalog/fixtures";
import { menuTree } from "@/catalog/menu";
import { GET } from "./route";

beforeEach(() => {
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

describe("GET /api/menu", () => {
  it("answers the menu tree (levels 1 to 3) with a short public cache", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => Response.json(TREE)));
    const response = await GET();
    expect(response.status).toBe(200);
    expect(response.headers.get("Cache-Control")).toBe("public, max-age=60");
    expect(await response.json()).toEqual(menuTree(TREE));
  });

  it("answers 503 without caching and logs the reason when the tree cannot be read", async () => {
    const log = vi.spyOn(console, "error").mockImplementation(() => {});
    vi.stubGlobal("fetch", vi.fn(async () => new Response("{}", { status: 502 })));
    const response = await GET();
    expect(response.status).toBe(503);
    expect(response.headers.get("Cache-Control")).toBe("private, no-store");
    expect(await response.json()).toEqual({ detail: "Nie udało się wczytać kategorii." });
    expect(log).toHaveBeenCalledWith(expect.stringContaining("502"));
  });

  it("answers 503 when API_CATALOG_URL is missing", async () => {
    vi.spyOn(console, "error").mockImplementation(() => {});
    vi.stubEnv("API_CATALOG_URL", "");
    expect((await GET()).status).toBe(503);
  });
});

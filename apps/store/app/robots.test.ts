import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import robots from "./robots";

beforeEach(() => vi.stubEnv("STORE_URL", "http://store.test"));
afterEach(() => vi.unstubAllEnvs());

describe("robots.txt", () => {
  it("has the rules of the shop and the sitemap index from STORE_URL", () => {
    expect(robots()).toEqual({
      rules: { userAgent: "*", disallow: ["/cart", "/checkout", "/konto", "/auth/", "/api/"] },
      sitemap: "http://store.test/sitemap.xml",
    });
  });

  it("reads STORE_URL at the request: a later value is used", () => {
    vi.stubEnv("STORE_URL", "http://other.test");
    expect(robots().sitemap).toBe("http://other.test/sitemap.xml");
  });

  it("is a configuration error without STORE_URL", () => {
    vi.stubEnv("STORE_URL", "");
    expect(() => robots()).toThrow("STORE_URL");
  });
});

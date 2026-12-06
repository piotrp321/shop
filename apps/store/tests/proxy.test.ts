import { NextRequest } from "next/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { TREE } from "@/catalog/fixtures";
import { listingCachePath } from "@/catalog/listing-cache";
import { config, proxy } from "../proxy";

const run = (url: string) => proxy(new NextRequest(new URL(url, "http://store.test")));
const rewriteOf = async (url: string) => (await run(url)).headers.get("x-middleware-rewrite");

beforeEach(() => {
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify(TREE), { headers: { "Content-Type": "application/json" } })));
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

describe("the proxy of the listings", () => {
  it("rewrites a listing to its entry of the HTML cache", async () => {
    expect(await rewriteOf("/szukaj?q=buty&page=2&sort=nazwa")).toBe(`http://store.test${listingCachePath("/szukaj", new URLSearchParams("q=buty&page=2&sort=nazwa"))}`);
    expect(await rewriteOf("/")).toBe(`http://store.test${listingCachePath("/", new URLSearchParams())}`);
    expect(await rewriteOf("/szukaj?q=buty")).toBe(`http://store.test${listingCachePath("/szukaj", new URLSearchParams("q=buty"))}`);
    expect(await rewriteOf("/c/bieganie/buty?page=2")).toBe(`http://store.test${listingCachePath("/c/bieganie/buty", new URLSearchParams("page=2"))}`);
  });

  // An old address is a redirect and an unknown one a 404: never in an entry (vercel/next.js#95913).
  it("leaves a category address outside the current tree to the page rendered on the request", async () => {
    for (const url of ["/c/bieganie/kaski", "/c/nieznana", "/c/Bieganie", "/c/bieganie?utm_source=x"]) {
      expect(await rewriteOf(url)).toBeNull();
      expect((await run(url)).headers.get("x-middleware-next")).toBe("1");
    }
  });

  // Varnish puts the tag of the category on the HTML it keeps (docs/features/frontend-cache/spec.md, F5).
  it("tags the rewrite of a current category address with its category in x-store-xkey, and no other address", async () => {
    expect((await run("/c/bieganie/buty/trailowe?page=2")).headers.get("x-store-xkey")).toBe("category-trailowe");
    expect((await run("/c/rower")).headers.get("x-store-xkey")).toBe("category-rower");
    expect((await run("/szukaj?q=buty")).headers.get("x-store-xkey")).toBeNull();
    expect((await run("/")).headers.get("x-store-xkey")).toBeNull();
    expect((await run("/c/nieznana")).headers.get("x-store-xkey")).toBeNull();
  });

  // The router's `_rsc` stays on the request (Next.js checks it), out of the entry.
  it("keeps only the router's _rsc on the rewritten request", async () => {
    expect(await rewriteOf("/?page=2&_rsc=abc")).toBe(`http://store.test${listingCachePath("/", new URLSearchParams("page=2"))}?_rsc=abc`);
  });

  it("answers the internal route asked for directly with 404, so it is no second address of a listing", async () => {
    for (const internal of [listingCachePath("/", new URLSearchParams("page=2"))!, listingCachePath("/c/bieganie", new URLSearchParams())!, "/listing-cache"]) {
      expect(await rewriteOf(internal)).toBe("http://store.test/listing-cache");
    }
  });

  it("leaves every other address as it is", async () => {
    expect(await rewriteOf("/c")).toBeNull();
    expect((await run("/c")).headers.get("x-middleware-next")).toBe("1");
  });

  it("runs only on the listings and the internal route", () => {
    expect(config.matcher).toEqual(["/", "/szukaj", "/c/:path+", "/listing-cache/:path*"]);
  });
});

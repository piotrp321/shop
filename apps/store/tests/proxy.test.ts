import { NextRequest } from "next/server";
import { describe, expect, it } from "vitest";
import { listingCachePath } from "@/catalog/listing-cache";
import { config, proxy } from "../proxy";

const run = (url: string) => proxy(new NextRequest(new URL(url, "http://store.test")));
const rewriteOf = (url: string) => run(url).headers.get("x-middleware-rewrite");

describe("the proxy of the listings", () => {
  it("rewrites a listing to its entry of the HTML cache", () => {
    expect(rewriteOf("/c/bieganie?page=2&sort=nazwa")).toBe(`http://store.test${listingCachePath("/c/bieganie", new URLSearchParams("page=2&sort=nazwa"))}`);
    expect(rewriteOf("/")).toBe(`http://store.test${listingCachePath("/", new URLSearchParams())}`);
    expect(rewriteOf("/szukaj?q=buty")).toBe(`http://store.test${listingCachePath("/szukaj", new URLSearchParams("q=buty"))}`);
  });

  // The router's `_rsc` stays on the request (Next.js checks it), out of the entry.
  it("keeps only the router's _rsc on the rewritten request", () => {
    expect(rewriteOf("/c/bieganie?page=2&_rsc=abc")).toBe(`http://store.test${listingCachePath("/c/bieganie", new URLSearchParams("page=2"))}?_rsc=abc`);
  });

  it("answers the internal route asked for directly with 404, so it is no second address of a listing", () => {
    const internal = listingCachePath("/c/bieganie", new URLSearchParams("page=2"))!;
    expect(rewriteOf(internal)).toBe("http://store.test/listing-cache");
    expect(rewriteOf("/listing-cache")).toBe("http://store.test/listing-cache");
  });

  it("leaves every other address as it is", () => {
    expect(rewriteOf("/c")).toBeNull();
    expect(run("/c").headers.get("x-middleware-next")).toBe("1");
  });

  it("runs only on the listings and the internal route", () => {
    expect(config.matcher).toEqual(["/", "/c/:path*", "/szukaj", "/listing-cache/:path*"]);
  });
});

import { renderToStaticMarkup } from "react-dom/server";
import { beforeEach, describe, expect, it, vi } from "vitest";

// React's `cache` memoises only inside a server render; this stand-in keeps one value until `newRequest()`, as the real
// one does within a request.
const memo = vi.hoisted(() => {
  let results = new Map<unknown, unknown>();
  return {
    newRequest: () => (results = new Map()),
    cache: <R,>(fn: () => R) => () => {
      if (!results.has(fn)) results.set(fn, fn());
      return results.get(fn) as R;
    },
  };
});
vi.mock("react", async (importOriginal) => ({ ...(await importOriginal<typeof import("react")>()), cache: memo.cache }));

import { markCachedListingRender, refuseDegradedCachedListing } from "./cached-render";
import { CatalogUnavailable } from "./CatalogUnavailable";

beforeEach(() => memo.newRequest());

describe("the render of a listing kept in the HTML caches", () => {
  it("refuses a degraded listing only after the route of the cache marked the render", () => {
    expect(() => refuseDegradedCachedListing("its offers cannot be loaded")).not.toThrow();
    markCachedListingRender();
    expect(() => refuseDegradedCachedListing("its offers cannot be loaded")).toThrow("not cached when its offers cannot be loaded");
  });

  it("makes a listing without its products throw in the cached render and show its message in the public one", () => {
    const unavailable = <CatalogUnavailable title="Produkty" retryHref="/" />;
    expect(renderToStaticMarkup(unavailable)).toContain('data-catalog-state="unavailable"');

    memo.newRequest();
    markCachedListingRender();
    expect(() => renderToStaticMarkup(unavailable)).toThrow("not cached when its products cannot be loaded");
  });
});

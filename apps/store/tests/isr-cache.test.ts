import { describe, expect, it } from "vitest";
import nextConfig from "../next.config";

// Spec: docs/features/product-page/spec.md, "Cache ISR". The incremental cache (pages, 404 pages included, and the fetch
// cache) lives in the cache Redis shared by the replicas (cache-handler.mjs), never on the disk of the pod and never in
// a cache of one process, which a revalidation through another replica would not reach.
describe("ISR cache of the store", () => {
  it("is the shared handler of cache-handler.mjs", () => {
    expect(nextConfig.cacheHandler).toMatch(/\/cache-handler\.mjs$/);
  });

  it("has no cache in the memory of the process in front of it", () => {
    expect(nextConfig.cacheMaxMemorySize).toBe(0);
  });

  it("is never flushed to disk", () => {
    expect(nextConfig.experimental?.isrFlushToDisk).toBe(false);
  });
});

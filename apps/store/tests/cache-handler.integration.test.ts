import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { createClient } from "redis";
import { createCacheHandlers } from "../cache-handler.mjs";

// Two replicas of the store are two processes with their own client of the cache Redis (REDIS_CACHE_URL of the stack).
// `revalidateTag` through one of them must remove the entry for the other too (spec: docs/features/product-page/spec.md,
// "Cache ISR"); the entries carry the tags as Next.js gives them to the handler.
const url = process.env.REDIS_CACHE_URL;
if (!url) throw new Error("REDIS_CACHE_URL is not set: the integration tests of the cache need the cache Redis of the stack.");

const password = process.env.REDIS_CACHE_PASSWORD;
if (!password) throw new Error("REDIS_CACHE_PASSWORD is not set: the cache Redis of the stack takes no command before AUTH.");

const env = { NODE_ENV: "production", REDIS_CACHE_URL: url, REDIS_CACHE_PASSWORD: password };
const run = `${Date.now().toString(36)}-${process.pid}`;
// The build id of the run keeps its keys (`store:<run>:...`, the hashes of tags included) apart from the store's.
const replica = () => createCacheHandlers({ env, phase: "phase-production-server", buildId: run })[0];
const now = () => Date.now();

type Entry = Parameters<ReturnType<typeof replica>["set"]>[1];

function entry(tags: string[]): Entry {
  const lastModified = now() - 1000;
  const lifespan = { expireAge: 5400, expireAt: Math.floor(lastModified / 1000) + 5400, lastModifiedAt: Math.floor(lastModified / 1000), revalidate: 3600, staleAge: 3600, staleAt: Math.floor(lastModified / 1000) + 3600 };
  return { lastModified, lifespan, tags, value: { kind: "FETCH", data: { headers: {}, body: "[]", status: 200, url: "http://varnish/x" }, revalidate: 3600 } } as unknown as Entry;
}

async function ready(handler: ReturnType<typeof replica>) {
  // The connection is made in the background at the start; wait for it like a replica that has been up a moment.
  for (let i = 0; i < 50; i++) {
    try {
      await handler.get(`${run}-probe`, { implicitTags: [] });
      return;
    } catch {
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
  }
  throw new Error("the cache Redis did not answer");
}

describe("the shared cache of two replicas", () => {
  let first: ReturnType<typeof replica>;
  let second: ReturnType<typeof replica>;

  beforeAll(async () => {
    first = replica();
    second = replica();
    await Promise.all([ready(first), ready(second)]);
  });

  afterAll(async () => {
    const admin = createClient({ url, password });
    await admin.connect();
    for await (const keys of admin.scanIterator({ MATCH: `store:${run}:*` })) if (keys.length > 0) await admin.unlink(keys);
    await admin.close();
  });

  it("serves what one replica wrote to the other, and a revalidation through one removes it for both", async () => {
    const tagged = `${run}-a`;
    const other = `${run}-b`;
    await first.set(tagged, entry([`tag-${run}`, "catalog-other"]), {});
    await first.set(other, entry([`other-${run}`]), {});
    expect(await second.get(tagged, { implicitTags: [] })).toMatchObject({ tags: [`tag-${run}`, "catalog-other"] });

    await second.revalidateTag(`tag-${run}`);

    expect(await first.get(tagged, { implicitTags: [] })).toBeNull();
    expect(await second.get(tagged, { implicitTags: [] })).toBeNull();
    expect(await first.get(other, { implicitTags: [] })).not.toBeNull();
  });
});

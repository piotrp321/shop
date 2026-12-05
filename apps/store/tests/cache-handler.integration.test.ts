import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { createClient } from "redis";
import { createCacheHandlers, MAX_ENTRY_AGE_S, RENDER_WINDOW_MS } from "../cache-handler.mjs";

// Two replicas of the store are two processes with their own client of the cache Redis (REDIS_CACHE_URL of the stack).
// A revalidation through one of them must make the entry stale for the other too (spec: docs/features/product-page/spec.md,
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
// The times of the cache are milliseconds: the next step of a test starts in a later one.
const tick = () => new Promise((resolve) => setTimeout(resolve, 2));

type Entry = Parameters<ReturnType<typeof replica>["set"]>[1];

function entry(tags: string[], lastModified = now(), expireAge = 5400): Entry {
  const lifespan = { expireAge, expireAt: Math.floor(lastModified / 1000) + expireAge, lastModifiedAt: Math.floor(lastModified / 1000), revalidate: 3600, staleAge: 3600, staleAt: Math.floor(lastModified / 1000) + 3600 };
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
  let admin: ReturnType<typeof createClient>;
  const timesKey = `store:${run}:__tag_times__`;

  beforeAll(async () => {
    admin = createClient({ url, password });
    await admin.connect();
    first = replica();
    second = replica();
    await Promise.all([ready(first), ready(second)]);
    // The first read of an entry finds no hash of tag times yet, so it starts it and misses, like the first read of a
    // new build; the entries of the tests are younger than that.
    await first.set(`${run}-start`, entry([]), {});
    expect(await first.get(`${run}-start`, { implicitTags: [] })).toBeNull();
    await tick();
  });

  afterAll(async () => {
    for await (const keys of admin.scanIterator({ MATCH: `store:${run}:*` })) if (keys.length > 0) await admin.unlink(keys);
    await admin.close();
  });

  it("serves what one replica wrote to the other, and a revalidation through one removes it for both", async () => {
    const tagged = `${run}-a`;
    const other = `${run}-b`;
    await first.set(tagged, entry([`tag-${run}`, "catalog-other"]), {});
    await first.set(other, entry([`other-${run}`]), {});
    expect(await second.get(tagged, { implicitTags: [] })).toMatchObject({ tags: [`tag-${run}`, "catalog-other"] });

    await second.revalidateTags([`tag-${run}`]);

    expect(await first.get(tagged, { implicitTags: [] })).toBeNull();
    expect(await second.get(tagged, { implicitTags: [] })).toBeNull();
    expect(await first.get(other, { implicitTags: [] })).not.toBeNull();
  });

  it("misses an entry written right after the revalidation of its tag: its render may have started before it", async () => {
    const key = `${run}-race`;
    await first.revalidateTags([`race-${run}`]);
    await tick();
    await first.set(key, entry([`race-${run}`]), {});

    expect(await second.get(key, { implicitTags: [] })).toBeNull();
  });

  it("serves an entry written a render window after the revalidation of its tag, and makes an implicit tag of Next.js stale too", async () => {
    const key = `${run}-c`;
    await first.revalidateTags([`late-${run}`]);
    // Written later than any render that started before the revalidation could end.
    await first.set(key, entry([`late-${run}`], now() + RENDER_WINDOW_MS + 1), {});
    expect(await second.get(key, { implicitTags: [`_N_T_/p/${run}`] })).not.toBeNull();

    await tick();
    await second.revalidateTags([`_N_T_/p/${run}`]);

    expect(await first.get(key, { implicitTags: [`_N_T_/p/${run}`] })).toBeNull();
  });

  it("keeps one field per revalidated tag, none per entry, each expiring with the longest life of an entry", async () => {
    for (let i = 0; i < 20; i++) await first.set(`${run}-many-${i}`, entry([`many-${run}`]), {});
    await first.revalidateTags([`many-${run}`, `many-${run}`]);

    const fields = await admin.hKeys(timesKey);
    expect(fields.filter((field) => field.includes(`${run}-many`))).toEqual([]);
    expect(fields.filter((field) => field === `many-${run}`)).toHaveLength(1);
    const [ttl] = await admin.hTTL(timesKey, [`many-${run}`]) as number[];
    expect(ttl).toBeGreaterThan(MAX_ENTRY_AGE_S - 60);
    expect(ttl).toBeLessThanOrEqual(MAX_ENTRY_AGE_S);
  });

  it("lets an entry live at most MAX_ENTRY_AGE_S, longer than no field of its tags", async () => {
    const key = `${run}-d`;
    await first.set(key, entry([`d-${run}`], now(), 365 * 24 * 3600), {});

    const ttl = await admin.ttl(`store:${run}:${key}`);
    expect(ttl).toBeGreaterThan(MAX_ENTRY_AGE_S - 60);
    expect(ttl).toBeLessThanOrEqual(MAX_ENTRY_AGE_S);
  });

  it("serves no entry older than a lost hash of tag times: a revalidation it held could be gone", async () => {
    const key = `${run}-e`;
    await first.set(key, entry([`e-${run}`]), {});
    expect(await second.get(key, { implicitTags: [] })).not.toBeNull();

    await admin.unlink(timesKey);

    expect(await second.get(key, { implicitTags: [] })).toBeNull();
    expect(await first.get(key, { implicitTags: [] })).toBeNull();
    const fresh = `${run}-f`;
    await tick();
    await first.set(fresh, entry([`e-${run}`]), {});
    expect(await second.get(fresh, { implicitTags: [] })).not.toBeNull();
  });
});

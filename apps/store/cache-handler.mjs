// The incremental cache of the store (pages, 404 pages included, and the data cache of `fetch`), shared by every replica
// of the store in the cache Redis (REDIS_CACHE_URL), never in the Redis of the sessions and limiters (REDIS_URL): spec
// docs/features/product-page/spec.md, "Cache ISR". Next.js loads this file in the production server (`cacheHandler` in
// next.config.ts); a plain module, because Next.js loads it as it is.
import { readFile } from "node:fs/promises";
import { join } from "node:path";
import { CacheHandler } from "@fortedigital/nextjs-cache-handler";
import { PHASE_PRODUCTION_BUILD } from "next/constants.js";
import { createClient as createRedisClient } from "redis";

/**
 * The limit of one call of the handler (a read, a write, a revalidation) and of the connection, in ms. A read that does
 * not answer in time is a miss: the page renders as without the cache. A read of a page takes a few ms, so the limit
 * leaves a wide margin and still bounds what a hung Redis adds to a page.
 */
export const CACHE_TIMEOUT_MS = 200;

/**
 * The most commands that wait for an answer of the cache Redis. node-redis ends a command it has written only with its
 * answer or the end of the connection (its abort signal and timeout stop only a command not yet written), so while the
 * Redis hangs the calls end at CACHE_TIMEOUT_MS but their commands stay; past this number a new command fails at once.
 */
export const CACHE_QUEUE_MAX_LENGTH = 1000;

/** A call of the handler that the cache Redis did not end within its time (bounded). */
export class CacheTimeoutError extends Error {}

/** A timer that fires this late was held by a busy event loop (a render), not by the cache Redis. */
const LATE_MS = 50;
/** How many times a call gets its time again after a busy event loop: a hung Redis under load still ends. */
const MAX_EXTENSIONS = 2;

/**
 * Ends `call()` after CACHE_TIMEOUT_MS whatever its command does; the command itself may still get its answer later. A
 * read is several commands one after another, so when a render held the event loop and the timer fires late, the call
 * gets CACHE_TIMEOUT_MS again (at most MAX_EXTENSIONS times): a hit is not turned into a miss and one more render by
 * the time the store itself took.
 */
export function bounded(name, call) {
  let timer;
  const timeout = new Promise((_, reject) => {
    let extensions = 0;
    const arm = () => {
      const due = performance.now() + CACHE_TIMEOUT_MS;
      timer = setTimeout(() => {
        if (performance.now() - due > LATE_MS && extensions < MAX_EXTENSIONS) {
          extensions++;
          arm();
          return;
        }
        reject(new CacheTimeoutError(`the cache Redis did not answer within ${CACHE_TIMEOUT_MS} ms (${name})`));
      }, CACHE_TIMEOUT_MS);
    };
    arm();
  });
  return Promise.race([call(), timeout]).finally(() => clearTimeout(timer));
}

/**
 * The handlers of the cache: the cache Redis in the production server, none during the build (it has no Redis), in
 * `next dev` and without REDIS_CACHE_URL or REDIS_CACHE_PASSWORD (logged); no handler means every read is a miss and nothing is kept. The client
 * fails fast while the connection is down (no queue of commands) and reconnects in the background; the start does not
 * wait for it. The keys carry the build (`store:<buildId>:`): a page refers to the chunks of its build, so a new build never
 * serves the pages of the one before; those are evicted or expire.
 *
 * @param {{ env: Record<string, string | undefined>, phase: string | undefined, buildId?: string, createClient?: typeof createRedisClient }} options
 */
export function createCacheHandlers({ env, phase, buildId, createClient = createRedisClient }) {
  if (phase === PHASE_PRODUCTION_BUILD || env.NODE_ENV !== "production") return [];
  // Variant B of docs/features/frontend-cache/spec.md (benchmark only): the HTML lives in Varnish, nothing in the ISR cache.
  if (env.STORE_ISR_CACHE === "off") {
    console.warn("STORE_ISR_CACHE is off: the store renders every page without the shared cache.");
    return [];
  }
  const url = env.REDIS_CACHE_URL;
  if (!url) {
    console.error("REDIS_CACHE_URL is not set: the store renders every page without the shared cache.");
    return [];
  }
  // The cache Redis takes no command before AUTH (security audit 2026-12-02): its own password, never the one of the
  // Redis of the sessions, given apart from the address.
  const password = env.REDIS_CACHE_PASSWORD;
  if (!password) {
    console.error("REDIS_CACHE_PASSWORD is not set: the store renders every page without the shared cache.");
    return [];
  }
  if (!buildId) console.error("The server gives no build id: the cache keys of every build are the same, so a new build may serve the pages of the one before.");
  const client = createClient({
    url,
    password,
    disableOfflineQueue: true,
    commandsQueueMaxLength: CACHE_QUEUE_MAX_LENGTH,
    socket: { connectTimeout: CACHE_TIMEOUT_MS, reconnectStrategy: (retries) => Math.min(100 * 2 ** retries, 2000) },
  });
  // One line per outage, not one per attempt to reconnect.
  let down = false;
  client.on("error", (error) => {
    if (down) return;
    down = true;
    console.error(`The cache Redis is unavailable (${error.message}): pages render without it until it is back.`);
  });
  client.on("ready", () => {
    down = false;
    console.info("The cache Redis is connected.");
  });
  client.connect().catch(() => {});
  const redis = createTagTimesHandler({ client, keyPrefix: buildId ? `store:${buildId}:` : "store:" });
  return [
    {
      ...redis,
      get: (key, ctx) => bounded("get", () => redis.get(key, ctx)),
      set: (key, value, ctx) => bounded("set", () => redis.set(key, value, ctx)),
      delete: (key) => bounded("delete", () => redis.delete(key)),
      revalidateTag: (tag) => revalidateBounded([tag], () => redis.revalidateTags([tag])),
      // Called by revalidateSharedCache, which rejects with the failure (the library itself would swallow it). A
      // revalidation that ran out of time goes on (its command is written) and may still reach the cache.
      revalidateTags: (tags) => revalidateBounded(tags, () => redis.revalidateTags(tags)),
    },
  ];
}

async function revalidateBounded(tags, call) {
  try {
    await bounded("revalidateTag", call);
  } catch (error) {
    const reason = error instanceof Error ? error.message : "unknown error";
    const outcome = error instanceof CacheTimeoutError
      ? `did not finish within ${CACHE_TIMEOUT_MS} ms; its command may still reach the shared cache`
      : "did not reach the shared cache";
    const named = tags.length === 1 ? `the tag "${tags[0]}"` : `${tags.length} tags ("${tags[0]}", ...)`;
    console.error(`The revalidation of ${named} ${outcome} (${reason}).`);
    throw error;
  }
}

/**
 * The longest life of an entry, in seconds from its write, and so of the time of a revalidated tag. A product page
 * (`revalidate` 3600) lives 1.5 × 3600 s; an entry without `revalidate` (the library would keep it a year) is cut to
 * this. A tag time older than this can only be later than entries that are gone, so it expires with its field.
 */
export const MAX_ENTRY_AGE_S = 2 * 60 * 60;

/**
 * The longest render of a page, in ms. Next.js stamps an entry with the time of its write, not of the start of its render,
 * so a render that began before the revalidation of a tag and wrote after it would look fresh until the next revalidation
 * or its expiry (up to an hour). A tag revalidated less than this before the write makes the entry a miss: the next
 * request renders it again. A render usually takes well under a second; under overload it can take longer (requests p99
 * 1.2-2.7 s in docs/reports/perf-6-stability-2026-12-05.md), and such a render may still leave the old page.
 */
export const RENDER_WINDOW_MS = 2000;

/** The field of the hash of tag times that says since when the hash holds every revalidation (no expiry). */
const SINCE_FIELD = "__since__";

/**
 * The handler of the cache Redis, invalidating by tag the way Next.js does in its own cache (a time per tag checked on
 * the read), so a revalidation is one command whatever the size of the cache, and nothing maps tags to entries:
 * - an entry is one string key (`<prefix><key>`) with its tags and `lastModified`, expiring at its `expireAt`, at most
 *   MAX_ENTRY_AGE_S after `lastModified`;
 * - a revalidation writes the time of each tag into the hash `<prefix>__tag_times__` (HSETEX), each field expiring
 *   after MAX_ENTRY_AGE_S, so the hash holds the tags revalidated in that window, never one field per entry;
 * - a read gets the entry and the times of its tags (and of the implicit tags of Next.js) in one HMGET; a tag
 *   revalidated after `lastModified` minus RENDER_WINDOW_MS makes it a miss.
 * The hash is read on every read, so the LRU of the cache Redis keeps it; should it still go (an eviction, a flush),
 * its field `__since__` goes with it, and the first read after writes a new one: every entry not younger is a miss,
 * never a stale page.
 *
 * @param {{ client: ReturnType<typeof createRedisClient>, keyPrefix: string }} options
 */
export function createTagTimesHandler({ client, keyPrefix }) {
  const timesKey = `${keyPrefix}__tag_times__`;
  const assertReady = () => {
    if (!client.isReady) throw new Error("the cache Redis is not connected");
  };
  return {
    name: "redis-tag-times",
    async get(key, { implicitTags = [] } = {}) {
      assertReady();
      const stored = await client.get(keyPrefix + key);
      if (!stored) return null;
      const entry = JSON.parse(stored);
      const tags = [...new Set([...(entry.tags ?? []), ...implicitTags])];
      const [since, ...times] = await client.hmGet(timesKey, [SINCE_FIELD, ...tags]);
      if (since === null || since === undefined) {
        await client.hSetNX(timesKey, SINCE_FIELD, String(Date.now()));
        return null;
      }
      if (entry.lastModified <= Number(since)) return null;
      if (times.some((time) => time !== null && time !== undefined && Number(time) >= entry.lastModified - RENDER_WINDOW_MS)) return null;
      toBuffers(entry.value);
      return entry;
    },
    async set(key, entry) {
      assertReady();
      const value = entry.value ? { ...entry.value } : null;
      toStrings(value);
      const latest = Math.floor(entry.lastModified / 1000) + MAX_ENTRY_AGE_S;
      const expireAt = Math.min(entry.lifespan?.expireAt ?? latest, latest);
      await client.set(keyPrefix + key, JSON.stringify({ ...entry, value }), { EXAT: expireAt });
    },
    async revalidateTags(tags) {
      assertReady();
      if (tags.length === 0) return;
      const now = String(Date.now());
      await client.sendCommand(["HSETEX", timesKey, "EX", String(MAX_ENTRY_AGE_S), "FIELDS", String(tags.length), ...tags.flatMap((tag) => [tag, now])]);
    },
    async delete(key) {
      assertReady();
      await client.unlink(keyPrefix + key);
    },
  };
}

/** The binary parts of a page or a route kept as base64 in the JSON of the entry, as the library of the handler does. */
function toStrings(value) {
  if (value?.kind === "APP_ROUTE" && value.body) value.body = value.body.toString("base64");
  if (value?.kind === "APP_PAGE") {
    if (value.rscData) value.rscData = value.rscData.toString("base64");
    if (value.segmentData) value.segmentData = Object.fromEntries([...value.segmentData].map(([name, data]) => [name, data.toString("base64")]));
  }
}

function toBuffers(value) {
  if (value?.kind === "APP_ROUTE" && value.body) value.body = Buffer.from(value.body, "base64");
  if (value?.kind === "APP_PAGE") {
    if (value.rscData) value.rscData = Buffer.from(value.rscData, "base64");
    if (value.segmentData) value.segmentData = new Map(Object.entries(value.segmentData).map(([name, data]) => [name, Buffer.from(data, "base64")]));
  }
}

// Next.js may create the handler more than once in a process, and `/api/revalidate` may need it first; the connection is
// made once.
const HANDLERS = Symbol.for("shop.store.cacheHandlers");

function handlersOfProcess(buildId) {
  globalThis[HANDLERS] ??= { handlers: createCacheHandlers({ env: process.env, phase: process.env.NEXT_PHASE, buildId }) };
  return globalThis[HANDLERS];
}

/** The build id as the library reads it for Next.js (`<distDir>/BUILD_ID`, `.next` in the directory of the server). */
async function buildIdOfServer() {
  try {
    return await readFile(join(process.cwd(), ".next", "BUILD_ID"), "utf-8");
  } catch {
    return undefined;
  }
}

/**
 * The handlers of the process, created when Next.js has not done it yet. Without the build id they would use keys apart
 * from those of the pages (and keep them for the process), so the revalidation is refused and nothing is created.
 */
async function handlersForRevalidation() {
  if (globalThis[HANDLERS]) return globalThis[HANDLERS].handlers;
  const buildId = await buildIdOfServer();
  if (buildId === undefined && process.env.NODE_ENV === "production" && process.env.REDIS_CACHE_URL) {
    throw new Error("the build id of the server is unknown (no .next/BUILD_ID), so are the keys of its pages");
  }
  return handlersOfProcess(buildId).handlers;
}

/**
 * Revalidates the tags in the shared cache (one command for all of them) and resolves only when every handler confirmed them;
 * rejects with the first failure or timeout (logged by the handler), leaving the rest to the caller's retry. Next.js
 * would revalidate after the response of the route and the library would swallow a failure, so `/api/revalidate` calls
 * this instead of `revalidateTag` of `next/cache`. Without a shared cache (the build, `next dev`, no REDIS_CACHE_URL)
 * there is nothing to revalidate. The handlers are those of the process; a revalidation that comes before Next.js
 * created them creates them with the same build id.
 *
 * @param {string[]} tags tags of the Next.js cache
 * @param {ReturnType<typeof createCacheHandlers>} [handlers]
 */
export async function revalidateSharedCache(tags, handlers) {
  handlers ??= await handlersForRevalidation();
  for (const handler of handlers) await handler.revalidateTags(tags);
}

CacheHandler.onCreation(({ buildId }) => handlersOfProcess(buildId));

export default CacheHandler;

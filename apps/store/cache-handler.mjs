// The incremental cache of the store (pages, 404 pages included, and the data cache of `fetch`), shared by every replica
// of the store in the cache Redis (REDIS_CACHE_URL), never in the Redis of the sessions and limiters (REDIS_URL): spec
// docs/features/product-page/spec.md, "Cache ISR". Next.js loads this file in the production server (`cacheHandler` in
// next.config.ts); a plain module, because Next.js loads it as it is.
import { CacheHandler } from "@fortedigital/nextjs-cache-handler";
import createRedisHandler from "@fortedigital/nextjs-cache-handler/redis-strings";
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

/** Ends `call()` after CACHE_TIMEOUT_MS whatever its command does; the command itself may still get its answer later. */
function bounded(name, call) {
  let timer;
  const timeout = new Promise((_, reject) => {
    timer = setTimeout(() => reject(new Error(`the cache Redis did not answer within ${CACHE_TIMEOUT_MS} ms (${name})`)), CACHE_TIMEOUT_MS);
  });
  return Promise.race([call(), timeout]).finally(() => clearTimeout(timer));
}

/**
 * The handlers of the cache: the cache Redis in the production server, none during the build (it has no Redis), in
 * `next dev` and without REDIS_CACHE_URL (logged); no handler means every read is a miss and nothing is kept. The client
 * fails fast while the connection is down (no queue of commands) and reconnects in the background; the start does not
 * wait for it.
 *
 * @param {{ env: Record<string, string | undefined>, phase: string | undefined, createClient?: typeof createRedisClient }} options
 */
export function createCacheHandlers({ env, phase, createClient = createRedisClient }) {
  if (phase === PHASE_PRODUCTION_BUILD || env.NODE_ENV !== "production") return [];
  const url = env.REDIS_CACHE_URL;
  if (!url) {
    console.error("REDIS_CACHE_URL is not set: the store renders every page without the shared cache.");
    return [];
  }
  const client = createClient({
    url,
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
  const redis = createRedisHandler({ client, keyPrefix: "store:", timeoutMs: CACHE_TIMEOUT_MS });
  return [
    {
      ...redis,
      get: (key, ctx) => bounded("get", () => redis.get(key, ctx)),
      set: (key, value, ctx) => bounded("set", () => redis.set(key, value, ctx)),
      delete: (key) => bounded("delete", () => redis.delete(key)),
      // The library swallows a failed revalidation; the log is the one trace of an entry that stays until its time runs out.
      async revalidateTag(tag) {
        try {
          await bounded("revalidateTag", () => redis.revalidateTag(tag));
        } catch (error) {
          const reason = error instanceof Error ? error.message : "unknown error";
          console.error(`The revalidation of the tag "${tag}" did not reach the shared cache (${reason}).`);
          throw error;
        }
      },
    },
  ];
}

// Next.js may create the handler more than once in a process; the connection is made once.
const HANDLERS = Symbol.for("shop.store.cacheHandlers");

CacheHandler.onCreation(() => {
  globalThis[HANDLERS] ??= { handlers: createCacheHandlers({ env: process.env, phase: process.env.NEXT_PHASE }) };
  return globalThis[HANDLERS];
});

export default CacheHandler;

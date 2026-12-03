// The incremental cache of the store (pages, 404 pages included, and the data cache of `fetch`), shared by every replica
// of the store in the cache Redis (REDIS_CACHE_URL), never in the Redis of the sessions and limiters (REDIS_URL): spec
// docs/features/product-page/spec.md, "Cache ISR". Next.js loads this file in the production server (`cacheHandler` in
// next.config.ts); a plain module, because Next.js loads it as it is.
import { readFile } from "node:fs/promises";
import { join } from "node:path";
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
  const redis = createRedisHandler({ client, keyPrefix: buildId ? `store:${buildId}:` : "store:", timeoutMs: CACHE_TIMEOUT_MS });
  return [
    {
      ...redis,
      get: (key, ctx) => bounded("get", () => redis.get(key, ctx)),
      set: (key, value, ctx) => bounded("set", () => redis.set(key, value, ctx)),
      delete: (key) => bounded("delete", () => redis.delete(key)),
      // The cleanup of expired tags (a scan of the hash) that the library awaits before the first read of the handler.
      prepare: () => bounded("prepare", () => redis.prepare()),
      // Called by revalidateSharedCache, which rejects with the failure (the library itself would swallow it). A
      // revalidation that ran out of time goes on (its commands are written) and may still reach the cache.
      async revalidateTag(tag) {
        try {
          await bounded("revalidateTag", () => redis.revalidateTag(tag));
        } catch (error) {
          const reason = error instanceof Error ? error.message : "unknown error";
          const outcome = error instanceof CacheTimeoutError
            ? `did not finish within ${CACHE_TIMEOUT_MS} ms; its commands may still reach the shared cache`
            : "did not reach the shared cache";
          console.error(`The revalidation of the tag "${tag}" ${outcome} (${reason}).`);
          throw error;
        }
      },
    },
  ];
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
 * Revalidates the tags in the shared cache and resolves only when every handler confirmed every tag, one after another;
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
  for (const tag of tags) {
    for (const handler of handlers) await handler.revalidateTag(tag);
  }
}

CacheHandler.onCreation(({ buildId }) => handlersOfProcess(buildId));

export default CacheHandler;

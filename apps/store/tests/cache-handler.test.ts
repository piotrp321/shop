import { EventEmitter } from "node:events";
import { type AddressInfo, createServer, type Server, type Socket } from "node:net";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { CACHE_QUEUE_MAX_LENGTH, CACHE_TIMEOUT_MS, createCacheHandlers } from "../cache-handler.mjs";

// Spec: docs/features/product-page/spec.md, "Cache ISR". The shared cache of the replicas is the cache Redis
// (REDIS_CACHE_URL), only in the production server; the build, `next dev` and a missing address run without it.

type CreateClient = NonNullable<Parameters<typeof createCacheHandlers>[0]["createClient"]>;

/** A stand-in for the node-redis client: records its options, emits the events of a connection. */
function fakeClient() {
  const client = Object.assign(new EventEmitter(), {
    options: undefined as unknown,
    isReady: false,
    connect: vi.fn(async () => client),
  });
  const create = vi.fn((options: unknown) => {
    client.options = options;
    return client;
  });
  return { client, create, createClient: create as unknown as CreateClient };
}

afterEach(() => {
  vi.restoreAllMocks();
});

describe("createCacheHandlers", () => {
  it("connects nothing during the build: the build has no cache Redis", () => {
    const { create, createClient } = fakeClient();
    const env = { NODE_ENV: "production", REDIS_CACHE_URL: "redis://redis-cache:6379" };
    expect(createCacheHandlers({ env, phase: "phase-production-build", createClient })).toEqual([]);
    expect(create).not.toHaveBeenCalled();
  });

  it("connects nothing in `next dev`", () => {
    const { create, createClient } = fakeClient();
    const env = { NODE_ENV: "development", REDIS_CACHE_URL: "redis://redis-cache:6379" };
    expect(createCacheHandlers({ env, phase: "phase-development-server", createClient })).toEqual([]);
    expect(create).not.toHaveBeenCalled();
  });

  it("without REDIS_CACHE_URL renders without a cache and says so; it never falls back to the Redis of the sessions", () => {
    const error = vi.spyOn(console, "error").mockImplementation(() => {});
    const { create, createClient } = fakeClient();
    const env = { NODE_ENV: "production", REDIS_URL: "redis://redis:6379" };
    expect(createCacheHandlers({ env, phase: "phase-production-server", createClient })).toEqual([]);
    expect(create).not.toHaveBeenCalled();
    expect(error).toHaveBeenCalledWith(expect.stringContaining("REDIS_CACHE_URL is not set"));
  });

  it("in the production server keeps the cache in the cache Redis, failing fast while it is down", () => {
    const { client, create, createClient } = fakeClient();
    const env = { NODE_ENV: "production", REDIS_URL: "redis://redis:6379", REDIS_CACHE_URL: "redis://redis-cache:6379" };
    const handlers = createCacheHandlers({ env, phase: "phase-production-server", createClient });
    expect(handlers.map((handler) => handler.name)).toEqual(["redis-strings"]);
    expect(client.options).toMatchObject({
      url: "redis://redis-cache:6379",
      disableOfflineQueue: true,
      socket: { connectTimeout: CACHE_TIMEOUT_MS },
    });
    expect(client.connect).toHaveBeenCalledOnce();
  });

  it("logs an outage of the cache Redis once, not on every attempt to reconnect, and its return", () => {
    const error = vi.spyOn(console, "error").mockImplementation(() => {});
    const info = vi.spyOn(console, "info").mockImplementation(() => {});
    const { client, createClient } = fakeClient();
    createCacheHandlers({ env: { NODE_ENV: "production", REDIS_CACHE_URL: "redis://redis-cache:6379" }, phase: "phase-production-server", createClient });
    client.emit("error", new Error("connect ECONNREFUSED"));
    client.emit("error", new Error("connect ECONNREFUSED"));
    expect(error).toHaveBeenCalledOnce();
    expect(error.mock.calls[0][0]).toContain("pages render without it");
    client.emit("ready");
    expect(info).toHaveBeenCalledOnce();
    client.emit("error", new Error("Socket closed unexpectedly"));
    expect(error).toHaveBeenCalledTimes(2);
  });

  it("does not wait for the cache Redis at the start: a failed first connection does not reject anything", async () => {
    vi.spyOn(console, "error").mockImplementation(() => {});
    const { client, createClient } = fakeClient();
    client.connect.mockRejectedValueOnce(new Error("connect ECONNREFUSED"));
    createCacheHandlers({ env: { NODE_ENV: "production", REDIS_CACHE_URL: "redis://redis-cache:6379" }, phase: "phase-production-server", createClient });
    await new Promise((resolve) => setImmediate(resolve));
    expect(client.connect).toHaveBeenCalledOnce();
  });
});

describe("the handler while the cache Redis is down", () => {
  // A real client on a port where nothing listens: the reads fail at once (a miss: the page renders), the revalidation
  // fails loudly, so the log shows a revalidation that did not reach the shared cache.
  const env = { NODE_ENV: "production", REDIS_CACHE_URL: "redis://127.0.0.1:1" };

  it("fails a read within the timeout instead of waiting for the connection", async () => {
    vi.spyOn(console, "error").mockImplementation(() => {});
    const [handler] = createCacheHandlers({ env, phase: "phase-production-server" });
    const started = performance.now();
    await expect(handler.get("/p/a", { implicitTags: [] })).rejects.toThrow();
    expect(performance.now() - started).toBeLessThan(CACHE_TIMEOUT_MS);
  });

  it("logs a revalidation that did not reach the cache and rejects it", async () => {
    const error = vi.spyOn(console, "error").mockImplementation(() => {});
    const [handler] = createCacheHandlers({ env, phase: "phase-production-server" });
    await expect(handler.revalidateTag("catalog")).rejects.toThrow();
    expect(error).toHaveBeenCalledWith(expect.stringContaining('The revalidation of the tag "catalog" did not reach the shared cache'));
  });
});

describe("the handler while the cache Redis hangs", () => {
  // A Redis that accepts the connection, answers until `hang` and then reads the commands without answering (a paused
  // or overloaded Redis): the client has written them, so neither its abort signal nor its timeout ends them.
  let server: Server;
  let sockets: Socket[] = [];
  let hang = false;
  let url: string;

  beforeEach(async () => {
    hang = false;
    sockets = [];
    server = createServer((socket) => {
      sockets.push(socket);
      socket.on("data", (data) => {
        if (hang) return;
        // Every command of the handshake and of the test before the hang gets an answer: OK, or no value for a read.
        const commands = data.toString().split("\r\n").filter((line) => line.startsWith("*")).length;
        socket.write("+OK\r\n".repeat(commands));
      });
    });
    await new Promise<void>((resolve) => server.listen(0, "127.0.0.1", resolve));
    url = `redis://127.0.0.1:${(server.address() as AddressInfo).port}`;
  });

  afterEach(async () => {
    for (const socket of sockets) socket.destroy();
    await new Promise((resolve) => server.close(resolve));
  });

  async function connected() {
    vi.spyOn(console, "error").mockImplementation(() => {});
    vi.spyOn(console, "info").mockImplementation(() => {});
    const [handler] = createCacheHandlers({ env: { NODE_ENV: "production", REDIS_CACHE_URL: url }, phase: "phase-production-server" });
    await vi.waitFor(() => expect(console.info).toHaveBeenCalledWith("The cache Redis is connected."));
    hang = true;
    return handler;
  }

  it("ends a read, a write and a revalidation within the timeout", async () => {
    const handler = await connected();
    for (const call of [
      () => handler.get("/p/a", { implicitTags: [] }),
      () => handler.set("/p/a", { lastModified: 0, lifespan: null, tags: [], value: null } as never, {}),
      () => handler.revalidateTag("catalog"),
    ]) {
      const started = performance.now();
      await expect(call()).rejects.toThrow(/did not answer within/);
      expect(performance.now() - started).toBeLessThan(CACHE_TIMEOUT_MS + 100);
    }
  });

  it("keeps a bounded number of unanswered commands and fails the rest at once", async () => {
    const handler = await connected();
    const reads = Array.from({ length: CACHE_QUEUE_MAX_LENGTH + 50 }, (_, i) => handler.get(`/p/${i}`, { implicitTags: [] }).then(() => "answered", (error: Error) => error.message));
    const started = performance.now();
    const results = await Promise.all(reads);
    expect(performance.now() - started).toBeLessThan(CACHE_TIMEOUT_MS + 100);
    expect(results.filter((message) => /queue/i.test(message))).toHaveLength(50);
  });
});

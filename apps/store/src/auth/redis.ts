import { createClient } from "redis";

/**
 * A Redis client that fails fast: commands are rejected while the connection is down instead of queueing,
 * so an unavailable Redis turns into a 503 rather than a hanging request. Errors are logged without data.
 *
 * With a password the client is the user `store` of the ACL of Redis, which reaches only the keys of the store
 * (`session:*`, `login:*`, `lock:refresh:*`, `login-rate:*`; infra/docker-compose.yml, redis): a new key needs its pattern there
 * and in the chart.
 */
const REDIS_USER = "store";

export function createRedisClient(url: string, options: { database?: number; password?: string } = {}) {
  const client = createClient({
    url,
    username: options.password ? REDIS_USER : undefined,
    password: options.password,
    database: options.database,
    disableOfflineQueue: true,
    socket: {
      connectTimeout: 2000,
      reconnectStrategy: (retries) => Math.min(100 * 2 ** retries, 2000),
    },
  });
  client.on("error", (error: Error) => console.error(`Redis: ${error.message}`));
  return client;
}

export type RedisClient = ReturnType<typeof createRedisClient>;

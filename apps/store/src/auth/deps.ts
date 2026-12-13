import { type ApiClient, BFF_TIMEOUT_MS, createApiClient } from "@/api/client";
import { type AuthConfig, readAuthConfig } from "./config";
import { createRedisLoginRateLimiter, type LoginRateLimiter } from "./login-rate-limit";
import { fetchMe, type MeResult } from "./me";
import { createOidcClient, discoverOidc, type OidcClient } from "./oidc";
import { createRedisClient, type RedisClient } from "./redis";
import { getFreshAccessToken } from "./refresh";
import {
  createRedisLoginTransactionStore,
  createRedisSessionStore,
  type LoginTransactionStore,
  type SessionStore,
} from "./session-store";

export type { MeResult };

/** Everything the `/auth/*` route handlers need; replaced by in-memory doubles in their tests. */
export type AuthDeps = {
  config: AuthConfig;
  sessions: SessionStore;
  transactions: LoginTransactionStore;
  /** Counts login starts per client address; the route compares the count with `config.loginRateLimit`. */
  loginRateLimiter: LoginRateLimiter;
  /** Discovered on first use; a failed discovery is retried on the next call. */
  oidc: () => Promise<OidcClient>;
  freshAccessToken: (sessionId: string) => Promise<string | null>;
  fetchMe: (accessToken: string) => Promise<MeResult>;
  /** The API client, with the customer's access token when there is one. */
  api: (accessToken?: string) => ApiClient;
};

const CONNECT_WAIT_MS = 2000;

type SharedRedis = { url: string; password: string; client: RedisClient; connected: Promise<void> };

// The connection is kept on globalThis so that `next dev` reloads reuse it. Only the connection: the rest is
// rebuilt with the reloaded code. Another address or password opens a new one.
const holder = globalThis as typeof globalThis & { storeAuthRedis?: SharedRedis };

function sharedRedis(url: string, password: string): SharedRedis {
  if (holder.storeAuthRedis?.url !== url || holder.storeAuthRedis.password !== password) {
    const client = createRedisClient(url, { password });
    // Connects in the background and reconnects on its own. Until then commands fail fast (see createRedisClient).
    const connected = client.connect().then(
      () => undefined,
      () => undefined,
    );
    holder.storeAuthRedis = { url, password, client, connected };
  }
  return holder.storeAuthRedis;
}

function createAuthDeps(): AuthDeps {
  const config = readAuthConfig();
  const { client: redis, connected } = sharedRedis(config.redisUrl, config.redisPassword);
  const ready = () =>
    redis.isReady ? Promise.resolve() : Promise.race([connected, new Promise((r) => setTimeout(r, CONNECT_WAIT_MS))]);

  const sessions = createRedisSessionStore(redis);
  const transactions = createRedisLoginTransactionStore(redis);
  const loginRateLimiter = createRedisLoginRateLimiter(redis);
  const withRedis =
    <A extends unknown[], R>(operation: (...args: A) => Promise<R>) =>
    async (...args: A) => {
      await ready();
      return operation(...args);
    };

  let oidc: Promise<OidcClient> | undefined;
  const getOidc = () => {
    oidc ??= discoverOidc(config).then(
      (configuration) => createOidcClient(configuration, config),
      (error: unknown) => {
        oidc = undefined;
        throw error;
      },
    );
    return oidc;
  };

  return {
    config,
    sessions: {
      create: withRedis(sessions.create),
      get: withRedis(sessions.get),
      update: withRedis(sessions.update),
      delete: withRedis(sessions.delete),
    },
    transactions: { create: withRedis(transactions.create), take: withRedis(transactions.take) },
    loginRateLimiter: { hit: withRedis(loginRateLimiter.hit) },
    oidc: getOidc,
    freshAccessToken: withRedis((sessionId: string) =>
      getFreshAccessToken(sessionId, {
        store: sessions,
        redis,
        prepareRefresh: getOidc,
        refresh: async (refreshToken) => (await getOidc()).refresh(refreshToken),
      }),
    ),
    fetchMe: (accessToken) => fetchMe(config.apiInternalUrl, accessToken),
    api: (accessToken) => createApiClient({ baseUrl: config.apiInternalUrl, accessToken, timeoutMs: BFF_TIMEOUT_MS }),
  };
}

let deps: AuthDeps | undefined;

/** One instance per server process (per module load in `next dev`). */
export async function getAuthDeps(): Promise<AuthDeps> {
  deps ??= createAuthDeps();
  return deps;
}

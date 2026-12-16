import type { UserManager } from "oidc-client-ts";
import createClient, { type Client, type Middleware } from "openapi-fetch";
import { getUserManager } from "@/auth/userManager";
import { readUrl } from "@/config";
import { LOGIN_SERVER_MESSAGE, reportLoginProblem, SESSION_REJECTED_MESSAGE } from "@/auth/loginProblem";
import { clearSigninAttempt, hasSigninAttempt, markSigninAttempt } from "@/auth/signinAttempt";
import type { paths } from "./schema";

export type ApiClient = Client<paths>;

export interface ApiClientOptions {
  baseUrl: string;
  userManager: Pick<UserManager, "getUser" | "signinRedirect">;
  fetch?: (request: Request) => Promise<Response>;
  /** Called after an answer 403 to anything but `/me`: the permissions may have changed since `/me` was read. */
  onForbidden?: () => void;
}

/** The path of `/me`: its answer is never a 403 (it is the exception every account reads), and it is what a 403 reloads. */
const ME_PATH = "/api/v1/admin/me";

/**
 * The only place that talks to the API. Adds the bearer token of the signed-in user to every request;
 * a 401 answer sends the user to sign in again: once per page however many requests fail together, and once per
 * login cycle (a 401 right after that redirect shows a problem instead of looping; a successful response ends the cycle).
 * A 403 tells `onForbidden`, which reloads the permissions of `/me` (docs/features/staff-rbac/spec.md, „Panel”).
 */
export function createApiClient(options: ApiClientOptions): ApiClient {
  const { userManager } = options;
  let redirecting = false;

  const middleware: Middleware = {
    async onRequest({ request }) {
      const user = await userManager.getUser();
      if (user) {
        request.headers.set("Authorization", `Bearer ${user.access_token}`);
      }
      return request;
    },
    async onResponse({ request, response }) {
      if (response.ok) {
        clearSigninAttempt();
      } else if (response.status === 403) {
        if (new URL(request.url).pathname !== ME_PATH) {
          options.onForbidden?.();
        }
      } else if (response.status === 401 && !redirecting) {
        if (hasSigninAttempt()) {
          reportLoginProblem(SESSION_REJECTED_MESSAGE);
          return response;
        }
        redirecting = true;
        markSigninAttempt();
        try {
          await userManager.signinRedirect({ state: { returnTo: `${location.pathname}${location.search}` } });
        } catch {
          redirecting = false;
          clearSigninAttempt();
          reportLoginProblem(LOGIN_SERVER_MESSAGE);
        }
      }
      return response;
    },
  };

  const client = createClient<paths>({ baseUrl: options.baseUrl, fetch: options.fetch });
  client.use(middleware);
  return client;
}

let instance: ApiClient | undefined;
let forbiddenListener: (() => void) | undefined;

/** Who is told about a 403 of the shared client (the store of the signed-in staff member, set once in `main.ts`). */
export function setForbiddenListener(listener: (() => void) | undefined): void {
  forbiddenListener = listener;
}

export function getApiClient(): ApiClient {
  instance ??= createApiClient({
    baseUrl: readUrl("VITE_API_URL"),
    userManager: getUserManager(),
    onForbidden: () => forbiddenListener?.(),
  });
  return instance;
}

/** How the storage answered the PUT of a part: its status and the `ETag` it gave the part (exposed by the CORS rule). */
export interface SignedPartAnswer {
  status: number;
  etag: string | null;
}

/**
 * Sends a part of an import file straight to the storage at an address the API signed (docs/features/csv-transfer/spec.md,
 * I1, S6): no token, the SHA-256 the address was signed with in `x-amz-checksum-sha256`, so the storage refuses another
 * content. A network failure rejects; the caller asks the API for a new address and tries again.
 */
export async function putSignedPart(url: string, body: ArrayBuffer, sha256: string, signal?: AbortSignal): Promise<SignedPartAnswer> {
  const response = await fetch(url, { method: "PUT", body, headers: { "x-amz-checksum-sha256": sha256 }, signal });
  return { status: response.status, etag: response.headers.get("ETag") };
}

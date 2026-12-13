import { type NextRequest, NextResponse } from "next/server";
import { abortWith, BFF_TIMEOUT_MS } from "@/api/client";
import { cookieOptions, LOGIN_COOKIE, loginCookieOptions, SESSION_COOKIE } from "./cookies";
import { type AuthDeps, getAuthDeps } from "./deps";

/** Every `/auth/*` response is personal and must never be stored by a browser or a proxy. */
export function noStore<T extends Response>(response: T): T {
  response.headers.set("Cache-Control", "private, no-store");
  return response;
}

/** 303: the browser follows with a GET, also after the POST of the logout form. */
export const redirectTo = (url: URL | string) => noStore(NextResponse.redirect(url, 303));

export const json = (body: unknown, status = 200) => noStore(NextResponse.json(body, { status }));

export function clearSessionCookie(response: NextResponse, storeUrl: string) {
  response.cookies.set(SESSION_COOKIE, "", { ...cookieOptions(storeUrl), maxAge: 0 });
  return response;
}

export function clearLoginCookie(response: NextResponse, storeUrl: string) {
  response.cookies.set(LOGIN_COOKIE, "", { ...loginCookieOptions(storeUrl), maxAge: 0 });
  return response;
}

/**
 * Logs name, code and message only, never the error object: openid-client puts whole token responses into
 * `cause`. The library's messages are fixed texts without request data.
 */
export function logFailure(context: string, error: unknown) {
  if (!(error instanceof Error)) {
    console.error(`${context}: ${typeof error}`);
    return;
  }
  const code = "code" in error ? ` [${String(error.code)}]` : "";
  console.error(`${context}: ${error.name}${code}: ${error.message}`);
}

/**
 * The dependencies of one request of the BFF: its API calls end, and none starts, `BFF_TIMEOUT_MS` after the request came
 * (`abortWith`), so a write the browser gave up on cannot land later than that.
 */
export function withRequestDeadline<Deps extends Pick<AuthDeps, "api">>(deps: Deps, deadline = AbortSignal.timeout(BFF_TIMEOUT_MS)): Deps {
  return { ...deps, api: (accessToken?: string) => abortWith(deps.api(accessToken), deadline) };
}

/**
 * Runs a `/auth/*` handler with its dependencies. When they cannot be set up (missing configuration, for
 * example) the answer is still a 503 with `no-store` instead of Next's bare 500.
 */
export function withAuthDeps<Context = void>(handler: (request: NextRequest, deps: AuthDeps, context: Context) => Promise<Response>) {
  // Routes without path parameters are called without a context in tests; Next always passes one.
  return async (request: NextRequest, ...[context]: Context extends void ? [context?: unknown] : [context: Context]): Promise<Response> => {
    let deps: AuthDeps;
    try {
      deps = await getAuthDeps();
    } catch (error) {
      logFailure("Login is not configured", error);
      return noStore(new Response(null, { status: 503 }));
    }
    return handler(request, withRequestDeadline(deps), context as Context);
  };
}

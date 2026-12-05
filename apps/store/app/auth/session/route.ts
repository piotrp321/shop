import type { AccountSession } from "@/api/client";
import { readAccount } from "@/auth/account-session";
import { readSignedValue, SESSION_COOKIE } from "@/auth/cookies";
import { clearSessionCookie, json, logFailure, withAuthDeps } from "@/auth/responses";

/**
 * `{ name, email, buyer }` of the signed-in customer or `null` (`readAccount`), which the checkout sends back with the
 * order; the header reads it with the summary of the cart (`GET /api/cart/summary`). Never the sub, the session id or a
 * token. The API is not asked: the session is checked by its (refreshed) access token, and every request that acts for
 * the customer sends that token to the API, which validates it. Only a session without the name and e-mail asks
 * `GET /api/v1/me`. Only a bad or unrefreshable token ends the session; an API, Redis or Keycloak failure (also a
 * refresh that cannot be done right now) answers 503 and keeps it.
 */
export const GET = withAuthDeps(async (request, deps) => {
  const { config, sessions, freshAccessToken } = deps;
  const signedOut = () => clearSessionCookie(json(null satisfies AccountSession), config.storeUrl);

  const cookie = request.cookies.get(SESSION_COOKIE)?.value;
  if (cookie === undefined) {
    return json(null satisfies AccountSession);
  }
  const sessionId = readSignedValue(cookie, config.sessionSecret);
  if (!sessionId) {
    return signedOut();
  }

  try {
    const accessToken = await freshAccessToken(sessionId);
    const account = accessToken ? await readAccount(sessionId, accessToken, deps) : ({ kind: "ended" } as const);
    switch (account.kind) {
      case "ok":
        return json(account.session satisfies AccountSession);
      case "ended":
        await sessions.delete(sessionId);
        return signedOut();
      case "unavailable":
        return json(null, 503);
    }
  } catch (error) {
    logFailure("Session check failed", error);
    return json(null, 503);
  }
});

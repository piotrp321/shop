import { readSignedValue, SESSION_COOKIE } from "@/auth/cookies";
import { clearSessionCookie, logFailure, noStore, redirectTo, withAuthDeps } from "@/auth/responses";
import { refuseForeignWrite } from "@/cart/bff";
import { clearOrderConfirmation } from "@/checkout/cookies";

/** Logout is a POST; a GET (link, prefetch, image) changes nothing. */
export function GET() {
  return noStore(new Response(null, { status: 405, headers: { Allow: "POST" } }));
}

/**
 * POST only (the account menu's form). Deletes the session and its cookie and the order confirmation cookie (it holds
 * the e-mail address of the last order, which the next person at this browser must not read), revokes the refresh token
 * at Keycloak from the server (the session of the store ends there even when the browser never reaches Keycloak;
 * docs/features/identity-hardening/spec.md, D3), then sends the browser to Keycloak's end_session endpoint with
 * `id_token_hint`, which ends the Keycloak session and returns to the store.
 */
export const POST = withAuthDeps(async (request, { config, oidc, sessions }) => {
  // The CSRF guard of the BFF writes (`Origin` equal to the store's, here without a body): a request without it is refused too.
  const refused = refuseForeignWrite(request, config.storeUrl, false);
  if (refused) {
    return noStore(refused);
  }

  let target = new URL("/", config.storeUrl);
  try {
    const sessionId = readSignedValue(request.cookies.get(SESSION_COOKIE)?.value, config.sessionSecret);
    const session = sessionId ? await sessions.get(sessionId) : null;
    if (sessionId) {
      await sessions.delete(sessionId);
    }
    if (session) {
      const client = await oidc();
      target = client.endSessionUrl(session.idToken);
      await client.revoke(session.refreshToken);
    }
  } catch (error) {
    // Redis or Keycloak unavailable: the cookie still goes, the Redis key expires with the refresh token.
    logFailure("Logout incomplete", error);
  }
  const response = clearSessionCookie(redirectTo(target), config.storeUrl);
  clearOrderConfirmation(response, config.storeUrl);
  return response;
});

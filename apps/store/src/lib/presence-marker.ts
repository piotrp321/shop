/**
 * The name of the presence marker and its reader for the browser. The marker is a cookie without a value that means
 * anything: it says that the browser may have a cart or a session (`store_cart`, `store_session`, both `HttpOnly`), so the
 * header asks for them. Without it the header knows there is nothing to ask for and sends no request. The server never reads
 * it for a decision (`src/auth/presence.ts` writes it, nothing authorizes by it), and a wrong marker costs one request:
 * a missing one hides a cart and a session until the next change of either, a stale one is removed by the next summary.
 *
 * This file has no server imports, so the client bundle can carry it.
 */
export const PRESENCE_NAME = "store_present";

/** Whether a `document.cookie` string has the marker, with or without the `__Host-` prefix of a store outside a local host. */
export function hasPresenceMarker(cookies: string): boolean {
  return cookies.split(";").some((cookie) => {
    const name = cookie.trim().split("=")[0];
    return name === PRESENCE_NAME || name === `__Host-${PRESENCE_NAME}`;
  });
}

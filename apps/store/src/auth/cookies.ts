import { createHmac, timingSafeEqual } from "node:crypto";

/**
 * Outside a local host the cookies of the store carry the prefix `__Host-` (secure, the host alone, `Path=/`), so a script of a sibling
 * subdomain cannot plant one for the whole domain (docs/features/identity-hardening/spec.md, D4); the login cookie, sent only
 * to the callback, `__Secure-`. A local store keeps the plain names, as it does not set `Secure`. The address is the runtime STORE_URL.
 */
const LOCAL_HOSTS = new Set(["localhost", "127.0.0.1", "[::1]"]);

/** Whether the cookies of a store at this address are `Secure` (and prefixed): everywhere except a local host. */
function isSecure(storeUrl: string): boolean {
  return URL.canParse(storeUrl) && !LOCAL_HOSTS.has(new URL(storeUrl).hostname);
}

const prefixed = isSecure(process.env.STORE_URL ?? "");

/** The name of a cookie of the store with the prefix `__Host-` outside a local host. */
export const hostCookie = (name: string): string => (prefixed ? `__Host-${name}` : name);

/** Holds only the signed session id. */
export const SESSION_COOKIE = hostCookie("store_session");
/** Holds only the signed id of the login transaction, for the callback. */
export const LOGIN_COOKIE = prefixed ? "__Secure-store_login" : "store_login";

export const LOGIN_TRANSACTION_TTL_SECONDS = 600;

const signature = (value: string, secret: string) => createHmac("sha256", secret).update(value).digest("base64url");

/** `<value>.<HMAC-SHA256>`: a cookie whose value was not issued by the store is rejected before any lookup. */
export function signValue(value: string, secret: string): string {
  return `${value}.${signature(value, secret)}`;
}

/** The value of a cookie signed by {@link signValue}, or null when it is missing, malformed or forged. */
export function readSignedValue(signed: string | undefined, secret: string): string | null {
  const parts = signed?.split(".");
  if (!parts || parts.length !== 2 || parts[0] === "" || parts[1] === "") {
    return null;
  }
  const [value, given] = parts;
  const expected = Buffer.from(signature(value, secret));
  const actual = Buffer.from(given);
  return actual.length === expected.length && timingSafeEqual(actual, expected) ? value : null;
}

/** `HttpOnly`, `SameSite=Lax`, `Path=/`; `Secure` everywhere except a local store. */
export function cookieOptions(storeUrl: string) {
  return {
    httpOnly: true,
    sameSite: "lax",
    path: "/",
    secure: isSecure(storeUrl),
  } as const;
}

/** The login cookie lives as long as the transaction and is sent only to the callback. */
export function loginCookieOptions(storeUrl: string) {
  return { ...cookieOptions(storeUrl), path: "/auth/callback", maxAge: LOGIN_TRANSACTION_TTL_SECONDS } as const;
}

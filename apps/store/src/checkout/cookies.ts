import type { NextResponse } from "next/server";
import { cookieOptions, hostCookie, readSignedValue, signValue } from "@/auth/cookies";

/**
 * Holds what the confirmation page shows of the order just placed, signed like `store_cart` (the signature proves the
 * store issued it; it does not hide it). The guest has no other way to read the order (decision P7).
 */
export const CONFIRMATION_COOKIE = hostCookie("store_order_confirmation");
export const CONFIRMATION_COOKIE_MAX_AGE_SECONDS = 60 * 60;

/**
 * Copied from the `OrderView` of the API; nothing here is computed by the store. `orderId` and `accessToken` are how the
 * BFF reaches the order afterwards (starting a payment, reading its status): a guest has the token, a customer
 * `accessToken: null` and the session. The cookie is `HttpOnly`, so the token never reaches a script of the page.
 */
export type OrderConfirmation = {
  orderId: string;
  number: string;
  email: string;
  totalGross: number;
  currency: string;
  accessToken: string | null;
};

// The JSON goes in base64url: a signed value is `<value>.<signature>`, and an e-mail address has dots.
const encode = (confirmation: OrderConfirmation) => Buffer.from(JSON.stringify(confirmation)).toString("base64url");

function decode(value: string): OrderConfirmation | null {
  try {
    const data: unknown = JSON.parse(Buffer.from(value, "base64url").toString("utf8"));
    if (typeof data !== "object" || data === null) return null;
    const { orderId, number, email, totalGross, currency, accessToken } = data as Record<string, unknown>;
    if (
      typeof orderId !== "string" ||
      typeof number !== "string" ||
      typeof email !== "string" ||
      !Number.isInteger(totalGross) ||
      typeof currency !== "string" ||
      (accessToken !== null && typeof accessToken !== "string")
    ) {
      return null;
    }
    return { orderId, number, email, totalGross: totalGross as number, currency, accessToken };
  } catch {
    return null;
  }
}

export function setOrderConfirmation(response: NextResponse, confirmation: OrderConfirmation, config: { storeUrl: string; sessionSecret: string }) {
  response.cookies.set(CONFIRMATION_COOKIE, signValue(encode(confirmation), config.sessionSecret), {
    ...cookieOptions(config.storeUrl),
    maxAge: CONFIRMATION_COOKIE_MAX_AGE_SECONDS,
  });
}

/** Deletes the confirmation, e.g. at logout: it holds the e-mail address of the order. */
export function clearOrderConfirmation(response: NextResponse, storeUrl: string) {
  response.cookies.set(CONFIRMATION_COOKIE, "", { ...cookieOptions(storeUrl), maxAge: 0 });
}

/** The confirmation of a `store_order_confirmation` cookie, or null when it is missing, forged or malformed. */
export function readOrderConfirmation(signed: string | undefined, secret: string): OrderConfirmation | null {
  const value = readSignedValue(signed, secret);
  return value === null ? null : decode(value);
}

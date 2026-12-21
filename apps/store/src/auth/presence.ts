import type { NextRequest, NextResponse } from "next/server";
import { PRESENCE_NAME } from "@/lib/presence-marker";
import { hostCookie, cookieOptions } from "./cookies";

/**
 * The presence marker (`src/lib/presence-marker.ts`): readable by the page script, so unlike the cart and the session
 * cookie it is not `HttpOnly`. It lives as long as a guest cart cookie and is renewed with it.
 */
export const PRESENCE_COOKIE = hostCookie(PRESENCE_NAME);
const PRESENCE_MAX_AGE_SECONDS = 30 * 24 * 60 * 60;

const options = (storeUrl: string) => ({ ...cookieOptions(storeUrl), httpOnly: false, maxAge: PRESENCE_MAX_AGE_SECONDS }) as const;

export function setPresence(response: NextResponse, storeUrl: string) {
  response.cookies.set(PRESENCE_COOKIE, "1", options(storeUrl));
}

export function clearPresence(response: NextResponse, storeUrl: string) {
  response.cookies.set(PRESENCE_COOKIE, "", { ...options(storeUrl), maxAge: 0 });
}

export type PresenceChange = "set" | "clear" | undefined;

/**
 * What to do with the marker of a request that settled whether the browser has a cart or a session after this answer:
 * set it when it has either one and the marker is missing (or `renew`: the summary, which the header asks for on every
 * page while the marker is there, so the marker lasts as long as the cookies it stands for), remove it when it has
 * neither. A marker already right is left alone.
 */
export function presenceChange(request: NextRequest, present: boolean, renew = false): PresenceChange {
  const has = request.cookies.has(PRESENCE_COOKIE);
  if (present) {
    return !has || renew ? "set" : undefined;
  }
  return has ? "clear" : undefined;
}

export function applyPresence(response: NextResponse, change: PresenceChange, storeUrl: string) {
  if (change === "set") {
    setPresence(response, storeUrl);
  } else if (change === "clear") {
    clearPresence(response, storeUrl);
  }
}

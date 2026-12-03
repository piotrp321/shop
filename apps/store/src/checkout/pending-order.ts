import type { PlaceOrderInput } from "@/api/client";

/**
 * An order attempt whose result is uncertain (a network error, 403, 5xx, an answer without the order): the key and the
 * exact request it was sent with. A retry sends both again, so the API answers the order it placed or places it, never
 * a second one.
 */
export type PendingOrder = { key: string; input: PlaceOrderInput };

/** The one entry of the session storage of the tab; it holds the data of the form only, no token. */
export const PENDING_ORDER_STORAGE_KEY = "store-checkout-pending-order";

/** The texts of the request the page shows again; an entry without them is not an attempt of this page. */
const REQUIRED = ["fullName", "phone", "street", "postalCode", "city", "deliveryMethodId", "provider", "buyer"] as const;
const OPTIONAL = ["email", "discountCode"] as const;

/**
 * The attempt kept for this tab, so that it survives a reload of the page. Without storage (blocked, a private window)
 * or with an entry that is not one, none: the attempt then lives in the page only.
 */
export function readPendingOrder(): PendingOrder | null {
  try {
    const raw = window.sessionStorage.getItem(PENDING_ORDER_STORAGE_KEY);
    if (raw === null) return null;
    const value: unknown = JSON.parse(raw);
    if (typeof value !== "object" || value === null) return null;
    const { key, input } = value as Record<string, unknown>;
    if (typeof key !== "string" || typeof input !== "object" || input === null) return null;
    const fields = input as Record<string, unknown>;
    if (!REQUIRED.every((name) => typeof fields[name] === "string")) return null;
    if (!OPTIONAL.every((name) => fields[name] === undefined || typeof fields[name] === "string")) return null;
    return { key, input: input as PlaceOrderInput };
  } catch {
    return null;
  }
}

export function savePendingOrder(order: PendingOrder): void {
  try {
    window.sessionStorage.setItem(PENDING_ORDER_STORAGE_KEY, JSON.stringify(order));
  } catch {
    // Without storage the attempt is kept by the page only.
  }
}

export function clearPendingOrder(): void {
  try {
    window.sessionStorage.removeItem(PENDING_ORDER_STORAGE_KEY);
  } catch {
    // Nothing was kept.
  }
}

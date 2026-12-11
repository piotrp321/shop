import type { PickupPoint, PlaceOrderInput } from "@/api/client";

/**
 * An order attempt whose result is uncertain (a network error, 403, 5xx, an answer without the order): the key and the
 * exact request it was sent with. A retry sends both again, so the API answers the order it placed or places it, never
 * a second one.
 */
export type PendingOrder = { key: string; input: PlaceOrderInput; pickupPoint?: PickupPoint };

/** The one entry of the session storage of the tab; it holds the data of the form only, no token. */
export const PENDING_ORDER_STORAGE_KEY = "store-checkout-pending-order";

/** The texts of the request the page shows again; an entry without them is not an attempt of this page. */
const REQUIRED = ["fullName", "phone", "deliveryMethodId", "provider", "buyer"] as const;
const OPTIONAL = ["email", "discountCode", "street", "postalCode", "city", "pickupPointId"] as const;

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
    if (fields.billingDetails !== undefined && !isBillingDetails(fields.billingDetails)) return null;
    if (fields.saveAddress !== undefined && typeof fields.saveAddress !== "boolean") return null;
    // An address or a pickup point, the point with what the page showed of it.
    const point = (value as Record<string, unknown>).pickupPoint;
    if (fields.pickupPointId === undefined) {
      if (typeof fields.street !== "string" || typeof fields.postalCode !== "string" || typeof fields.city !== "string") return null;
      return { key, input: input as PlaceOrderInput };
    }
    if (!isPickupPoint(point, fields.pickupPointId)) return null;
    return { key, input: input as PlaceOrderInput, pickupPoint: point };
  } catch {
    return null;
  }
}

/** The other details for the invoice as the page sends them: a type and texts, a NIP only when given. */
function isBillingDetails(value: unknown): boolean {
  if (typeof value !== "object" || value === null) return false;
  const fields = value as Record<string, unknown>;
  return (
    (fields.type === "company" || fields.type === "person") &&
    BILLING_TEXTS.every((name) => typeof fields[name] === "string") &&
    (fields.nip === undefined || typeof fields.nip === "string")
  );
}

function isPickupPoint(value: unknown, id: unknown): value is PickupPoint {
  if (typeof value !== "object" || value === null) return false;
  const point = value as Record<string, unknown>;
  return point.id === id && ["code", "name", "street", "postalCode", "city", "openingHours"].every((name) => typeof point[name] === "string");
}

const BILLING_TEXTS = ["name", "street", "postalCode", "city"] as const;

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

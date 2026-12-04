import type { ApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { type Refusal, refusalOf } from "./api";

export type PaymentProvider = components["schemas"]["PaymentProvider"];
export type PaymentView = components["schemas"]["PaymentView"];
export type PaymentStatusView = components["schemas"]["PaymentStatusView"];

// Payments are personal and change under the customer's eyes: never served from a fetch cache (the list of providers
// is kept by `listPaymentProviders` itself).
const init = { cache: "no-store" } as const;

/** How long a list of providers read from the API is reused: it comes from the code of the API, so it changes with a deployment only. */
const PROVIDERS_TTL_MS = 5 * 60_000;
let knownProviders: { providers: PaymentProvider[]; readAt: number } | null = null;

/** Forgets the list kept by `listPaymentProviders` (tests). */
export function forgetPaymentProviders(): void {
  knownProviders = null;
}

/**
 * `GET /api/v1/payment-providers`: the providers a customer can choose; null when the API cannot tell. A list the API
 * gave is kept in the process for five minutes, so the checkout does not ask the API for it with every order; a failure
 * and an empty list are never kept.
 */
export async function listPaymentProviders(client: ApiClient): Promise<PaymentProvider[] | null> {
  if (knownProviders !== null && Date.now() - knownProviders.readAt < PROVIDERS_TTL_MS) {
    return knownProviders.providers;
  }
  try {
    const { data } = await client.GET("/api/v1/payment-providers", init);
    if (!Array.isArray(data)) {
      return null;
    }
    // An empty list is an API that cannot take a payment now: asked again with the next order.
    if (data.length > 0) {
      knownProviders = { providers: data, readAt: Date.now() };
    }
    return data;
  } catch {
    return null;
  }
}

/** A payment (201 started, 200 repeated request), or the status, `type`, `detail` and `violations` of a refusal. */
export type PaymentStartAnswer = { ok: true; status: number; data: PaymentView } | Refusal;

type Answer<T> = { data?: T; error?: unknown; response: Response };

function started({ data, error, response }: Answer<PaymentView>): PaymentStartAnswer {
  return data !== undefined ? { ok: true, status: response.status, data } : refusalOf(error, response);
}

/** `POST /api/v1/orders/{orderId}/payments`: the payment of an order of a guest, who proves it with the access token. */
export async function startGuestPayment(
  client: ApiClient,
  orderId: string,
  accessToken: string,
  idempotencyKey: string,
  provider: string,
): Promise<PaymentStartAnswer> {
  return started(
    await client.POST("/api/v1/orders/{orderId}/payments", {
      ...init,
      params: { path: { orderId }, header: { "Idempotency-Key": idempotencyKey, "Order-Access-Token": accessToken } },
      body: { provider: provider as components["schemas"]["StartPaymentRequest"]["provider"] },
    }),
  );
}

/** `POST /api/v1/me/orders/{orderId}/payments`: the payment of an order of the customer whose token the client carries. */
export async function startCustomerPayment(client: ApiClient, orderId: string, idempotencyKey: string, provider: string): Promise<PaymentStartAnswer> {
  return started(
    await client.POST("/api/v1/me/orders/{orderId}/payments", {
      ...init,
      params: { path: { orderId }, header: { "Idempotency-Key": idempotencyKey } },
      body: { provider: provider as components["schemas"]["StartPaymentRequest"]["provider"] },
    }),
  );
}

export type PaymentStatusAnswer = { ok: true; data: PaymentStatusView } | Refusal;

function read({ data, error, response }: Answer<PaymentStatusView>): PaymentStatusAnswer {
  return data !== undefined ? { ok: true, data } : refusalOf(error, response);
}

/** `GET /api/v1/orders/{orderId}/payment`: the status of the order of a guest. */
export async function readGuestPaymentStatus(client: ApiClient, orderId: string, accessToken: string): Promise<PaymentStatusAnswer> {
  return read(
    await client.GET("/api/v1/orders/{orderId}/payment", {
      ...init,
      params: { path: { orderId }, header: { "Order-Access-Token": accessToken } },
    }),
  );
}

/** `GET /api/v1/me/orders/{orderId}/payment`: the status of the order of the customer whose token the client carries. */
export async function readCustomerPaymentStatus(client: ApiClient, orderId: string): Promise<PaymentStatusAnswer> {
  return read(await client.GET("/api/v1/me/orders/{orderId}/payment", { ...init, params: { path: { orderId } } }));
}

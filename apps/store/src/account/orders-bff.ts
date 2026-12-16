import { type NextRequest, NextResponse } from "next/server";
import type { ApiClient } from "@/api/client";
import { readSignedValue, SESSION_COOKIE } from "@/auth/cookies";
import type { AuthDeps } from "@/auth/deps";
import { clearSessionCookie, json, logFailure, noStore } from "@/auth/responses";
import { isUuid } from "@/cart/cookies";

export const ORDER_NOT_FOUND = "Nie znaleźliśmy zamówienia.";

/** What the history BFF needs of the auth dependencies. */
export type AccountDeps = Pick<AuthDeps, "config" | "sessions" | "freshAccessToken" | "api">;

/**
 * The answer of a call: `unauthorized` ends the session, `unavailable` is the generic 503, `answer` goes to the browser
 * as it is (a `null` body is an empty one), `file` is a download.
 */
export type Outcome =
  | { kind: "ok"; body: unknown }
  | { kind: "answer"; status: number; body: unknown }
  | { kind: "file"; response: NextResponse }
  | { kind: "rate_limited"; detail?: string; retryAfter: string | null }
  | { kind: "not_found"; detail?: string }
  | { kind: "bad_request" }
  | { kind: "unauthorized" }
  | { kind: "unavailable" };

/**
 * Runs `read` with the API client of the signed-in customer. No session cookie or a forged one is a 401 (the forged
 * one is cleared); a session whose token cannot be refreshed or that the API refuses ends, with a 401. A failure
 * (API, Redis, Keycloak: nothing says the session is bad) is a 503 that keeps the session. Bodies carry no tokens.
 */
export async function withSession(
  request: NextRequest,
  deps: AccountDeps,
  read: (api: ApiClient) => Promise<Outcome>,
  failure = "The order history cannot be read",
): Promise<Response> {
  const cookie = request.cookies.get(SESSION_COOKIE)?.value;
  if (cookie === undefined) {
    return json({}, 401);
  }
  const sessionId = readSignedValue(cookie, deps.config.sessionSecret);
  if (sessionId === null) {
    return clearSessionCookie(json({}, 401), deps.config.storeUrl);
  }

  const endSession = async () => {
    await deps.sessions.delete(sessionId);
    return clearSessionCookie(json({}, 401), deps.config.storeUrl);
  };
  try {
    const accessToken = await deps.freshAccessToken(sessionId);
    if (accessToken === null) {
      return await endSession();
    }
    const outcome = await read(deps.api(accessToken));
    return outcome.kind === "unauthorized" ? await endSession() : outcomeResponse(outcome);
  } catch (error) {
    logFailure(failure, error);
    return json({}, 503);
  }
}

/**
 * The answer of the BFF to an outcome. `unauthorized` is a 503 here: only a call with the session of a customer ends it
 * (`withSession`); without one a 401 of the API is a bug of the store.
 */
export function outcomeResponse(outcome: Outcome): Response {
  switch (outcome.kind) {
    case "ok":
      return json(outcome.body);
    case "answer":
      return outcome.body === null ? noStore(new Response(null, { status: outcome.status })) : json(outcome.body, outcome.status);
    case "file":
      return noStore(outcome.response);
    case "rate_limited": {
      const response = json(outcome.detail === undefined ? {} : { detail: outcome.detail }, 429);
      if (outcome.retryAfter !== null) {
        response.headers.set("Retry-After", outcome.retryAfter);
      }
      return response;
    }
    case "not_found":
      return json({ detail: outcome.detail ?? ORDER_NOT_FOUND }, 404);
    case "bad_request":
      return json({}, 400);
    case "unauthorized":
    case "unavailable":
      return json({}, 503);
  }
}

function answerOf(status: number, body: unknown, isExpected: (body: unknown) => boolean, what: string): Outcome {
  if (status === 200 && isExpected(body)) {
    return { kind: "ok", body };
  }
  switch (status) {
    case 401:
      return { kind: "unauthorized" };
    case 404:
      return { kind: "not_found" };
    case 400:
      return { kind: "bad_request" };
  }
  // Includes a 200 with an unexpected body.
  console.error(`The API answered ${status} to the read of ${what}.`);
  return { kind: "unavailable" };
}

const isPage = (body: unknown) => typeof body === "object" && body !== null && Array.isArray((body as { items?: unknown }).items);
const isOrder = (body: unknown) =>
  typeof body === "object" && body !== null && typeof (body as { orderId?: unknown }).orderId === "string" && Array.isArray((body as { lines?: unknown }).lines);

/**
 * `GET /api/account/orders?after=`: a page of the history of the signed-in customer (`GET /api/v1/me/orders`, the
 * page size of the API). Only the cursor of the query goes on; the customer is the one of the token. 200 with the page
 * as the API gives it, 400 for a cursor the API refuses, 401 without a session, 503 for the rest.
 */
export function runOrderList(request: NextRequest, deps: AccountDeps): Promise<Response> {
  const after = request.nextUrl.searchParams.get("after");
  return withSession(request, deps, async (api) => {
    const { data, response } = await api.GET("/api/v1/me/orders", { params: { query: after === null ? {} : { after } } });
    return answerOf(response.status, data, isPage, "the order list");
  });
}

/**
 * `GET /api/account/orders/{orderId}`: an order of the signed-in customer. 404 for an id that is no UUID (the API is
 * not asked) and for any order the API does not give this customer (unknown, another customer's, a guest's).
 */
export function runOrderRead(request: NextRequest, deps: AccountDeps, orderId: string): Promise<Response> {
  return withSession(request, deps, async (api) => {
    if (!isUuid(orderId)) {
      return { kind: "not_found" };
    }
    const { data, response } = await api.GET("/api/v1/me/orders/{orderId}", { params: { path: { orderId } } });
    return answerOf(response.status, data, isOrder, "an order");
  });
}

const isInvoiceList = (body: unknown) => Array.isArray(body);

/**
 * `GET /api/account/orders/{orderId}/invoices`: the invoices and corrections of an order of the signed-in customer
 * (`GET /api/v1/me/orders/{orderId}/invoices`), oldest first. The API answers an empty list for an order that is not
 * the customer's or has no document, so an id that is no UUID is an empty list too (the API is not asked).
 */
export function runOrderInvoices(request: NextRequest, deps: AccountDeps, orderId: string): Promise<Response> {
  return withSession(request, deps, async (api) => {
    if (!isUuid(orderId)) {
      return { kind: "ok", body: [] };
    }
    const { data, response } = await api.GET("/api/v1/me/orders/{orderId}/invoices", { params: { path: { orderId } } });
    return answerOf(response.status, data, isInvoiceList, "the invoices of an order");
  }, "The invoices of an order cannot be read");
}

export const INVOICE_NOT_FOUND = "Nie ma takiego dokumentu.";

// What the file name of the API may be: the number of the document with dashes (FV-1-12-2026.pdf).
const PDF_FILE_NAME = /^[A-Za-z0-9-]{1,64}\.pdf$/;

/**
 * `GET /api/account/invoices/{invoiceId}/pdf`: the PDF of a document of the signed-in customer
 * (`GET /api/v1/me/invoices/{invoiceId}/pdf`), passed on as a download with its file name. 404 with one text for an
 * id that is no UUID (the API is not asked) and any document the API does not give this customer; 429 with the
 * `detail` and `Retry-After` of the rate limit of the API; 401 ends the session; 503 for the rest.
 */
export function runInvoicePdf(request: NextRequest, deps: AccountDeps, invoiceId: string): Promise<Response> {
  return withSession(request, deps, async (api) => {
    if (!isUuid(invoiceId)) {
      return { kind: "not_found", detail: INVOICE_NOT_FOUND };
    }
    const { data, error, response } = await api.GET("/api/v1/me/invoices/{invoiceId}/pdf", {
      params: { path: { invoiceId } },
      parseAs: "arrayBuffer",
    });
    if (response.status === 200 && data instanceof ArrayBuffer && response.headers.get("content-type") === "application/pdf") {
      const fileName = /filename="?([^";]+)"?/.exec(response.headers.get("content-disposition") ?? "")?.[1] ?? "";
      return {
        kind: "file",
        response: new NextResponse(data, {
          headers: {
            "Content-Type": "application/pdf",
            "Content-Disposition": `attachment; filename="${PDF_FILE_NAME.test(fileName) ? fileName : "dokument.pdf"}"`,
          },
        }),
      };
    }
    if (response.status === 429) {
      const detail = (error as { detail?: unknown } | undefined)?.detail;
      return { kind: "rate_limited", detail: typeof detail === "string" ? detail : undefined, retryAfter: response.headers.get("retry-after") };
    }
    if (response.status === 404) {
      return { kind: "not_found", detail: INVOICE_NOT_FOUND };
    }
    return answerOf(response.status === 200 ? 502 : response.status, data, () => false, "the PDF of a document");
  }, "The PDF of a document cannot be read");
}

/** The header of the access token of an order of a guest, from the browser to this BFF as from the BFF to the API. */
export const ORDER_ACCESS_TOKEN_HEADER = "Order-Access-Token";

// The access token of the API is 43 characters of base64url; the bound only keeps junk away from the API.
const ACCESS_TOKEN = /^[A-Za-z0-9_-]{1,128}$/;

/** Whether a value has the form of an access token of a guest order; only such a value goes on to the API. */
export const isAccessToken = (value: string) => ACCESS_TOKEN.test(value);

/**
 * `GET /api/orders/{orderId}` with the header `Order-Access-Token`: the order of a guest, by the access token of the
 * link of the status page (`GET /api/v1/orders/{orderId}`). No session is used or needed. 404 with one text for an id
 * that is no UUID, a missing or malformed token (the API is not asked) and for any order the API does not give for
 * this token; 503 for the rest, also for a 401 of the API (no token of a session is sent, so it is a bug).
 */
export async function runGuestOrderRead(request: NextRequest, deps: Pick<AuthDeps, "api">, orderId: string): Promise<Response> {
  const accessToken = request.headers.get(ORDER_ACCESS_TOKEN_HEADER) ?? "";
  if (!isUuid(orderId) || !isAccessToken(accessToken)) {
    return json({ detail: ORDER_NOT_FOUND }, 404);
  }
  try {
    const { data, response } = await deps.api().GET("/api/v1/orders/{orderId}", {
      params: { path: { orderId }, header: { [ORDER_ACCESS_TOKEN_HEADER]: accessToken } },
    });
    const outcome = answerOf(response.status, data, isOrder, "an order of a guest");
    switch (outcome.kind) {
      case "ok":
        return json(outcome.body);
      case "not_found":
        return json({ detail: ORDER_NOT_FOUND }, 404);
      default:
        console.error(`The API answered ${response.status} to the read of an order of a guest.`);
        return json({}, 503);
    }
  } catch (error) {
    logFailure("The order of a guest cannot be read", error);
    return json({}, 503);
  }
}

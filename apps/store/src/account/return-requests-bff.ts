import type { NextRequest } from "next/server";
import type { ApiClient, ReturnRequestInput } from "@/api/client";
import type { AuthDeps } from "@/auth/deps";
import { json, logFailure } from "@/auth/responses";
import { invalidBody, readJsonObject, refuseForeignWrite } from "@/cart/bff";
import { isUuid } from "@/cart/cookies";
import { forwardingClientIp } from "@/checkout/client-ip";
import { type AccountDeps, ORDER_ACCESS_TOKEN_HEADER, ORDER_NOT_FOUND, type Outcome, withSession } from "./orders-bff";

/** The header of the key of a submission, from the browser to this BFF as from the BFF to the API. */
export const IDEMPOTENCY_KEY_HEADER = "Idempotency-Key";

// The rule of the API (1 to 100 letters, digits, ".", "_", ":", "-"); the BFF only keeps junk away from the API.
const IDEMPOTENCY_KEY = /^[A-Za-z0-9._:-]{1,100}$/;
const ACCESS_TOKEN = /^[A-Za-z0-9_-]{1,128}$/;

/** The fields of a submission; only these go on to the API. */
const FIELDS = ["kind", "reason", "description", "lines"] as const;

const isRequest = (body: unknown) =>
  typeof body === "object" && body !== null && typeof (body as { id?: unknown }).id === "string" && typeof (body as { number?: unknown }).number === "string";

/** The `type`, `detail` and `violations` of a problem of the API, nothing else of it. */
function problemOf(body: unknown): { type?: unknown; detail?: unknown; violations?: unknown } {
  if (typeof body !== "object" || body === null) {
    return {};
  }
  const { type, detail, violations } = body as { type?: unknown; detail?: unknown; violations?: unknown };
  return { type, detail, violations };
}

type Submit = (api: ApiClient, key: string, body: ReturnRequestInput) => Promise<{ data?: unknown; error?: unknown; response: Response }>;

/** What the API answered to a submission, for the browser: the request, or the problem with its status. */
async function submitted(api: ApiClient, key: string, body: ReturnRequestInput, submit: Submit): Promise<Outcome> {
  const { data, error, response } = await submit(api, key, body);
  const status = response.status;
  if ((status === 200 || status === 201) && isRequest(data)) {
    return { kind: "answer", status, body: data };
  }
  switch (status) {
    case 401:
      return { kind: "unauthorized" };
    case 404:
      return { kind: "not_found" };
    case 409:
    case 422:
      return { kind: "answer", status, body: problemOf(error) };
    case 429: {
      const detail = problemOf(error).detail;
      return { kind: "rate_limited", detail: typeof detail === "string" ? detail : undefined, retryAfter: response.headers.get("retry-after") };
    }
  }
  // Includes a 200 with an unexpected body and a 400 of a key the BFF let through (a bug of the store).
  console.error(`The API answered ${status} to the submission of a return request.`);
  return { kind: "unavailable" };
}

/**
 * The checks every submission passes before the API is asked: a same-origin JSON request (403), an order id that is a
 * UUID (404), a key of the API's form (400) and a JSON object (422). Only the fields of a submission go on; the API
 * judges them.
 */
async function readSubmission(request: NextRequest, storeUrl: string, orderId: string): Promise<Response | { key: string; body: ReturnRequestInput }> {
  const refused = refuseForeignWrite(request, storeUrl, true);
  if (refused) {
    return refused;
  }
  if (!isUuid(orderId)) {
    return json({ detail: ORDER_NOT_FOUND }, 404);
  }
  const key = request.headers.get(IDEMPOTENCY_KEY_HEADER) ?? "";
  if (!IDEMPOTENCY_KEY.test(key)) {
    return json({}, 400);
  }
  const body = await readJsonObject(request);
  if (body instanceof Response) {
    return body;
  }
  if (!body) {
    return invalidBody();
  }
  // The API validates every field; the types of the generated client do not hold for what the browser sent.
  return { key, body: Object.fromEntries(FIELDS.filter((field) => Object.hasOwn(body, field)).map((field) => [field, body[field]])) as never };
}

/**
 * `POST /api/account/orders/{orderId}/return-requests` with `Idempotency-Key`: a return or complaint request of an
 * order of the signed-in customer (`POST /api/v1/me/orders/{orderId}/return-requests`). 201 (200 for a repeated key)
 * with the request; 404 for an order the API does not give this customer; 409 and 422 with the `type`, `detail` and
 * `violations` of the API; 429 with its `detail` and `Retry-After`; 401 ends the session; 503 for the rest. The call
 * carries the address of the client (`forwardingClientIp`).
 */
export async function runCustomerReturnRequest(request: NextRequest, deps: AccountDeps, orderId: string): Promise<Response> {
  const submission = await readSubmission(request, deps.config.storeUrl, orderId);
  if (submission instanceof Response) {
    return submission;
  }
  return withSession(
    request,
    { ...deps, api: (accessToken) => forwardingClientIp(deps.api(accessToken), request) },
    (api) =>
      submitted(api, submission.key, submission.body, (client, key, body) =>
        client.POST("/api/v1/me/orders/{orderId}/return-requests", { params: { path: { orderId }, header: { [IDEMPOTENCY_KEY_HEADER]: key } }, body }),
      ),
    "A return request of a customer cannot be submitted",
  );
}

/**
 * `POST /api/orders/{orderId}/return-requests` with `Order-Access-Token` and `Idempotency-Key`: a return or complaint
 * request of an order of a guest (`POST /api/v1/orders/{orderId}/return-requests`), by the access token of the link of
 * its status page; no session is used. The answers of `runCustomerReturnRequest`, with one 404 also for a missing or
 * malformed token (the API is not asked) and a 503 for a 401 of the API (no token of a session is sent, so it is a bug).
 */
export async function runGuestReturnRequest(request: NextRequest, deps: Pick<AuthDeps, "api" | "config">, orderId: string): Promise<Response> {
  const accessToken = request.headers.get(ORDER_ACCESS_TOKEN_HEADER) ?? "";
  const submission = await readSubmission(request, deps.config.storeUrl, orderId);
  if (submission instanceof Response) {
    return submission;
  }
  if (!ACCESS_TOKEN.test(accessToken)) {
    return json({ detail: ORDER_NOT_FOUND }, 404);
  }
  try {
    const outcome = await submitted(forwardingClientIp(deps.api(), request), submission.key, submission.body, (client, key, body) =>
      client.POST("/api/v1/orders/{orderId}/return-requests", {
        params: { path: { orderId }, header: { [ORDER_ACCESS_TOKEN_HEADER]: accessToken, [IDEMPOTENCY_KEY_HEADER]: key } },
        body,
      }),
    );
    switch (outcome.kind) {
      case "answer":
        return json(outcome.body, outcome.status);
      case "not_found":
        return json({ detail: ORDER_NOT_FOUND }, 404);
      case "rate_limited": {
        const response = json(outcome.detail === undefined ? {} : { detail: outcome.detail }, 429);
        if (outcome.retryAfter !== null) response.headers.set("Retry-After", outcome.retryAfter);
        return response;
      }
      default:
        if (outcome.kind === "unauthorized") console.error("The API answered 401 to the submission of a return request of a guest.");
        return json({}, 503);
    }
  } catch (error) {
    logFailure("A return request of a guest cannot be submitted", error);
    return json({}, 503);
  }
}

import type { NextRequest } from "next/server";
import { type AccountDeps, type Outcome, withSession } from "@/account/orders-bff";
import { createCatalogClient } from "@/api/client";
import { SESSION_COOKIE } from "@/auth/cookies";
import { json, noStore } from "@/auth/responses";
import { invalidBody, readJsonObject, refuseForeignWrite } from "@/cart/bff";
import { isUuid } from "@/cart/cookies";
import { pickFields } from "@/checkout/api";
import { forwardingClientIp } from "@/lib/client-ip";

/** The fields of a review; only these go on to the API. */
const FIELDS = ["rating", "body"] as const;

const PRODUCT_NOT_FOUND = "Nie znaleźliśmy produktu.";

const isObject = (body: unknown): body is Record<string, unknown> => typeof body === "object" && body !== null;
const isOwnReview = (body: unknown) => isObject(body) && typeof body.rating === "number" && typeof body.status === "string";
const isOwnState = (body: unknown) => isObject(body) && typeof body.eligible === "boolean" && (body.review === null || isOwnReview(body.review));
const isPage = (body: unknown) => isObject(body) && Array.isArray(body.items) && isObject(body.summary);

/** The `type`, `detail` and `violations` of a problem of the API, nothing else of it. */
function problemOf(body: unknown): { type?: unknown; detail?: unknown; violations?: unknown } {
  if (!isObject(body)) {
    return {};
  }
  const { type, detail, violations } = body;
  return { type, detail, violations };
}

function outcomeOf(status: number, body: unknown, headers: Headers, isExpected: (body: unknown) => boolean, what: string): Outcome {
  if ((status === 200 || status === 201) && isExpected(body)) {
    return { kind: "answer", status, body };
  }
  switch (status) {
    case 401:
      return { kind: "unauthorized" };
    case 404:
      return { kind: "not_found", detail: PRODUCT_NOT_FOUND };
    case 400:
    case 409:
    case 422:
      return { kind: "answer", status, body: problemOf(body) };
    case 429: {
      const detail = problemOf(body).detail;
      return { kind: "rate_limited", detail: typeof detail === "string" ? detail : undefined, retryAfter: headers.get("retry-after") };
    }
  }
  // Includes a 200 with an unexpected body.
  console.error(`The API answered ${status} to ${what}.`);
  return { kind: "unavailable" };
}

/**
 * `GET /api/reviews/<productId>`: whether the signed-in customer may review the product and their review with its
 * status (`GET /api/v1/me/reviews/{productId}`). 200 with the state, 204 without a session cookie (a guest on every
 * product page is no error), 404 for an id that is no UUID or a product the API does not know, 401 for a session that
 * is over, 503 for the rest.
 */
export function runOwnReviewRead(request: NextRequest, deps: AccountDeps, productId: string): Promise<Response> {
  if (!isUuid(productId)) {
    return Promise.resolve(json({ detail: PRODUCT_NOT_FOUND }, 404));
  }
  if (request.cookies.get(SESSION_COOKIE) === undefined) {
    return Promise.resolve(noStore(new Response(null, { status: 204 })));
  }
  return withSession(
    request,
    deps,
    async (api) => {
      const { data, error, response } = await api.GET("/api/v1/me/reviews/{productId}", { params: { path: { productId } } });
      return outcomeOf(response.status, data ?? error, response.headers, isOwnState, "the read of the own review");
    },
    "The own review cannot be read",
  );
}

/**
 * `PUT /api/reviews/<productId>`: writes the review of the signed-in customer. Only a same-origin JSON request is taken
 * (403 otherwise) and only the rating and the text go on, with the address of the client (`forwardingClientIp`). 201
 * for the first review and 200 for a change, with the review as the API stored it; 409 with the `type` and `detail` of
 * the API (no right to review, the first review written twice at once), 400 and 422 with the `detail` and `violations` (or the
 * generic 422 for a body that is no JSON object), 429 with `Retry-After` over the limit of writes, 401 without
 * a session, 503 for the rest.
 */
export async function runOwnReviewWrite(request: NextRequest, deps: AccountDeps, productId: string): Promise<Response> {
  const refused = refuseForeignWrite(request, deps.config.storeUrl, true);
  if (refused) {
    return refused;
  }
  if (!isUuid(productId)) {
    return json({ detail: PRODUCT_NOT_FOUND }, 404);
  }
  const body = await readJsonObject(request);
  if (body instanceof Response) {
    return body;
  }
  if (!body) {
    return invalidBody();
  }
  const input = pickFields(body, FIELDS);
  const forwarding: AccountDeps = { ...deps, api: (accessToken) => forwardingClientIp(deps.api(accessToken), request) };
  return withSession(
    request,
    forwarding,
    async (api) => {
      // The API validates every field; the types of the generated client do not hold for what the browser sent.
      const { data, error, response } = await api.PUT("/api/v1/me/reviews/{productId}", { params: { path: { productId } }, body: input as never });
      return outcomeOf(response.status, data ?? error, response.headers, isOwnReview, "the write of a review");
    },
    "The review cannot be written",
  );
}

/**
 * `GET /api/products/<productId>/reviews?page=`: a further page of the published reviews of a product for „Pokaż więcej
 * opinii”, read like the first one through Varnish (`API_CATALOG_URL`); no session. Only the page number goes on. 200
 * with the page as the API gives it, 400 for a page the API refuses, 404 for an id that is no UUID, 503 for the rest.
 */
export async function runPublishedReviewsRead(request: NextRequest, productId: string): Promise<Response> {
  if (!isUuid(productId)) {
    return json({ detail: PRODUCT_NOT_FOUND }, 404);
  }
  const page = request.nextUrl.searchParams.get("page");
  if (page === null || !/^[1-9][0-9]{0,2}$/.test(page)) {
    return json({}, 400);
  }
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    console.error("API_CATALOG_URL is not set.");
    return json({}, 503);
  }
  try {
    const api = createCatalogClient(baseUrl);
    const { data, response } = await api.GET("/api/v1/products/{productId}/reviews", { params: { path: { productId }, query: { page: Number(page) } } });
    if (response.status === 200 && isPage(data)) {
      return json(data);
    }
    if (response.status === 400) {
      return json({}, 400);
    }
    console.error(`The API answered ${response.status} to the read of a page of reviews.`);
  } catch (error) {
    console.error(`The page of reviews cannot be read: ${error instanceof Error ? error.name : typeof error}`);
  }
  return json({}, 503);
}

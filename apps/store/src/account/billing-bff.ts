import type { NextRequest } from "next/server";
import { type AccountDeps, type Outcome, withSession } from "@/account/orders-bff";
import { invalidBody, readJsonObject, refuseForeignWrite } from "@/cart/bff";

const PATH = "/api/v1/me/billing-details";

/** The fields of the remembered billing details; only these go on to the API. */
const FIELDS = ["type", "name", "nip", "street", "postalCode", "city"] as const;

const isDetails = (body: unknown) =>
  typeof body === "object" && body !== null && typeof (body as { type?: unknown }).type === "string" && typeof (body as { name?: unknown }).name === "string";

/** The `detail` and `violations` of a problem of the API, nothing else of it. */
function problemOf(body: unknown): { detail?: unknown; violations?: unknown } {
  if (typeof body !== "object" || body === null) {
    return {};
  }
  const { detail, violations } = body as { detail?: unknown; violations?: unknown };
  return { detail, violations };
}

function outcomeOf(status: number, body: unknown, what: string): Outcome {
  if (status === 200 && isDetails(body)) {
    return { kind: "ok", body };
  }
  if (status === 401) {
    return { kind: "unauthorized" };
  }
  if (status === 404 || status === 422) {
    return { kind: "answer", status, body: problemOf(body) };
  }
  // Includes a 200 with an unexpected body.
  console.error(`The API answered ${status} to ${what}.`);
  return { kind: "unavailable" };
}

/**
 * `GET /api/account/billing-details`: the remembered billing details of the signed-in customer
 * (`GET /api/v1/me/billing-details`). 200 with the details, 404 with the `detail` of the API when there are none,
 * 401 without a session, 503 for the rest.
 */
export function runBillingDetailsRead(request: NextRequest, deps: AccountDeps): Promise<Response> {
  return withSession(
    request,
    deps,
    async (api) => {
      const { data, error, response } = await api.GET(PATH);
      return outcomeOf(response.status, data ?? error, "the read of the billing details");
    },
    "The billing details cannot be read",
  );
}

/**
 * `PUT /api/account/billing-details`: saves the billing details of the signed-in customer. Only a same-origin JSON
 * request is taken (403 otherwise) and only the fields of the details go on; 200 with the saved details, 422 with the
 * `detail` and `violations` of the API (or the generic 422 for a body that is no JSON object).
 */
export async function runBillingDetailsChange(request: NextRequest, deps: AccountDeps): Promise<Response> {
  const refused = refuseForeignWrite(request, deps.config.storeUrl, true);
  if (refused) {
    return refused;
  }
  const body = await readJsonObject(request);
  if (body instanceof Response) {
    return body;
  }
  if (!body) {
    return invalidBody();
  }
  const input = Object.fromEntries(FIELDS.filter((field) => Object.hasOwn(body, field)).map((field) => [field, body[field]]));
  return withSession(
    request,
    deps,
    async (api) => {
      // The API validates every field; the types of the generated client do not hold for what the browser sent.
      const { data, error, response } = await api.PUT(PATH, { body: input as never });
      return outcomeOf(response.status, data ?? error, "the change of the billing details");
    },
    "The billing details cannot be saved",
  );
}

/** `DELETE /api/account/billing-details`: forgets the billing details of the signed-in customer, 204 (also when none). */
export function runBillingDetailsRemove(request: NextRequest, deps: AccountDeps): Promise<Response> {
  const refused = refuseForeignWrite(request, deps.config.storeUrl, false);
  if (refused) {
    return Promise.resolve(refused);
  }
  return withSession(
    request,
    deps,
    async (api) => {
      const { response } = await api.DELETE(PATH);
      if (response.status === 204) {
        return { kind: "answer", status: 204, body: null };
      }
      return outcomeOf(response.status, null, "the removal of the billing details");
    },
    "The billing details cannot be removed",
  );
}

import type { NextRequest } from "next/server";
import { type AccountDeps, type Outcome, withSession } from "@/account/orders-bff";
import { invalidBody, readJsonObject, refuseForeignWrite } from "@/cart/bff";
import { json } from "@/auth/responses";
import { isUuid } from "@/cart/cookies";

const PATH = "/api/v1/me/addresses";

/** The fields of an address; only these go on to the API. */
const FIELDS = ["fullName", "phone", "street", "postalCode", "city"] as const;

const isBook = (body: unknown) => typeof body === "object" && body !== null && Array.isArray((body as { items?: unknown }).items);

/** The `detail` and `violations` of a problem of the API, nothing else of it. */
function problemOf(body: unknown): { detail?: unknown; violations?: unknown } {
  if (typeof body !== "object" || body === null) {
    return {};
  }
  const { detail, violations } = body as { detail?: unknown; violations?: unknown };
  return { detail, violations };
}

function outcomeOf(status: number, body: unknown, what: string): Outcome {
  if ((status === 200 || status === 201) && isBook(body)) {
    return status === 200 ? { kind: "ok", body } : { kind: "answer", status, body };
  }
  if (status === 401) {
    return { kind: "unauthorized" };
  }
  if (status === 404 || status === 409 || status === 422) {
    return { kind: "answer", status, body: problemOf(body) };
  }
  // Includes a 200 with an unexpected body.
  console.error(`The API answered ${status} to ${what}.`);
  return { kind: "unavailable" };
}

/** The fields of the address of a same-origin JSON request, or the answer refusing it. */
async function addressBody(request: NextRequest, deps: AccountDeps): Promise<Record<string, unknown> | Response> {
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
  return Object.fromEntries(FIELDS.filter((field) => Object.hasOwn(body, field)).map((field) => [field, body[field]]));
}

const notFound = () => json({ detail: "Nie znaleziono adresu." }, 404);

/**
 * `GET /api/account/addresses`: the address book of the signed-in customer (`GET /api/v1/me/addresses`), the default
 * address first. 200 with `items`, 401 without a session, 503 for the rest.
 */
export function runAddressesRead(request: NextRequest, deps: AccountDeps): Promise<Response> {
  return withSession(
    request,
    deps,
    async (api) => {
      const { data, error, response } = await api.GET(PATH);
      return outcomeOf(response.status, data ?? error, "the read of the addresses");
    },
    "The addresses cannot be read",
  );
}

/**
 * `POST /api/account/addresses`: adds an address. Only a same-origin JSON request (403 otherwise) and only the fields
 * of an address go on; 201 with the book, 409 for a full book and 422 with the `detail` and `violations` of the API.
 */
export async function runAddressAdd(request: NextRequest, deps: AccountDeps): Promise<Response> {
  const input = await addressBody(request, deps);
  if (input instanceof Response) {
    return input;
  }
  return withSession(
    request,
    deps,
    async (api) => {
      // The API validates every field; the types of the generated client do not hold for what the browser sent.
      const { data, error, response } = await api.POST(PATH, { body: input as never });
      return outcomeOf(response.status, data ?? error, "the addition of an address");
    },
    "The address cannot be added",
  );
}

/** `PUT /api/account/addresses/{id}`: changes an address, as `runAddressAdd`, 200 with the book, 404 for an unknown one. */
export async function runAddressChange(request: NextRequest, deps: AccountDeps, addressId: string): Promise<Response> {
  const input = await addressBody(request, deps);
  if (input instanceof Response) {
    return input;
  }
  if (!isUuid(addressId)) {
    return notFound();
  }
  return withSession(
    request,
    deps,
    async (api) => {
      const { data, error, response } = await api.PUT(`${PATH}/{addressId}`, { params: { path: { addressId } }, body: input as never });
      return outcomeOf(response.status, data ?? error, "the change of an address");
    },
    "The address cannot be changed",
  );
}

/** `DELETE /api/account/addresses/{id}`: removes an address, 200 with the book left, 404 for an unknown one. */
export function runAddressRemove(request: NextRequest, deps: AccountDeps, addressId: string): Promise<Response> {
  return runAddressAction(request, deps, addressId, "remove");
}

/** `PUT /api/account/addresses/{id}/default`: makes an address the default one, 200 with the book. */
export function runAddressMakeDefault(request: NextRequest, deps: AccountDeps, addressId: string): Promise<Response> {
  return runAddressAction(request, deps, addressId, "default");
}

async function runAddressAction(request: NextRequest, deps: AccountDeps, addressId: string, action: "remove" | "default"): Promise<Response> {
  const refused = refuseForeignWrite(request, deps.config.storeUrl, false);
  if (refused) {
    return refused;
  }
  if (!isUuid(addressId)) {
    return notFound();
  }
  return withSession(
    request,
    deps,
    async (api) => {
      const params = { params: { path: { addressId } } };
      const { data, error, response } =
        action === "remove" ? await api.DELETE(`${PATH}/{addressId}`, params) : await api.PUT(`${PATH}/{addressId}/default`, params);
      return outcomeOf(response.status, data ?? error, action === "remove" ? "the removal of an address" : "the choice of the default address");
    },
    action === "remove" ? "The address cannot be removed" : "The default address cannot be chosen",
  );
}

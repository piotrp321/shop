import type { NextRequest } from "next/server";
import { type AccountDeps, type Outcome, withSession } from "@/account/orders-bff";
import { CATALOG_READ_TIMEOUT_MS, createApiClient } from "@/api/client";
import { json } from "@/auth/responses";
import { invalidBody, readJsonObject, refuseForeignWrite } from "@/cart/bff";
import { isUuid } from "@/cart/cookies";
import { isProductOffer } from "@/catalog/listing-contract";
import { WISHLIST_LIMIT } from "./limit";

/** Products of one read of the tiles (`GetProductTiles::MAX_PRODUCTS`). */
export const WISHLIST_PAGE = 48;

/** 500 ids of 36 characters with their quotes and commas, with room. */
const MERGE_BODY_BYTES = 24 * 1024;

const PATH = "/api/v1/me/wishlist";

const isList = (body: unknown) => typeof body === "object" && body !== null && Array.isArray((body as { productIds?: unknown }).productIds);

/** The `type` and `detail` of a problem of the API, nothing else of it. */
function problemOf(body: unknown): { type?: unknown; detail?: unknown } {
  if (typeof body !== "object" || body === null) {
    return {};
  }
  const { type, detail } = body as { type?: unknown; detail?: unknown };
  return { type, detail };
}

function outcomeOf(status: number, body: unknown, what: string): Outcome {
  if (status === 200 && isList(body)) {
    return { kind: "ok", body };
  }
  if (status === 401) {
    return { kind: "unauthorized" };
  }
  if (status === 409 || status === 422) {
    return { kind: "answer", status, body: problemOf(body) };
  }
  // Includes a 200 with an unexpected body.
  console.error(`The API answered ${status} to ${what}.`);
  return { kind: "unavailable" };
}

/** `GET /api/account/wishlist`: the favourites of the signed-in customer (product ids, the newest first). 401 without a session. */
export function runWishlistRead(request: NextRequest, deps: AccountDeps): Promise<Response> {
  return withSession(
    request,
    deps,
    async (api) => {
      const { data, error, response } = await api.GET(PATH);
      return outcomeOf(response.status, data ?? error, "the read of the favourites");
    },
    "The favourites cannot be read",
  );
}

/** `PUT` (add) and `DELETE` (remove) `/api/account/wishlist/{productId}`: 200 with the list, 409 for a full list, 404 for an id that is no UUID. */
export async function runWishlistChange(request: NextRequest, deps: AccountDeps, productId: string, action: "add" | "remove"): Promise<Response> {
  const refused = refuseForeignWrite(request, deps.config.storeUrl, false);
  if (refused) {
    return refused;
  }
  if (!isUuid(productId)) {
    return json({ detail: "Nie znaleźliśmy produktu." }, 404);
  }
  return withSession(
    request,
    deps,
    async (api) => {
      const params = { params: { path: { productId } } };
      const { data, error, response } =
        action === "add" ? await api.PUT(`${PATH}/{productId}`, params) : await api.DELETE(`${PATH}/{productId}`, params);
      return outcomeOf(response.status, data ?? error, action === "add" ? "the addition to the favourites" : "the removal from the favourites");
    },
    "The favourites cannot be changed",
  );
}

/**
 * `POST /api/account/wishlist/merge`: joins the list of a guest (`productIds`) to the favourites of the customer. Only
 * ids (UUIDs, at most the limit) go on; 200 with the list after the merge, 422 for a body that is not such a list.
 */
export async function runWishlistMerge(request: NextRequest, deps: AccountDeps): Promise<Response> {
  const refused = refuseForeignWrite(request, deps.config.storeUrl, true);
  if (refused) {
    return refused;
  }
  const body = await readJsonObject(request, MERGE_BODY_BYTES);
  if (body instanceof Response) {
    return body;
  }
  if (!body) {
    return invalidBody();
  }
  const ids = body.productIds;
  if (!Array.isArray(ids) || ids.length > WISHLIST_LIMIT || !ids.every((id) => typeof id === "string" && isUuid(id))) {
    return invalidBody();
  }
  return withSession(
    request,
    deps,
    async (api) => {
      const { data, error, response } = await api.POST(`${PATH}/merge`, { body: { productIds: ids as string[] } });
      return outcomeOf(response.status, data ?? error, "the merge of the favourites");
    },
    "The favourites cannot be merged",
  );
}

const isTiles = (body: unknown): body is { items: { id: string }[] } =>
  typeof body === "object" && body !== null && Array.isArray((body as { items?: unknown }).items);

/**
 * `GET /api/wishlist/products?productId=…`: the tiles and the offers (prices, promotions, availability: all the API's)
 * of up to 48 products, for the page of the favourites of a guest and of a customer alike; no session. Through Varnish
 * like every catalog read (the tiles are not cached there, the offers are). 200 with `{ items: [{ product, offer }] }`
 * in the order sent, the products that do not exist left out; 400 for a bad list of ids, 503 for the rest.
 */
export async function runWishlistProducts(request: NextRequest): Promise<Response> {
  const ids = request.nextUrl.searchParams.getAll("productId");
  if (ids.length < 1 || ids.length > WISHLIST_PAGE || !ids.every(isUuid)) {
    return json({}, 400);
  }
  const baseUrl = process.env.API_CATALOG_URL;
  if (!baseUrl) {
    console.error("API_CATALOG_URL is not set.");
    return json({}, 503);
  }
  try {
    const api = createApiClient({ baseUrl, timeoutMs: CATALOG_READ_TIMEOUT_MS });
    const tiles = await api.GET("/api/v1/product-tiles", { params: { query: { productId: ids } } });
    if (tiles.response.status !== 200 || !isTiles(tiles.data)) {
      console.error(`The API answered ${tiles.response.status} to the read of the tiles of the favourites.`);
      return json({}, tiles.response.status === 400 ? 400 : 503);
    }
    const products = tiles.data.items;
    if (products.length === 0) {
      return json({ items: [] });
    }
    const offers = await api.GET("/api/v1/product-offers", { params: { query: { productId: products.map((product) => product.id) } } });
    if (offers.response.status !== 200 || !Array.isArray(offers.data?.items)) {
      console.error(`The API answered ${offers.response.status} to the read of the offers of the favourites.`);
      return json({}, 503);
    }
    const byProduct = new Map(offers.data.items.filter(isProductOffer).map((offer) => [offer.productId, offer]));
    if (!products.every((product) => byProduct.has(product.id))) {
      return json({}, 503);
    }
    return json({ items: products.map((product) => ({ product, offer: byProduct.get(product.id) })) });
  } catch (error) {
    console.error(`The tiles of the favourites cannot be read: ${error instanceof Error ? error.name : typeof error}`);
    return json({}, 503);
  }
}

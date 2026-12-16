import type { NextRequest } from "next/server";
import { json } from "@/auth/responses";
import type { CartDeps } from "@/cart/deps";

const MAX_QUERY = 60;

const isList = (body: unknown) => typeof body === "object" && body !== null && Array.isArray((body as { items?: unknown }).items);

/**
 * `GET /api/pickup-points?query=`: the pickup points whose postal code or city begins with the text, for the checkout
 * (`GET /api/v1/pickup-points`, docs/features/checkout-delivery/spec.md, D7); no session. Only `query` goes on. 200 with
 * `items`, 400 with the Polish `violations` of the API for a text it refuses, 503 for the rest.
 */
export async function runPickupPointsSearch(request: NextRequest, deps: CartDeps): Promise<Response> {
  const query = request.nextUrl.searchParams.get("query") ?? "";
  if (query.length > MAX_QUERY * 4) {
    return json({ violations: [{ propertyPath: "query", title: "Wyszukiwana fraza może mieć najwyżej 60 znaków." }] }, 400);
  }
  try {
    const { data, error, response } = await deps.api().GET("/api/v1/pickup-points", { params: { query: { query } } });
    if (response.status === 200 && isList(data)) {
      return json(data);
    }
    if (response.status === 400) {
      const violations = (error as { violations?: unknown } | undefined)?.violations;
      return json({ violations: Array.isArray(violations) ? violations : [] }, 400);
    }
    console.error(`The API answered ${response.status} to the search of pickup points.`);
  } catch (error) {
    console.error(`The pickup points cannot be searched: ${error instanceof Error ? error.name : typeof error}`);
  }
  return json({}, 503);
}

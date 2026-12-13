import type { NextRequest } from "next/server";
import { readSearchSuggestions } from "@/catalog/load-catalog";
import { isShortPhrase, normalizePhrase } from "@/catalog/listing-query";

/**
 * The suggestions of the search box for the browser (`?q=<phrase>`): the store's own route, so the browser never talks
 * to the API. The API answer (cached in Varnish for a minute) goes on as it is. A phrase too short or one the API
 * refuses has no suggestions (an empty answer, not an error); a failure is a 503 with a Polish `detail` that the box
 * shows with a retry, never a cached empty list.
 */

// Run on every request (the build has no API), never a prerendered response.
export const dynamic = "force-dynamic";

const EMPTY = { products: [], categories: [] };

export async function GET(request: NextRequest): Promise<Response> {
  const phrase = normalizePhrase(request.nextUrl.searchParams.get("q") ?? "");
  if (isShortPhrase(phrase)) {
    return Response.json(EMPTY, { headers: { "Cache-Control": "public, max-age=60" } });
  }
  try {
    const suggestions = await readSearchSuggestions(phrase);
    return Response.json(suggestions ?? EMPTY, { headers: { "Cache-Control": "public, max-age=60" } });
  } catch (error) {
    const reason = error instanceof Error ? error.message : "unknown error";
    console.error(`The search suggestions could not be read (${reason}).`);
    return Response.json({ detail: "Nie udało się wczytać podpowiedzi." }, { status: 503, headers: { "Cache-Control": "private, no-store" } });
  }
}

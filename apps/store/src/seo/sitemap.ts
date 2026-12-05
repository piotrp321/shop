/**
 * The sitemap of the store is a set of files that the API writes hourly to a bucket of Garage; Varnish serves them
 * under their public paths (docs/features/seo/spec.md, "Mapa strony"). In production the ingress sends `/sitemap.xml`
 * and `/sitemaps/...` straight to Varnish and these routes are never reached; without the ingress (compose, E2E) they
 * hand the same file through from Varnish (`API_CATALOG_URL`). Nothing is built here: a file is the one in the bucket,
 * a missing one is a 404 and a failure of Varnish or the network a 503, both `no-store`.
 */

import { fetchSitemapFile } from "@/api/client";

const PASSED_HEADERS = ["Content-Type", "Cache-Control"] as const;

function empty(status: number): Response {
  return new Response(null, { status, headers: { "Cache-Control": "no-store" } });
}

/**
 * The file at `/sitemap.xml` (no segments) or at `/sitemaps/<segments>`. Segments come decoded from the router; a dot
 * segment would leave `/sitemaps/` once the address is resolved, so it is a 404.
 */
export async function sitemapFileResponse(segments: string[] = []): Promise<Response> {
  if (segments.some((segment) => segment === "" || segment === "." || segment === "..")) {
    return empty(404);
  }
  const path = segments.length === 0 ? "/sitemap.xml" : (`/sitemaps/${segments.map(encodeURIComponent).join("/")}` as const);
  try {
    const response = await fetchSitemapFile(path);
    if (response.status === 404) {
      return empty(404);
    }
    if (response.status !== 200) {
      throw new Error(`GET ${path} failed with status ${response.status}`);
    }
    const headers = new Headers();
    for (const name of PASSED_HEADERS) {
      const value = response.headers.get(name);
      if (value !== null) {
        headers.set(name, value);
      }
    }
    // fetch unpacks a gzip body, so the response goes out without its Content-Encoding.
    return new Response(await response.arrayBuffer(), { status: 200, headers });
  } catch (error) {
    console.error(`The sitemap file ${path} could not be read (${error instanceof Error ? error.message : "unknown error"}).`);
    return empty(503);
  }
}

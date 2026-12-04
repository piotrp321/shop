import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { sitemapFileResponse } from "./sitemap";

let logged: ReturnType<typeof vi.spyOn>;

function stubVarnish(handler: (url: string) => Response | Promise<Response>) {
  const fetchMock = vi.fn<(input: Request | string | URL, init?: RequestInit) => Promise<Response>>(async (input) => handler(String(input)));
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

beforeEach(() => {
  vi.stubEnv("API_CATALOG_URL", "http://varnish.test/");
  logged = vi.spyOn(console, "error").mockImplementation(() => {});
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

it("hands the index through from Varnish with its type and cache headers, read on every call", async () => {
  const varnish = stubVarnish(
    () =>
      new Response("<sitemapindex/>", {
        headers: { "Content-Type": "application/xml; charset=utf-8", "Cache-Control": "public, max-age=300", "X-Cache": "HIT" },
      }),
  );

  const response = await sitemapFileResponse();

  expect(response.status).toBe(200);
  expect(await response.text()).toBe("<sitemapindex/>");
  expect(response.headers.get("Content-Type")).toBe("application/xml; charset=utf-8");
  expect(response.headers.get("Cache-Control")).toBe("public, max-age=300");
  expect(response.headers.get("X-Cache")).toBeNull();
  expect(varnish).toHaveBeenCalledWith("http://varnish.test/sitemap.xml", { cache: "no-store" });
});

it("reads a file under /sitemaps/ by its segments", async () => {
  const varnish = stubVarnish(() => new Response("<urlset/>"));

  await sitemapFileResponse(["products", "eyJmIjpudWxsfQ.xml"]);

  expect(varnish.mock.calls[0][0]).toBe("http://varnish.test/sitemaps/products/eyJmIjpudWxsfQ.xml");
});

it.each([[[".."]], [["products", ".."]], [["."]], [[""]]])("answers 404 for a dot or empty segment %j without asking Varnish", async (segments) => {
  const varnish = stubVarnish(() => new Response("x"));

  const response = await sitemapFileResponse(segments);

  expect(response.status).toBe(404);
  expect(varnish).not.toHaveBeenCalled();
});

it("keeps a segment inside its own path segment", async () => {
  const varnish = stubVarnish(() => new Response("x"));

  await sitemapFileResponse(["a/../../api", "x?y"]);

  expect(varnish.mock.calls[0][0]).toBe("http://varnish.test/sitemaps/a%2F..%2F..%2Fapi/x%3Fy");
});

it("answers 404 no-store for a missing file", async () => {
  stubVarnish(() => new Response("missing", { status: 404 }));

  const response = await sitemapFileResponse(["listing.xml"]);

  expect(response.status).toBe(404);
  expect(response.headers.get("Cache-Control")).toBe("no-store");
  expect(logged).not.toHaveBeenCalled();
});

it.each([
  ["another status", () => new Response("down", { status: 503 })],
  ["a network failure", () => Promise.reject(new TypeError("fetch failed"))],
])("answers 503 no-store and logs %s", async (_case, handler) => {
  stubVarnish(handler);

  const response = await sitemapFileResponse();

  expect(response.status).toBe(503);
  expect(response.headers.get("Cache-Control")).toBe("no-store");
  expect(logged).toHaveBeenCalledTimes(1);
});

it("answers 503 without API_CATALOG_URL", async () => {
  vi.stubEnv("API_CATALOG_URL", "");

  expect((await sitemapFileResponse()).status).toBe(503);
});

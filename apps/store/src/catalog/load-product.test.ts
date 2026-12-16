import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { makeDetails, makeOffer, makeRatedReviews } from "./fixtures";
import { loadProduct } from "./load-product";

const json = (body: unknown, status = 200, contentType = "application/json") =>
  new Response(JSON.stringify(body), { status, headers: { "Content-Type": contentType } });
const problem = (status: number) => json({ type: "about:blank", title: "Error", status }, status, "application/problem+json");

const DETAILS = makeDetails(1);
const OFFER = makeOffer(1, { fromGross: 5490 });
const REVIEWS = makeRatedReviews();
const isReviews = (url: URL) => url.pathname.endsWith("/reviews");

type Call = { url: URL; init: RequestInit | undefined };

function stubApi(handler: (url: URL) => Response | Promise<Response>) {
  const calls: Call[] = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: Request | string | URL, init?: Call["init"]) => {
      const url = new URL(input instanceof Request ? input.url : String(input));
      calls.push({ url, init });
      return handler(url);
    }),
  );
  return calls;
}

const okApi = (url: URL) => (isReviews(url) ? json(REVIEWS) : url.pathname.startsWith("/api/v1/products/") ? json(DETAILS) : json({ items: [OFFER] }));

beforeEach(() => {
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
  vi.stubEnv("API_INTERNAL_URL", "http://api.test");
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

describe("loadProduct", () => {
  it("returns the details, the offer and the reviews of the product", async () => {
    stubApi(okApi);
    expect(await loadProduct("1")).toEqual({ kind: "ok", details: DETAILS, offer: OFFER, reviews: REVIEWS });
  });

  it("reads the details by public id and then the offer and the first page of reviews of that product, all from API_CATALOG_URL", async () => {
    const calls = stubApi(okApi);
    await loadProduct("1");
    expect(calls.map((call) => call.url.href)).toEqual([
      "http://catalog.test/api/v1/products/1",
      `http://catalog.test/api/v1/product-offers?productId=${DETAILS.id}`,
      `http://catalog.test/api/v1/products/${DETAILS.id}/reviews`,
    ]);
  });

  it("reads without Next.js data cache options", async () => {
    const calls = stubApi(okApi);
    await loadProduct("1");
    expect(calls).toHaveLength(3);
    for (const call of calls) {
      expect(call.init).toBeUndefined();
    }
  });

  it("answers not-found for a 404 of the details, without asking for the offer", async () => {
    const calls = stubApi(() => problem(404));
    expect(await loadProduct("999")).toEqual({ kind: "not-found" });
    expect(calls).toHaveLength(1);
  });

  describe("failures are thrown, not turned into a page", () => {
    it.each([500, 503, 401, 400])("details answer %i", async (status) => {
      stubApi(() => problem(status));
      await expect(loadProduct("1")).rejects.toThrow(`/api/v1/products/{publicId} failed with status ${status}`);
    });

    it("details cannot be reached", async () => {
      stubApi(() => {
        throw new TypeError("fetch failed");
      });
      await expect(loadProduct("1")).rejects.toThrow("fetch failed");
    });

    it.each([
      ["a list", []],
      ["no variants", { ...DETAILS, variants: undefined }],
      ["no images", { ...DETAILS, images: "x" }],
      ["no breadcrumb", { ...DETAILS, breadcrumb: null }],
      ["no public id", { ...DETAILS, publicId: undefined }],
      ["a public id that is text", { ...DETAILS, publicId: "1" }],
      ["no slug", { ...DETAILS, slug: undefined }],
      ["no short description", { ...DETAILS, shortDescription: undefined }],
      ["a numeric short description", { ...DETAILS, shortDescription: 5 }],
      ["no brand", { ...DETAILS, brand: undefined }],
      ["a numeric brand", { ...DETAILS, brand: 5 }],
      ["no description", { ...DETAILS, description: undefined }],
      ["a null description", { ...DETAILS, description: null }],
      ["parameters that are not a list", { ...DETAILS, parameters: "x" }],
      ["no parameters", { ...DETAILS, parameters: undefined }],
      ["a parameter without a value", { ...DETAILS, parameters: [{ name: "Masa" }] }],
      ["a parameter that is not an object", { ...DETAILS, parameters: [null] }],
      ["a variant without a sku", { ...DETAILS, variants: [{ ...DETAILS.variants[0], sku: undefined }] }],
      ["a variant without an ean", { ...DETAILS, variants: [{ ...DETAILS.variants[0], ean: undefined }] }],
      ["a variant with a numeric gtin", { ...DETAILS, variants: [{ ...DETAILS.variants[0], gtin: 5901234123457 }] }],
    ])("details with an unexpected body (%s)", async (_name, body) => {
      stubApi((url) => (isReviews(url) ? json(REVIEWS) : url.pathname.startsWith("/api/v1/products/") ? json(body) : json({ items: [OFFER] })));
      await expect(loadProduct("1")).rejects.toThrow("unexpected");
    });

    it.each([500, 503, 400])("the offer answers %i", async (status) => {
      stubApi((url) => (isReviews(url) ? json(REVIEWS) : url.pathname.startsWith("/api/v1/products/") ? json(DETAILS) : problem(status)));
      await expect(loadProduct("1")).rejects.toThrow(`/api/v1/product-offers failed with status ${status}`);
    });

    it("the offer cannot be reached", async () => {
      stubApi((url) => {
        if (isReviews(url)) return json(REVIEWS);
        if (url.pathname.startsWith("/api/v1/products/")) return json(DETAILS);
        throw new TypeError("fetch failed");
      });
      await expect(loadProduct("1")).rejects.toThrow("fetch failed");
    });

    it.each([
      ["no offer for the product", { items: [] }],
      ["the offer of another product", { items: [{ ...OFFER, productId: "00000000-0000-4000-8000-0000000000ff" }] }],
      ["no list", { nothing: true }],
      ["offer variants that are not a list", { items: [{ ...OFFER, variants: null }] }],
    ])("the offer has an unexpected body (%s)", async (_name, body) => {
      stubApi((url) => (isReviews(url) ? json(REVIEWS) : url.pathname.startsWith("/api/v1/products/") ? json(DETAILS) : json(body)));
      await expect(loadProduct("1")).rejects.toThrow("unexpected");
    });

    it.each([500, 503, 400])("the reviews answer %i", async (status) => {
      stubApi((url) => (isReviews(url) ? problem(status) : url.pathname.startsWith("/api/v1/products/") ? json(DETAILS) : json({ items: [OFFER] })));
      await expect(loadProduct("1")).rejects.toThrow(`/api/v1/products/{productId}/reviews failed with status ${status}`);
    });

    it.each([
      ["no summary", { items: [], nextPage: null }],
      ["no items", { summary: REVIEWS.summary, nextPage: null }],
      ["a count that is text", { ...REVIEWS, summary: { ...REVIEWS.summary, count: "2" } }],
      ["no stars", { ...REVIEWS, summary: { ...REVIEWS.summary, stars: null } }],
      ["a next page that is text", { ...REVIEWS, nextPage: "2" }],
    ])("the reviews have an unexpected body (%s)", async (_name, body) => {
      stubApi((url) => (isReviews(url) ? json(body) : url.pathname.startsWith("/api/v1/products/") ? json(DETAILS) : json({ items: [OFFER] })));
      await expect(loadProduct("1")).rejects.toThrow("unexpected");
    });

    it("API_CATALOG_URL is not set", async () => {
      vi.stubEnv("API_CATALOG_URL", "");
      await expect(loadProduct("1")).rejects.toThrow("API_CATALOG_URL");
    });
  });
});

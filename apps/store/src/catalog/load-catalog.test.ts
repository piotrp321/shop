import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { EMPTY_FACETS, makeOffer, makeProduct } from "./fixtures";
import { CatalogUnavailableError, loadCatalog, loadFacets, loadSimilar, readSearchSuggestions, toFacetsQuery } from "./load-catalog";

const json = (body: unknown, status = 200, contentType = "application/json") =>
  new Response(JSON.stringify(body), { status, headers: { "Content-Type": contentType } });
const problem = (status: number) => json({ type: "about:blank", title: "Error", status }, status, "application/problem+json");

const PAGE = { items: [makeProduct(1)], page: 1, perPage: 24, total: 1, pageCount: 1 };
const TWO = { items: [makeProduct(1), makeProduct(2)], page: 1, perPage: 24, total: 2, pageCount: 1 };
const OFFER_1 = makeOffer(1, { fromGross: 5490, level: "low_stock" });
const OFFERS = { items: [OFFER_1] };

function stubApi(handler: (url: URL) => Response | Promise<Response>) {
  const fetchMock = vi.fn<(input: Request | string | URL, init?: RequestInit) => Promise<Response>>(async (input) => {
    const url = new URL(input instanceof Request ? input.url : String(input));
    return handler(url);
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

const okApi = (url: URL) => {
  if (url.pathname === "/api/v1/product-offers") return json(OFFERS);
  return json(PAGE);
};

const urlsOf = (fetchMock: ReturnType<typeof stubApi>) =>
  fetchMock.mock.calls.map(([input]) => new URL(String(input instanceof Request ? input.url : input)));

// The Request that the client handed to fetch.
const requestsOf = (fetchMock: ReturnType<typeof stubApi>) => fetchMock.mock.calls.map(([input]) => input as Request);

beforeEach(() => {
  // Catalog reads go through Varnish; the direct API address is set too, so a read sent there would be seen.
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
  vi.stubEnv("API_INTERNAL_URL", "http://api.test");
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

describe("loadCatalog", () => {
  it("returns the product page and the offers by product id", async () => {
    stubApi(okApi);
    expect(await loadCatalog({})).toEqual({
      kind: "ok",
      products: PAGE,
      offers: { [OFFER_1.productId]: OFFER_1 },
    });
  });

  it("sends the list reads (products, offers) to API_CATALOG_URL, none to API_INTERNAL_URL, and does not read the category tree", async () => {
    const fetchMock = stubApi(okApi);
    await loadCatalog({ category: "buty", page: "2" });
    const urls = urlsOf(fetchMock);
    expect(urls.map((url) => url.pathname)).toEqual(["/api/v1/products", "/api/v1/product-offers"]);
    expect(urls.map((url) => url.origin)).toEqual(["http://catalog.test", "http://catalog.test"]);
  });

  it("sends every list read without Next.js data cache options (no cache mode, no tags, no revalidate)", async () => {
    const fetchMock = stubApi(okApi);
    await loadCatalog({});
    const requests = requestsOf(fetchMock);
    expect(requests).toHaveLength(2);
    for (const request of requests) {
      expect(request.cache).toBe("default");
    }
    for (const [, init] of fetchMock.mock.calls) {
      expect(init).toBeUndefined();
    }
  });

  describe("offers", () => {
    it("asks for the offers of the whole page with one request after the product page, the ids as a repeated key", async () => {
      const fetchMock = stubApi((url) => (url.pathname === "/api/v1/product-offers" ? json({ items: [OFFER_1, makeOffer(2)] }) : json(TWO)));
      await loadCatalog({});
      const calls = urlsOf(fetchMock).filter((url) => url.pathname === "/api/v1/product-offers");
      expect(calls).toHaveLength(1);
      expect(calls[0].searchParams.getAll("productId")).toEqual([makeProduct(1).id, makeProduct(2).id]);
      expect(urlsOf(fetchMock).map((url) => url.pathname)).not.toContain("/api/v1/prices");
      expect(urlsOf(fetchMock).map((url) => url.pathname)).not.toContain("/api/v1/availability");
    });

    it("does not ask for offers on an empty page", async () => {
      const fetchMock = stubApi(() => json({ ...PAGE, items: [], total: 0 }));
      expect(await loadCatalog({})).toEqual({ kind: "ok", products: { ...PAGE, items: [], total: 0 }, offers: {} });
      expect(urlsOf(fetchMock).some((url) => url.pathname === "/api/v1/product-offers")).toBe(false);
    });

    it("does not ask for offers when the product list fails", async () => {
      const fetchMock = stubApi(() => problem(400));
      await loadCatalog({});
      expect(urlsOf(fetchMock).some((url) => url.pathname === "/api/v1/product-offers")).toBe(false);
    });

    it.each([
      ["a 503", () => problem(503), "status_503"],
      ["a 400", () => problem(400), "status_400"],
      ["a response that is not an offer list", () => json({ unexpected: true }), "body"],
      [
        "a request that cannot be sent",
        () => {
          throw new TypeError("fetch failed");
        },
        "network",
      ],
      [
        "the limit of time",
        () => {
          throw new DOMException("The operation was aborted due to timeout", "TimeoutError");
        },
        "timeout",
      ],
    ])("throws CatalogUnavailableError and logs catalog_degraded read_failed on %s of the offers", async (_name, failure, cause) => {
      const log = vi.spyOn(console, "warn").mockImplementation(() => {});
      stubApi((url) => (url.pathname === "/api/v1/product-offers" ? failure() : okApi(url)));
      await expect(loadCatalog({})).rejects.toBeInstanceOf(CatalogUnavailableError);
      expect(log.mock.calls.map(([line]) => JSON.parse(String(line)))).toEqual([{ event: "catalog_degraded", kind: "read_failed", cause, endpoint: "/api/v1/product-offers" }]);
    });
  });

  it("passes category and page to the API unchanged", async () => {
    const fetchMock = stubApi(okApi);
    await loadCatalog({ category: "abc", page: "3" });
    const urls = fetchMock.mock.calls.map(([input]) => new URL(String(input instanceof Request ? input.url : input)));
    const products = urls.find((url) => url.pathname === "/api/v1/products")!;
    expect(products.searchParams.get("category")).toBe("abc");
    expect(products.searchParams.get("page")).toBe("3");
    expect(products.origin).toBe("http://catalog.test");
  });

  it("forwards the phrase, the filters and the sort; the options as a repeated key, the numbers as given", async () => {
    const fetchMock = stubApi(okApi);
    await loadCatalog({
      q: "kurtka zimowa",
      option: ["Kolor:czarne", "Kolor:biały", "Rozmiar:42"],
      parameter: ["Materiał:bawełna", "Materiał:len: 100%"],
      brand: ["Puls", "Żółw"],
      priceMin: "10000",
      priceMax: "25000",
      available: true,
      sort: "price_asc",
      page: "2",
    });
    const products = urlsOf(fetchMock).find((url) => url.pathname === "/api/v1/products")!;
    expect(products.searchParams.get("q")).toBe("kurtka zimowa");
    expect(products.searchParams.getAll("option")).toEqual(["Kolor:czarne", "Kolor:biały", "Rozmiar:42"]);
    expect(products.searchParams.getAll("parameter")).toEqual(["Materiał:bawełna", "Materiał:len: 100%"]);
    expect(products.searchParams.getAll("brand")).toEqual(["Puls", "Żółw"]);
    expect(products.searchParams.get("priceMin")).toBe("10000");
    expect(products.searchParams.get("priceMax")).toBe("25000");
    expect(products.searchParams.get("available")).toBe("true");
    expect(products.searchParams.get("sort")).toBe("price_asc");
    expect(products.searchParams.get("page")).toBe("2");
    expect(products.searchParams.has("category")).toBe(false);
  });

  it("omits absent parameters", async () => {
    const fetchMock = stubApi(okApi);
    await loadCatalog({});
    const urls = fetchMock.mock.calls.map(([input]) => new URL(String(input instanceof Request ? input.url : input)));
    expect(urls.find((url) => url.pathname === "/api/v1/products")!.search).toBe("");
  });

  it("returns invalid-filter for a 400 from the API", async () => {
    stubApi(() => problem(400));
    expect(await loadCatalog({ category: "not-a-uuid" })).toEqual({ kind: "invalid-filter" });
  });

  it("returns unknown-category for a 404 from the product list", async () => {
    stubApi(() => problem(404));
    expect(await loadCatalog({ category: "00000000-0000-4000-8000-0000000000ff" })).toEqual({ kind: "unknown-category" });
  });

  // The event of the store log (docs/features/overload-protection/spec.md, R5): one JSON line per case.
  const eventsOf = (log: { mock: { calls: unknown[][] } }) => log.mock.calls.map(([line]) => JSON.parse(String(line)) as Record<string, unknown>);

  it.each([
    ["a 503", () => problem(503), "status_503"],
    ["a 500", () => problem(500), "status_500"],
    ["a 502 of Varnish", () => new Response("<html>Bad Gateway</html>", { status: 502, headers: { "Content-Type": "text/html" } }), "status_502"],
    ["a 429", () => problem(429), "status_429"],
    [
      "a network error",
      () => {
        throw new TypeError("fetch failed");
      },
      "network",
    ],
    [
      "the limit of time",
      () => {
        throw new DOMException("The operation was aborted due to timeout", "TimeoutError");
      },
      "timeout",
    ],
    ["a 200 whose body is not JSON", () => new Response("<html>bad gateway</html>", { status: 200, headers: { "Content-Type": "text/html" } }), "body"],
  ])("throws CatalogUnavailableError for %s of the product list, without asking for offers, and logs catalog_degraded once", async (_name, failure, cause) => {
    const log = vi.spyOn(console, "warn").mockImplementation(() => {});
    const fetchMock = stubApi(failure);
    await expect(loadCatalog({ q: "buty" })).rejects.toBeInstanceOf(CatalogUnavailableError);
    expect(urlsOf(fetchMock).map((url) => url.pathname)).toEqual(["/api/v1/products"]);
    expect(eventsOf(log)).toEqual([{ event: "catalog_degraded", kind: "unavailable", cause, endpoint: "/api/v1/products" }]);
  });

  // A 200 with JSON of another shape (a proxy, a wrong upstream, a broken deploy) is not a list: rendering it would
  // throw on `items`.
  it.each([
    ["null", null],
    ["a list instead of a page", [makeProduct(1)]],
    ["a page without items", { ...PAGE, items: undefined }],
    ["items that are not a list", { ...PAGE, items: "x" }],
    ["a page without the number of pages", { ...PAGE, pageCount: undefined }],
    ["a page without the total", { ...PAGE, total: "1" }],
    ["a page without its number", { ...PAGE, page: undefined }],
  ])("throws CatalogUnavailableError for a 200 whose JSON is %s, without offers, and logs catalog_degraded body", async (_name, body) => {
    const log = vi.spyOn(console, "warn").mockImplementation(() => {});
    const fetchMock = stubApi(() => json(body));
    await expect(loadCatalog({})).rejects.toBeInstanceOf(CatalogUnavailableError);
    expect(urlsOf(fetchMock).map((url) => url.pathname)).toEqual(["/api/v1/products"]);
    expect(eventsOf(log)).toEqual([{ event: "catalog_degraded", kind: "unavailable", cause: "body", endpoint: "/api/v1/products" }]);
  });

  // The fields of the page that the listing renders (ListingFilters, ProductTile, ProductPhoto, the pagination and the
  // metadata), each broken alone: none may reach a render, where it would throw (500) or show garbage.
  const item = makeProduct(1);
  it.each([
    ["an item that is not an object", { ...PAGE, items: [null] }],
    ["an item without slug", { ...PAGE, items: [{ ...item, slug: undefined }] }],
    ["an item with a numeric name", { ...PAGE, items: [{ ...item, name: 1 }] }],
    ["an item without image (not even null)", { ...PAGE, items: [{ ...item, image: undefined }] }],
    ["an image {}", { ...PAGE, items: [{ ...item, image: {} }] }],
    ["an image whose webp is not a list", { ...PAGE, items: [{ ...item, image: { ...item.image, variants: { webp: "x" } } }] }],
    ["an image width without url", { ...PAGE, items: [{ ...item, image: { ...item.image, variants: { webp: [{ width: 256 }] } } }] }],
    ["a fractional page", { ...PAGE, page: 1.5 }],
  ])("throws CatalogUnavailableError for a 200 whose page has %s, without offers, and logs catalog_degraded body", async (_name, body) => {
    const log = vi.spyOn(console, "warn").mockImplementation(() => {});
    const fetchMock = stubApi(() => json(body));
    await expect(loadCatalog({})).rejects.toBeInstanceOf(CatalogUnavailableError);
    expect(urlsOf(fetchMock).map((url) => url.pathname)).toEqual(["/api/v1/products"]);
    expect(eventsOf(log)).toEqual([{ event: "catalog_degraded", kind: "unavailable", cause: "body", endpoint: "/api/v1/products" }]);
  });

  it("keeps a product without image (null), as the contract allows", async () => {
    const page = { ...PAGE, items: [{ ...item, image: null }] };
    stubApi((url) => (url.pathname === "/api/v1/product-offers" ? json(OFFERS) : json(page)));
    expect(await loadCatalog({})).toEqual({ kind: "ok", products: page, offers: { [OFFER_1.productId]: OFFER_1 } });
  });

  // The API answers one offer for every requested product (also one unknown to Catalog: no price, out_of_stock). An
  // answer without the offer of a product of the page, or with an offer the tile cannot render, throws: a list with
  // some prices missing is never an answer of the page.
  describe("offers that do not follow the contract", () => {
    const OFFER_2 = makeOffer(2);
    const withOffers = (items: unknown[]) => (url: URL) => (url.pathname === "/api/v1/product-offers" ? json({ items }) : json(TWO));
    const expectReadFailed = async (log: { mock: { calls: unknown[][] } }) => {
      await expect(loadCatalog({})).rejects.toBeInstanceOf(CatalogUnavailableError);
      expect(eventsOf(log)).toEqual([{ event: "catalog_degraded", kind: "read_failed", cause: "body", endpoint: "/api/v1/product-offers" }]);
    };

    it("throws when the offer of a product is missing", async () => {
      const log = vi.spyOn(console, "warn").mockImplementation(() => {});
      stubApi(withOffers([OFFER_1]));
      await expectReadFailed(log);
    });

    it("throws when the offer list is empty for a page with products", async () => {
      const log = vi.spyOn(console, "warn").mockImplementation(() => {});
      stubApi(withOffers([]));
      await expectReadFailed(log);
    });

    it("is ok with every offer, also one of a product without a purchasable variant, in any order", async () => {
      const gone = makeOffer(2, { variantAxes: [], fromGross: null, fromPromotion: null, level: "out_of_stock", variants: [] });
      stubApi(withOffers([gone, OFFER_1]));
      expect(await loadCatalog({})).toEqual({ kind: "ok", products: TWO, offers: { [OFFER_1.productId]: OFFER_1, [gone.productId]: gone } });
    });

    const variant = OFFER_2.variants[0];
    it.each([
      ["null", null],
      ["no productId", { ...OFFER_2, productId: undefined }],
      ["a text fromGross", { ...OFFER_2, fromGross: "12300" }],
      ["a fromPromotion {}", { ...OFFER_2, fromPromotion: {} }],
      ["no hasPriceRange", { ...OFFER_2, hasPriceRange: undefined }],
      ["a currency that is not a code", { ...OFFER_2, currency: "zł" }],
      ["an unknown level", { ...OFFER_2, level: "plenty" }],
      ["variant axes that are not texts", { ...OFFER_2, variantAxes: [1] }],
      ["variants that are not a list", { ...OFFER_2, variants: null }],
      ["a variant without label", { ...OFFER_2, variants: [{ ...variant, label: undefined }] }],
      ["a variant with a text gross", { ...OFFER_2, variants: [{ ...variant, gross: "1" }] }],
      ["a variant without purchasable", { ...OFFER_2, variants: [{ ...variant, purchasable: undefined }] }],
      ["a variant with an unknown level", { ...OFFER_2, variants: [{ ...variant, level: "plenty" }] }],
      ["a variant promotion without endsAt", { ...OFFER_2, variants: [{ ...variant, promotion: { lowestPriorGross: 1 } }] }],
    ])("throws for an offer with %s", async (_name, broken) => {
      const log = vi.spyOn(console, "warn").mockImplementation(() => {});
      stubApi(withOffers([OFFER_1, broken]));
      await expectReadFailed(log);
    });
  });

  it.each([401, 403, 415])("throws CatalogUnavailableError for an unexpected %i of the product list and logs it", async (status) => {
    const log = vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi(() => problem(status));
    await expect(loadCatalog({})).rejects.toBeInstanceOf(CatalogUnavailableError);
    expect(eventsOf(log)).toEqual([{ event: "catalog_degraded", kind: "unavailable", cause: `status_${status}`, endpoint: "/api/v1/products" }]);
  });

  it("sends every list read with a signal that is not aborted yet (the limit of time of the client)", async () => {
    const fetchMock = stubApi(okApi);
    await loadCatalog({});
    for (const request of requestsOf(fetchMock)) {
      expect(request.signal).toBeInstanceOf(AbortSignal);
      expect(request.signal.aborted).toBe(false);
    }
  });

  it("fails clearly when the catalog API address is not configured, without falling back to the direct one", async () => {
    vi.stubEnv("API_CATALOG_URL", "");
    const fetchMock = stubApi(okApi);
    await expect(loadCatalog({})).rejects.toThrow(/API_CATALOG_URL/);
    expect(fetchMock).not.toHaveBeenCalled();
  });
});

const FACETS = {
  ...EMPTY_FACETS,
  brands: [{ value: "Puls", count: 3 }],
  parameters: [{ name: "Materiał", values: [{ value: "bawełna", count: 2 }] }],
  price: { min: 100, max: 900 },
  availableCount: 3,
};
const eventsOfLog = (log: { mock: { calls: unknown[][] } }) => log.mock.calls.map(([line]) => JSON.parse(String(line)) as Record<string, unknown>);

describe("loadFacets", () => {
  it("returns the facets of the contract, with the brands and the parameters", async () => {
    stubApi(() => json(FACETS));
    expect(await loadFacets({})).toEqual(FACETS);
  });

  it("asks for the conditions of the list only: no sort, no page, no page size; brands and parameters as repeated keys", async () => {
    const fetchMock = stubApi(() => json(FACETS));
    await loadFacets({ category: "abc", q: "kurtka", option: ["Kolor:czarne"], parameter: ["Materiał:len: 100%"], brand: ["Puls", "Żółw"], priceMin: "10000", available: true, sort: "price_asc", page: "3", perPage: 8 });
    const [url] = urlsOf(fetchMock);
    expect(url.pathname).toBe("/api/v1/product-facets");
    expect(url.searchParams.getAll("brand")).toEqual(["Puls", "Żółw"]);
    expect(url.searchParams.getAll("parameter")).toEqual(["Materiał:len: 100%"]);
    expect(url.searchParams.get("category")).toBe("abc");
    expect(url.searchParams.get("available")).toBe("true");
    for (const name of ["sort", "page", "perPage"]) expect(url.searchParams.has(name)).toBe(false);
  });

  it.each([400, 404])("is null for a %i: the filter or the category the API judged", async (status) => {
    stubApi(() => problem(status));
    expect(await loadFacets({})).toBeNull();
  });

  it.each([401, 500, 503])("throws CatalogUnavailableError for a %i and logs it", async (status) => {
    const log = vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi(() => problem(status));
    await expect(loadFacets({})).rejects.toBeInstanceOf(CatalogUnavailableError);
    expect(eventsOfLog(log)).toEqual([{ event: "catalog_degraded", kind: "unavailable", cause: `status_${status}`, endpoint: "/api/v1/product-facets" }]);
  });

  it("throws CatalogUnavailableError for a network failure", async () => {
    vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi(() => Promise.reject(new TypeError("fetch failed")));
    await expect(loadFacets({})).rejects.toBeInstanceOf(CatalogUnavailableError);
  });

  // The fields the filters render, each broken alone: none may reach a render, where it would throw or show garbage.
  it.each([
    ["null", null],
    ["facets {}", {}],
    ["facets of the old shape (without brands and parameters)", { categories: [], options: [], price: null, availableCount: 0 }],
    ["a brand without count", { ...FACETS, brands: [{ value: "Puls" }] }],
    ["a parameter without values", { ...FACETS, parameters: [{ name: "Materiał" }] }],
    ["a parameter value with a text count", { ...FACETS, parameters: [{ name: "Materiał", values: [{ value: "len", count: "1" }] }] }],
    ["a category facet without name", { ...EMPTY_FACETS, categories: [{ id: "c", slug: "c", path: "c", count: 1 }] }],
    ["a category facet with a text count", { ...EMPTY_FACETS, categories: [{ id: "c", name: "C", slug: "c", path: "c", count: "1" }] }],
    ["an option facet without values", { ...EMPTY_FACETS, options: [{ axis: "Kolor" }] }],
    ["an option value without count", { ...EMPTY_FACETS, options: [{ axis: "Kolor", values: [{ value: "czarny" }] }] }],
    ["a price facet without max", { ...EMPTY_FACETS, price: { min: 100 } }],
    ["a price facet with a text min", { ...EMPTY_FACETS, price: { min: "100", max: 200 } }],
    ["facets without availableCount", { ...EMPTY_FACETS, availableCount: undefined }],
  ])("throws CatalogUnavailableError for a 200 with %s and logs catalog_degraded body", async (_name, body) => {
    const log = vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi(() => json(body));
    await expect(loadFacets({})).rejects.toBeInstanceOf(CatalogUnavailableError);
    expect(eventsOfLog(log)).toEqual([{ event: "catalog_degraded", kind: "unavailable", cause: "body", endpoint: "/api/v1/product-facets" }]);
  });
});

describe("toFacetsQuery", () => {
  it("keeps the conditions in a fixed order and drops the sort, the page and the page size, so every page of a listing shares one key", () => {
    const first = toFacetsQuery({ page: "2", sort: "newest", perPage: 8, brand: ["Puls"], q: "buty", category: "abc" });
    const second = toFacetsQuery({ category: "abc", q: "buty", brand: ["Puls"] });
    expect(JSON.stringify(first)).toBe(JSON.stringify(second));
    expect(Object.keys(first)).toEqual(["category", "q", "brand"]);
  });
});

describe("loadSimilar", () => {
  const SIMILAR = { items: [makeProduct(2), makeProduct(3)] };
  const similarApi = (url: URL) => (url.pathname === "/api/v1/product-offers" ? json({ items: [makeOffer(2), makeOffer(3)] }) : json(SIMILAR));

  it("reads the similar products of the product by its id, then their offers in one request", async () => {
    const fetchMock = stubApi(similarApi);
    const result = await loadSimilar(makeProduct(1).id);
    const urls = urlsOf(fetchMock);
    expect(urls.map((url) => url.pathname)).toEqual([`/api/v1/products/${makeProduct(1).id}/similar`, "/api/v1/product-offers"]);
    expect(urls[1].searchParams.getAll("productId")).toEqual([makeProduct(2).id, makeProduct(3).id]);
    expect(result.products).toEqual(SIMILAR.items);
    expect(Object.keys(result.offers)).toEqual([makeProduct(2).id, makeProduct(3).id]);
  });

  it("asks for no offers when there are no similar products", async () => {
    const fetchMock = stubApi(() => json({ items: [] }));
    expect(await loadSimilar(makeProduct(1).id)).toEqual({ products: [], offers: {} });
    expect(fetchMock).toHaveBeenCalledOnce();
  });

  // The shelf is optional: a failed read hides it and leaves the page, with the line of the log for the alert.
  const degraded = (warn: { mock: { calls: unknown[][] } }) => warn.mock.calls.map(([line]) => JSON.parse(String(line)).event);

  it.each([404, 500, 503])("gives no similar products for a %i, logged as catalog_degraded", async (status) => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi(() => problem(status));
    expect(await loadSimilar(makeProduct(1).id)).toEqual({ products: [], offers: {} });
    expect(degraded(warn)).toEqual(["catalog_degraded"]);
  });

  it("gives no similar products when the API cannot be reached", async () => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi(() => Promise.reject(new TypeError("fetch failed")));
    expect(await loadSimilar(makeProduct(1).id)).toEqual({ products: [], offers: {} });
    expect(degraded(warn)).toEqual(["catalog_degraded"]);
  });

  it.each([
    ["no items", {}],
    ["an item without a slug", { items: [{ ...makeProduct(2), slug: undefined }] }],
  ])("gives no similar products for a 200 with %s", async (_name, body) => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi(() => json(body));
    expect(await loadSimilar(makeProduct(1).id)).toEqual({ products: [], offers: {} });
    expect(degraded(warn)).toEqual(["catalog_degraded"]);
  });

  it("gives no similar products, not some without prices, when the offer of one is missing", async () => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi((url) => (url.pathname === "/api/v1/product-offers" ? json({ items: [makeOffer(2)] }) : json(SIMILAR)));
    expect(await loadSimilar(makeProduct(1).id)).toEqual({ products: [], offers: {} });
    expect(degraded(warn)).toEqual(["catalog_degraded"]);
  });

  it("throws an error that is not a failed read (no address of the catalog)", async () => {
    vi.stubEnv("API_CATALOG_URL", "");
    await expect(loadSimilar(makeProduct(1).id)).rejects.toThrow("API_CATALOG_URL is not set.");
  });
});

describe("readSearchSuggestions", () => {
  const SUGGESTIONS = { products: [{ id: makeProduct(1).id, publicId: 1, name: "Buty", slug: "buty", brand: null, image: null }], categories: [{ id: "c", name: "Buty", slug: "buty", path: "bieganie/buty" }] };

  it("sends the phrase as `q` and returns the suggestions", async () => {
    const fetchMock = stubApi(() => json(SUGGESTIONS));
    expect(await readSearchSuggestions("żółw & co")).toEqual(SUGGESTIONS);
    const [url] = urlsOf(fetchMock);
    expect(url.pathname).toBe("/api/v1/search-suggestions");
    expect(url.searchParams.get("q")).toBe("żółw & co");
  });

  it("is null for a 400 (a phrase the API refuses) and throws for any other failure or a body of another shape", async () => {
    stubApi(() => problem(400));
    expect(await readSearchSuggestions("x\0y")).toBeNull();
    vi.spyOn(console, "warn").mockImplementation(() => {});
    stubApi(() => problem(503));
    await expect(readSearchSuggestions("buty")).rejects.toBeInstanceOf(CatalogUnavailableError);
    stubApi(() => json({ products: [{ id: "x" }], categories: [] }));
    await expect(readSearchSuggestions("buty")).rejects.toBeInstanceOf(CatalogUnavailableError);
  });
});

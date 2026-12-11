import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { EMPTY_HOME_CONTENT, makeBanner, makeInfoPage } from "./fixtures";
import { loadHomeContentForRequest, loadInfoPageForRequest } from "./load-content";

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

let requested: string[];
let answer: () => Response;

beforeEach(() => {
  requested = [];
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: Request | string | URL) => {
      requested.push(new URL(input instanceof Request ? input.url : String(input)).pathname);
      return answer();
    }),
  );
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

describe("the home content", () => {
  it("is the body of GET /api/v1/content/home", async () => {
    const content = { ...EMPTY_HOME_CONTENT, banners: [makeBanner(1)], featuredCategoryIds: ["a"] };
    answer = () => json(content);
    await expect(loadHomeContentForRequest()).resolves.toEqual(content);
    expect(requested).toEqual(["/api/v1/content/home"]);
  });

  it.each([503, 500, 404])("rejects with the status %i, so the page is not a 200 without its content", async (status) => {
    answer = () => json({ title: "x" }, status);
    await expect(loadHomeContentForRequest()).rejects.toThrow(String(status));
  });

  it("rejects for a body that is not the contract", async () => {
    answer = () => json({ banners: "nope" });
    await expect(loadHomeContentForRequest()).rejects.toThrow("unexpected body");
  });

  it("rejects when API_CATALOG_URL is not set", async () => {
    vi.stubEnv("API_CATALOG_URL", "");
    await expect(loadHomeContentForRequest()).rejects.toThrow("API_CATALOG_URL");
  });
});

describe("an information page", () => {
  it("is the body of GET /api/v1/content/pages/{slug}", async () => {
    const page = makeInfoPage({ slug: "regulamin", title: "Regulamin", sections: [{ heading: "A", body: "B" }] });
    answer = () => json(page);
    await expect(loadInfoPageForRequest("regulamin")).resolves.toEqual(page);
    expect(requested).toEqual(["/api/v1/content/pages/regulamin"]);
  });

  it("is null for a 404 of the API", async () => {
    answer = () => json({ title: "Nie znaleziono", status: 404 }, 404);
    await expect(loadInfoPageForRequest("o-demo")).resolves.toBeNull();
  });

  it("rejects for any other failure: an error of the page, not a 404", async () => {
    answer = () => json({ title: "x" }, 503);
    await expect(loadInfoPageForRequest("kontakt")).rejects.toThrow("503");
  });

  it("rejects for a body without sections or with a section that is not text", async () => {
    answer = () => json({ slug: "kontakt", title: "K", lead: "", sections: [{ heading: 1, body: "x" }] });
    await expect(loadInfoPageForRequest("kontakt")).rejects.toThrow("unexpected body");
  });
});

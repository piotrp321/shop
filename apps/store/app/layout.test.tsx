import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { TREE } from "@/catalog/fixtures";

// The header renders client components (the search box, the account menu) that need a router outside an app.
vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useSearchParams: () => new URLSearchParams(),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn(), prefetch: vi.fn() }),
}));

import { CartPage } from "@/cart/CartPage";
import RootLayout from "./layout";

const json = (body: unknown, status = 200) =>
  new Response(JSON.stringify(body), { status, headers: { "Content-Type": status === 200 ? "application/json" : "application/problem+json" } });

const render = async (tree: "ok" | "failing") => {
  vi.stubGlobal("fetch", vi.fn(async () => (tree === "ok" ? json(TREE) : json({ status: 503 }, 503))));
  const layout = await RootLayout({ children: <CartPage /> } as unknown as Parameters<typeof RootLayout>[0]);
  return renderToStaticMarkup(layout);
};

beforeEach(() => {
  vi.stubEnv("API_CATALOG_URL", "http://catalog.test");
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
});

describe("the root layout", () => {
  it("renders the header with the department menu from the category tree", async () => {
    const html = await render("ok");
    expect(html).toContain('aria-label="Działy"');
    expect(html).toContain('href="/bieganie"');
    expect(html).not.toContain('href="/bieganie/buty/trailowe"');
    expect(html).toContain('href="/"');
  });

  it("renders the header without the menu, logs on the server and still renders a page that does not read the catalog when the tree fails", async () => {
    const log = vi.spyOn(console, "error").mockImplementation(() => {});
    const html = await render("failing");
    expect(html).not.toContain("Wszystkie działy");
    expect(html).not.toContain('href="/bieganie"');
    expect(html).toContain("Worf");
    expect(html).toContain("Koszyk");
    expect(log).toHaveBeenCalledOnce();
    expect(String(log.mock.calls[0][0])).toContain("categories");
  });

  it("renders the search slot in the header", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => json(TREE)));
    const html = renderToStaticMarkup(
      await RootLayout({ children: <p>page</p>, search: <p id="search-slot">slot</p> } as unknown as Parameters<typeof RootLayout>[0]),
    );
    expect(html).toMatch(/<header[^>]*>[\s\S]*<p id="search-slot">slot<\/p>[\s\S]*<\/header>/);
  });

  it("renders the footer after the page, with the departments and their first categories from the same tree", async () => {
    const html = await render("ok");
    const footer = html.match(/<footer[\s\S]*<\/footer>/)?.[0];
    expect(footer).toBeDefined();
    expect(html.indexOf("<footer")).toBeGreaterThan(html.indexOf("</header>"));
    expect(footer).toContain('href="/bieganie"');
    expect(footer).toContain('href="/rower"');
    expect(footer).toContain('href="/bieganie/buty"');
    expect(footer).not.toContain("/bieganie/buty/trailowe");
  });
});

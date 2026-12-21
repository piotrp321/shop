// @vitest-environment jsdom
import { cleanup, render, screen } from "@testing-library/react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import RootLayout from "./layout";

vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useSearchParams: () => new URLSearchParams(),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn(), prefetch: vi.fn() }),
}));
vi.mock("@/catalog/category-tree", () => ({ loadMenuCategories: async () => null }));

const NOTICE = "Sklep demonstracyjny: płatności i zamówienia są symulowane, nic nie zostanie wysłane ani pobrane.";

const layout = () => RootLayout({ children: <main>content</main> } as unknown as Parameters<typeof RootLayout>[0]);

// jsdom has no ResizeObserver (the demo bar measures itself with it); the height of the bar is tested in `SiteSwitches.test.tsx`.
class SilentResizeObserver {
  observe = vi.fn();
  disconnect = vi.fn();
}

// What the browser sends on its own after the HTML: nothing but the summary of the cart, and only with the presence marker.
const browserFetch = vi.fn<(url: string) => Promise<Response>>();

beforeEach(() => {
  vi.stubGlobal("ResizeObserver", SilentResizeObserver);
  browserFetch.mockImplementation(async () => Response.json({ itemCount: 0, notice: null, session: null }));
  vi.stubGlobal("fetch", browserFetch);
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.resetAllMocks();
});

describe("the root layout and the site switches", () => {
  it("writes the demo bar and the switches of the account box into the HTML, and the browser asks for none of them", async () => {
    vi.stubEnv("STORE_DEMO_NOTICE", "true");
    vi.stubEnv("STORE_CUSTOMER_ACCOUNTS", "false");
    render(await layout(), { container: document });

    const bar = screen.getByText(NOTICE);
    expect(bar.getAttribute("role")).toBe("note");
    expect(bar.className).toContain("fixed");
    expect(bar.className).toContain("bottom-0");
    // Under the dialogs of the store (`z-50`).
    expect(bar.className).toContain("z-40");
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(screen.queryByRole("link", { name: "Zaloguj się" })).toBeNull();
    expect(browserFetch).not.toHaveBeenCalled();
  });

  it("shows the login link and no bar for the default switches, with no request of the page at all for a guest without a cart", async () => {
    render(await layout(), { container: document });

    expect(await screen.findByRole("link", { name: "Zaloguj się" })).toBeTruthy();
    expect(screen.queryByText(NOTICE)).toBeNull();
    // No presence marker: neither the summary of the cart nor the session is asked for, and the counter shows an empty cart.
    expect(browserFetch).not.toHaveBeenCalled();
    expect(screen.getByTestId("cart-count").textContent).toBe("0");
  });

  it("asks for the summary of the cart, and only for it, when the presence marker is there", async () => {
    document.cookie = "store_present=1; path=/";
    try {
      render(await layout(), { container: document });

      await vi.waitFor(() => expect(browserFetch).toHaveBeenCalledTimes(1));
      expect(browserFetch.mock.calls.map(([url]) => url)).toEqual(["/api/cart/summary"]);
    } finally {
      document.cookie = "store_present=; path=/; max-age=0";
    }
  });

  it("is the same HTML for every visitor of a deployment and differs between deployments only by the switches", async () => {
    const first = renderToStaticMarkup(await layout());
    expect(renderToStaticMarkup(await layout())).toBe(first);
    expect(first).not.toContain(NOTICE);

    vi.stubEnv("STORE_DEMO_NOTICE", "true");
    expect(renderToStaticMarkup(await layout())).toContain(NOTICE);
  });
});

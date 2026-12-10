// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import ErrorPage from "./error";

/**
 * The error page (spec: docs/features/sentry/spec.md, D8): it reports an error of the browser through the lazy module
 * of Sentry, only once the SDK is started and only an error without `digest` (an error with `digest` comes from the
 * server, which reported it in `onRequestError`); it tells the customer what happened and offers a retry.
 */

const browser = vi.hoisted(() => ({ loaded: vi.fn(), initBrowserSentry: vi.fn(), reportBrowserError: vi.fn() }));

vi.mock("@/observability/browser", () => {
  browser.loaded();
  return { initBrowserSentry: browser.initBrowserSentry, reportBrowserError: browser.reportBrowserError };
});

// The lazy module keeps the started SDK for the page, so every test gets a fresh one.
async function lazyModule() {
  vi.resetModules();
  return import("@/observability/lazy");
}

const config = { dsn: "https://public@o1.ingest.de.sentry.io/2", environment: "demo", release: "abc123" };

beforeEach(() => {
  browser.loaded.mockClear();
  browser.initBrowserSentry.mockClear();
  browser.reportBrowserError.mockClear();
});

afterEach(cleanup);

describe("the error page", () => {
  it("is a main with one h1, the reason and the retry, without the details of the error", () => {
    const html = renderToStaticMarkup(<ErrorPage error={new Error("secret detail")} retry={() => {}} />);
    expect(html.startsWith("<main")).toBe(true);
    expect(html.match(/<h1/g)).toHaveLength(1);
    expect(html).toContain("Nie udało się wczytać katalogu");
    expect(html).toContain("Sklep jest chwilowo niedostępny. Spróbuj ponownie za chwilę.");
    expect(html).toContain("Spróbuj ponownie</button>");
    expect(html).not.toContain("secret detail");
  });

  it("retries on its button", () => {
    const retry = vi.fn();
    render(<ErrorPage error={new Error("x")} retry={retry} />);
    fireEvent.click(screen.getByRole("button", { name: "Spróbuj ponownie" }));
    expect(retry).toHaveBeenCalledTimes(1);
  });

  it("reports an error of the browser without digest once the SDK is started", async () => {
    const { startBrowserSentry } = await lazyModule();
    const { default: Page } = await import("./error");
    await startBrowserSentry(config);
    const error = new TypeError("x is undefined");

    render(<Page error={error} retry={() => {}} />);

    await waitFor(() => expect(browser.reportBrowserError).toHaveBeenCalledWith(error));
    expect(browser.reportBrowserError).toHaveBeenCalledTimes(1);
  });

});

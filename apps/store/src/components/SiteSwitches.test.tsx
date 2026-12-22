// @vitest-environment jsdom
import { cleanup, render, screen } from "@testing-library/react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { startBrowserSentry } from "@/observability/lazy";
import type { SiteSwitches } from "@/site-switches";
import { DemoNotice, SiteSwitchesProvider, useSiteSwitches } from "./SiteSwitches";

vi.mock("@/observability/lazy", () => ({ startBrowserSentry: vi.fn(async () => {}) }));

const NOTICE = "Sklep demonstracyjny: płatności i zamówienia są symulowane, nic nie zostanie wysłane ani pobrane.";

const HEIGHT_PROPERTY = "--demo-notice-height";

/** jsdom has no ResizeObserver: this one remembers the callbacks, so a test can report a new size of the bar. */
const resizeCallbacks = new Set<() => void>();
class FakeResizeObserver {
  private readonly callback: () => void;
  constructor(callback: () => void) {
    this.callback = callback;
  }
  observe() {
    resizeCallbacks.add(this.callback);
  }
  disconnect() {
    resizeCallbacks.delete(this.callback);
  }
}

beforeEach(() => {
  vi.stubGlobal("ResizeObserver", FakeResizeObserver);
  vi.mocked(startBrowserSentry).mockClear();
});

afterEach(() => {
  cleanup();
  resizeCallbacks.clear();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

function Probe() {
  const { customerAccounts } = useSiteSwitches();
  return <p data-testid="probe">{`${customerAccounts}`}</p>;
}

const SWITCHES: SiteSwitches = { demoNotice: false, customerAccounts: true, sentry: null };

const page = (switches: Partial<SiteSwitches> = {}) => (
  <SiteSwitchesProvider switches={{ ...SWITCHES, ...switches }}>
    <DemoNotice />
    <Probe />
  </SiteSwitchesProvider>
);

describe("DemoNotice", () => {
  it("shows the demo bar with the exact text when the store is a demo", () => {
    render(page({ demoNotice: true }));

    expect(screen.getByText(NOTICE).textContent).toBe(NOTICE);
  });

  it("publishes its height for the room at the end of the page and the scroll padding, follows a resize, and removes it", () => {
    let height = 48;
    vi.spyOn(HTMLElement.prototype, "offsetHeight", "get").mockImplementation(() => height);
    const { unmount } = render(page({ demoNotice: true }));
    screen.getByRole("note");

    expect(document.documentElement.style.getPropertyValue(HEIGHT_PROPERTY)).toBe("48px");
    height = 72;
    resizeCallbacks.forEach((callback) => callback());
    expect(document.documentElement.style.getPropertyValue(HEIGHT_PROPERTY)).toBe("72px");
    unmount();
    expect(document.documentElement.style.getPropertyValue(HEIGHT_PROPERTY)).toBe("");
  });

  it("publishes no height and shows no bar when the store is not a demo", () => {
    render(page());

    expect(screen.queryByText(NOTICE)).toBeNull();
    expect(document.documentElement.style.getPropertyValue(HEIGHT_PROPERTY)).toBe("");
  });

  it("is in the HTML of the server, as the switches of the deployment are", () => {
    expect(renderToStaticMarkup(page({ demoNotice: true }))).toContain(NOTICE);
    expect(renderToStaticMarkup(page())).not.toContain("Sklep demonstracyjny");
  });
});

describe("SiteSwitchesProvider", () => {
  it("gives the switches to all the components under it", () => {
    render(page({ demoNotice: true, customerAccounts: false }));

    expect(screen.getByTestId("probe").textContent).toBe("false");
    expect(screen.getByText(NOTICE)).toBeTruthy();
  });

  it("gives the state of a store without the variables, bar off and accounts on, when nothing is provided", () => {
    render(<Probe />);
    expect(screen.getByTestId("probe").textContent).toBe("true");
  });
});

describe("Sentry in the browser", () => {
  const sentry = { dsn: "https://public@o1.ingest.de.sentry.io/2", environment: "demo", release: "abc123" };

  it("starts the SDK with the configuration of the HTML, once", () => {
    const { rerender } = render(page({ sentry }));
    rerender(page({ sentry }));

    expect(startBrowserSentry).toHaveBeenCalledTimes(1);
    expect(startBrowserSentry).toHaveBeenCalledWith(sentry);
  });

  it("does not start the SDK without a configuration (no DSN)", () => {
    render(page());

    expect(startBrowserSentry).not.toHaveBeenCalled();
  });
});

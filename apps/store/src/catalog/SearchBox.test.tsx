// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { hydrateRoot } from "react-dom/client";
import { renderToStaticMarkup, renderToString } from "react-dom/server";
import { use } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const nav = vi.hoisted(() => ({ pathname: "/", pending: null as Promise<void> | null, push: vi.fn() }));
vi.mock("next/navigation", () => ({
  // While `pending` is set the hook suspends, like it does on a page rendered without the address.
  usePathname: () => {
    if (nav.pending) use(nav.pending);
    return nav.pathname;
  },
  useRouter: () => ({ push: nav.push }),
}));

import { SearchBox } from "./SearchBox";

beforeEach(() => {
  nav.pathname = "/";
  nav.pending = null;
  nav.push.mockReset();
});
afterEach(() => {
  cleanup();
  document.body.innerHTML = "";
});

const field = () => screen.getByRole("searchbox", { name: "Szukaj produktów" }) as HTMLInputElement;

describe("SearchBox", () => {
  it("is a plain GET search form to /szukaj with the phrase in `q` (the target of a browser without JavaScript)", () => {
    render(<SearchBox />);
    const form = screen.getByRole("search") as HTMLFormElement;
    expect(form.tagName).toBe("FORM");
    expect(form.method).toBe("get"); // the default, so the attribute may be absent
    expect(form.getAttribute("action")).toBe("/szukaj");
    expect(field().getAttribute("name")).toBe("q");
    expect(field().type).toBe("search");
    expect(screen.getByRole("button", { name: "Szukaj" }).getAttribute("type")).toBe("submit");
  });

  it("goes to the address of the normalized phrase on submit, without the reload of the form", () => {
    render(<SearchBox />);
    fireEvent.change(field(), { target: { value: "  kurtka zimowa/x  " } });
    expect(fireEvent.submit(screen.getByRole("search"))).toBe(false); // preventDefault was called
    expect(nav.push).toHaveBeenCalledExactlyOnceWith("/szukaj/kurtka%20zimowa%2Fx");
  });

  it("goes to /szukaj for an empty phrase", () => {
    render(<SearchBox />);
    fireEvent.change(field(), { target: { value: "   " } });
    fireEvent.submit(screen.getByRole("search"));
    expect(nav.push).toHaveBeenCalledExactlyOnceWith("/szukaj");
  });

  it("is empty on other pages", () => {
    nav.pathname = "/bieganie/buty/2";
    render(<SearchBox />);
    expect(field().value).toBe("");
  });

  it("shows the phrase of the address on /szukaj/<phrase>, decoded, also on its later pages", () => {
    nav.pathname = "/szukaj/kurtka%20zimowa%2Fx";
    render(<SearchBox />);
    expect(field().value).toBe("kurtka zimowa/x");
    cleanup();
    nav.pathname = "/szukaj/kurtka/3";
    render(<SearchBox />);
    expect(field().value).toBe("kurtka");
  });

  it("stays empty on /szukaj without a phrase and on an address that is no search", () => {
    for (const pathname of ["/szukaj", "/szukaj/%E0%A4%A", "/szukaj/kurtka/x"]) {
      cleanup();
      nav.pathname = pathname;
      render(<SearchBox />);
      expect(field().value, pathname).toBe("");
    }
  });

  it("is in the HTML for a browser without JavaScript", () => {
    const html = renderToStaticMarkup(<SearchBox />);
    expect(html).toContain('action="/szukaj"');
    expect(html).toContain('name="q"');
  });

  it("hydrates the field of the page HTML in place, so what was typed before the hydration stays", async () => {
    // The server does not have the address (a product page), so the header is the fallback in the HTML.
    nav.pending = new Promise<void>(() => {});
    const container = document.createElement("div");
    document.body.append(container);
    container.innerHTML = renderToString(<SearchBox />);
    const typed = container.querySelector("input") as HTMLInputElement;
    typed.value = "spiwor";
    nav.pending = null;
    await act(async () => {
      hydrateRoot(container, <SearchBox />, { onRecoverableError: () => {} });
    });
    expect(container.querySelector("input")).toBe(typed);
    expect(typed.value).toBe("spiwor");
  });

  it("puts the phrase of /szukaj/<phrase> into the field without replacing it", async () => {
    nav.pathname = "/szukaj/kurtka";
    const { rerender } = render(<SearchBox />);
    const before = field();
    expect(before.value).toBe("kurtka");
    nav.pathname = "/szukaj/plecak";
    rerender(<SearchBox />);
    expect(field()).toBe(before);
    expect(field().value).toBe("plecak");
  });

  it("leaves what is typed alone while the phrase of the address does not change (another page of the same search)", () => {
    nav.pathname = "/szukaj/kurtka";
    const { rerender } = render(<SearchBox />);
    fireEvent.change(field(), { target: { value: "kurtka zimowa" } });
    nav.pathname = "/szukaj/kurtka/2";
    rerender(<SearchBox />);
    expect(field().value).toBe("kurtka zimowa");
  });

  it("empties the field when leaving the search", () => {
    nav.pathname = "/szukaj/kurtka";
    const { rerender } = render(<SearchBox />);
    nav.pathname = "/buty";
    rerender(<SearchBox />);
    expect(field().value).toBe("");
  });
});

describe("SearchBox where the row of the header has no room for the field (1024 to 1279 px)", () => {
  const toggle = () => screen.getByRole("button", { name: "Wyszukiwarka" });
  const form = () => screen.getByRole("search") as HTMLFormElement;

  it("has one form and a closed button that controls it; the button is the one that comes first in the document", () => {
    render(<SearchBox />);
    expect(screen.getAllByRole("search")).toHaveLength(1);
    expect(toggle().getAttribute("aria-expanded")).toBe("false");
    expect(toggle().getAttribute("aria-controls")).toBe(form().id);
    expect(form().getAttribute("data-state")).toBe("closed");
    expect(toggle().compareDocumentPosition(form()) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it("opens the form with the button and moves the focus to the field", () => {
    render(<SearchBox />);
    fireEvent.click(toggle());
    expect(toggle().getAttribute("aria-expanded")).toBe("true");
    expect(form().getAttribute("data-state")).toBe("open");
    expect(document.activeElement).toBe(field());
    fireEvent.click(toggle());
    expect(toggle().getAttribute("aria-expanded")).toBe("false");
  });

  it("closes with Escape from the field and gives the focus back to the button", () => {
    render(<SearchBox />);
    fireEvent.click(toggle());
    fireEvent.keyDown(field(), { key: "Escape" });
    expect(toggle().getAttribute("aria-expanded")).toBe("false");
    expect(form().getAttribute("data-state")).toBe("closed");
    expect(document.activeElement).toBe(toggle());
  });

  it("closes with the cross of the panel and gives the focus back to the button", () => {
    render(<SearchBox />);
    fireEvent.click(toggle());
    fireEvent.click(screen.getByRole("button", { name: "Zamknij wyszukiwarkę" }));
    expect(toggle().getAttribute("aria-expanded")).toBe("false");
    expect(form().getAttribute("data-state")).toBe("closed");
    expect(document.activeElement).toBe(toggle());
  });

  it("leaves Escape alone while it is closed", () => {
    render(<SearchBox />);
    toggle().focus();
    fireEvent.keyDown(toggle(), { key: "Escape" });
    expect(toggle().getAttribute("aria-expanded")).toBe("false");
  });

  it("closes when the form is sent, when the focus leaves for the page, and when the page is clicked; not when the focus moves inside", () => {
    render(
      <>
        <SearchBox />
        {/* eslint-disable-next-line @next/next/no-html-link-for-pages -- a plain link outside the store pages; the catch-all app/[...path] matches every path */}
        <a href="/inne">Inny link</a>
      </>,
    );
    fireEvent.click(toggle());
    fireEvent.blur(field(), { relatedTarget: screen.getByRole("button", { name: "Szukaj" }) });
    expect(toggle().getAttribute("aria-expanded")).toBe("true");
    fireEvent.blur(field(), { relatedTarget: screen.getByRole("link", { name: "Inny link" }) });
    expect(toggle().getAttribute("aria-expanded")).toBe("false");

    fireEvent.click(toggle());
    fireEvent.mouseDown(document.body);
    expect(toggle().getAttribute("aria-expanded")).toBe("false");

    fireEvent.click(toggle());
    fireEvent.submit(form());
    expect(toggle().getAttribute("aria-expanded")).toBe("false");
  });

  it("gives the focus to the button when the form is sent from the open panel, so it does not fall to the body", () => {
    render(<SearchBox />);
    fireEvent.click(toggle());
    expect(document.activeElement).toBe(field());
    fireEvent.submit(form());
    expect(toggle().getAttribute("aria-expanded")).toBe("false");
    expect(document.activeElement).toBe(toggle());
  });

  it("works without JavaScript: the form is in the HTML and a noscript style shows it as a row of the header, the button hidden", () => {
    const html = renderToStaticMarkup(<SearchBox />);
    expect(html).toContain('action="/szukaj"');
    expect(html).toMatch(/<noscript><style>[^<]*#header-search-form[^<]*display: flex !important[^<]*#header-search-toggle[^<]*display: none !important/);
  });
});


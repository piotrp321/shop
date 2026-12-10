import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { STORE_NAME } from "@/site";
import { TREE } from "./fixtures";
import { SiteFooter } from "./SiteFooter";

const SERVICE = ["/kontakt", "/dostawa-i-platnosci", "/zwroty-i-reklamacje", "/konto/zamowienia"];
const ABOUT = ["/o-demo", "/regulamin", "/polityka-prywatnosci"];
const hrefs = (html: string) => [...html.matchAll(/href="([^"]*)"/g)].map((match) => match[1]);
const text = (html: string) =>
  html
    .replace(/<[^>]*>/g, "")
    .replace(/\s+/g, " ")
    .trim();
const nav = (html: string, label: string) => new RegExp(`<nav aria-label="${label}"[^>]*>(.*?)</nav>`).exec(html)?.[1];

beforeEach(() => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date("2031-06-15T12:00:00Z"));
});
afterEach(() => vi.useRealTimers());

describe("SiteFooter", () => {
  it("is a footer with the brand linking to the home page, named by the store name", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    expect(html).toMatch(/^<footer/);
    expect(html).toMatch(new RegExp(`<a[^>]*href="/"[^>]*><span aria-hidden="true"[\\s\\S]*?</span>${STORE_NAME}</a>`));
  });

  it("links the departments of the tree in its order, each with its categories of the second level only", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    expect(html).toContain('<h2 id="footer-departments"');
    // The department link from `md`, then „Wszystko z działu” (on a phone the name opens the section) and its categories.
    expect(hrefs(nav(html, "Bieganie") ?? "")).toEqual(["/bieganie", "/bieganie", "/bieganie/buty", "/bieganie/odziez"]);
    expect(hrefs(nav(html, "Rower") ?? "")).toEqual(["/rower", "/rower", "/rower/kaski"]);
    expect(html.indexOf('aria-label="Bieganie"')).toBeLessThan(html.indexOf('aria-label="Rower"'));
    expect(html).not.toContain("Trailowe");
  });

  it("links the customer service pages and the information pages in navigations of their own, each with an h2", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    expect(hrefs(nav(html, "Obsługa klienta") ?? "")).toEqual(SERVICE);
    expect(hrefs(nav(html, "Informacje") ?? "")).toEqual(ABOUT);
    expect([...(nav(html, "Informacje") ?? "").matchAll(/<(h2|a)[^>]*>([^<]*)</g)].map((match) => match[2])).toEqual([
      "Informacje",
      "O demo",
      "Regulamin",
      "Polityka prywatności",
    ]);
  });

  it.each([
    ["could not be read", null],
    ["is empty", []],
  ])("has the brand and the page links, without the departments, when the tree %s", (_, categories) => {
    const html = renderToStaticMarkup(<SiteFooter categories={categories} />);
    expect(html).not.toContain("footer-departments");
    expect(hrefs(html)).toEqual(["/", ...SERVICE, ...ABOUT]);
  });

  it("shows one line with the current year, the store name and the photo credit", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    expect(text(html)).toContain(`© 2031 ${STORE_NAME} · Zdjęcia: Unsplash`);
  });
});

import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { STORE_NAME } from "@/site";
import { TREE } from "./fixtures";
import { SiteFooter } from "./SiteFooter";

// The pages of app/o-demo and app/polityka-prywatnosci.
const INFO_LINKS = ["/o-demo", "/polityka-prywatnosci"];
const hrefs = (html: string) => [...html.matchAll(/href="([^"]*)"/g)].map((match) => match[1]);
const text = (html: string) => html.replace(/<[^>]*>/g, "").replace(/\s+/g, " ").trim();

beforeEach(() => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date("2031-06-15T12:00:00Z"));
});
afterEach(() => vi.useRealTimers());

describe("SiteFooter", () => {
  it("is a footer with the wordmark linking to the home page", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    expect(html).toMatch(/^<footer/);
    expect(html).toMatch(new RegExp(`<a[^>]*href="/"[^>]*><svg[^>]*aria-hidden="true"[\\s\\S]*?</svg>${STORE_NAME}</a>`));
  });

  it("links the top-level departments of the tree, in the order of the tree, and nothing deeper", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    expect(html).toContain('aria-label="Linki w stopce"');
    expect(hrefs(html)).toEqual(["/", "/bieganie", "/rower", ...INFO_LINKS]);
    expect(html).not.toContain("Trailowe");
  });

  it("links the pages about the demo and the privacy policy in a navigation of their own", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    const info = /<nav aria-label="Informacje">(.*?)<\/nav>/.exec(html)?.[1] ?? "";
    expect(hrefs(info)).toEqual(INFO_LINKS);
    expect([...info.matchAll(/<a[^>]*>([^<]*)<\/a>/g)].map((match) => match[1])).toEqual(["O demo", "Polityka prywatności"]);
  });

  it("has only the wordmark and the information links, without the departments, when the tree could not be read", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={null} />);
    expect(hrefs(html)).toEqual(["/", ...INFO_LINKS]);
    expect(html).not.toContain('aria-label="Linki w stopce"');
  });

  it("has no navigation of the departments for an empty tree", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={[]} />);
    expect(html).not.toContain('aria-label="Linki w stopce"');
    expect(hrefs(html)).toEqual(["/", ...INFO_LINKS]);
  });

  it("shows one line with the current year, the store name and the photo credit", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    expect(text(html)).toContain(`© 2031 ${STORE_NAME} · Zdjęcia: Unsplash`);
  });

  it("links only to pages that exist: the home page, the departments and the information pages", () => {
    const html = renderToStaticMarkup(<SiteFooter categories={TREE} />);
    expect(hrefs(html).every((href) => href === "/" || ["/bieganie", "/rower"].includes(href) || INFO_LINKS.includes(href))).toBe(true);
  });
});

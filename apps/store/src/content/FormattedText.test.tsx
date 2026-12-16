import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it } from "vitest";
import { FormattedText, paragraphs } from "./FormattedText";

const html = (text: string) => renderToStaticMarkup(<FormattedText text={text} />);

describe("paragraphs", () => {
  it("splits at a blank line, also one with spaces or CRLF, and drops empty ones", () => {
    expect(paragraphs("Jeden\n\nDwa\r\n \r\nTrzy\n\n\n\n")).toEqual(["Jeden", "Dwa", "Trzy"]);
  });

  it("keeps a single line break inside a paragraph", () => {
    expect(paragraphs("Linia 1\nLinia 2")).toEqual(["Linia 1\nLinia 2"]);
  });

  it("is empty for an empty or blank text", () => {
    expect(paragraphs("")).toEqual([]);
    expect(paragraphs(" \n \n ")).toEqual([]);
  });
});

describe("FormattedText", () => {
  it("renders a paragraph for every block of the text", () => {
    expect(html("Pierwszy\n\nDrugi").match(/<p /g)).toHaveLength(2);
  });

  it("makes an http(s) address and an e-mail a link with rel noopener, and the rest text", () => {
    const markup = html("Kod: https://github.com/piotrp321/shop oraz poczta ala@example.com, pa.");
    expect(markup).toContain('<a href="https://github.com/piotrp321/shop" rel="noopener"');
    expect(markup).toContain('<a href="mailto:ala@example.com" rel="noopener"');
    expect(markup).toContain("Kod: ");
    expect(markup).toContain(", pa.");
  });

  it("leaves the punctuation of the sentence out of the address", () => {
    const markup = html("Zobacz (http://example.com/a). Albo http://example.com/b, albo ala@example.com.");
    expect(markup).toContain('href="http://example.com/a"');
    expect(markup).toContain('href="http://example.com/b"');
    expect(markup).toContain('href="mailto:ala@example.com"');
  });

  it("does not link a bare host, another scheme or a bare scheme", () => {
    const markup = html("github.com/x javascript:alert(1) data:text/html,x https:// ftp://example.com");
    expect(markup).not.toContain("<a ");
  });

  it("escapes markup instead of rendering it", () => {
    const markup = html('<script>alert(1)</script> <b>x</b> <a href="javascript:alert(1)">y</a>');
    expect(markup).not.toContain("<script");
    expect(markup).not.toContain("<b>");
    expect(markup).not.toContain('href="javascript');
    expect(markup).toContain("&lt;script&gt;");
  });

  it("keeps Polish letters and an address with a query", () => {
    const markup = html("Żółć: https://example.com/a?b=1&c=2");
    expect(markup).toContain("Żółć: ");
    expect(markup).toContain('href="https://example.com/a?b=1&amp;c=2"');
  });
});

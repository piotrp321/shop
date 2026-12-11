import type { Metadata } from "next";
import type { JSX } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it } from "vitest";
import { CONTACT_EMAIL } from "@/legal/operator";
import Delivery, { metadata as deliveryMetadata } from "./dostawa-i-platnosci/page";
import Contact, { metadata as contactMetadata } from "./kontakt/page";
import Terms, { metadata as termsMetadata } from "./regulamin/page";
import Returns, { metadata as returnsMetadata } from "./zwroty-i-reklamacje/page";

const text = (markup: string) => markup.replace(/<[^>]*>/g, " ").replace(/\s+/g, " ").trim();

const PAGES: [string, () => JSX.Element, Metadata, string][] = [
  ["Kontakt", Contact, contactMetadata, "Kontakt"],
  ["Dostawa i płatności", Delivery, deliveryMetadata, "płatność jest symulowana"],
  ["Zwroty i reklamacje", Returns, returnsMetadata, "demo"],
  ["Regulamin", Terms, termsMetadata, "To nie jest regulamin sprzedaży."],
];

describe("the information pages of the footer", () => {
  it.each(PAGES)("%s has its own title, one h1 that names the page and the path back to the list", (title, Page, metadata, claim) => {
    const markup = renderToStaticMarkup(<Page />);
    expect(metadata.title).toBe(title);
    expect([...markup.matchAll(/<h1[^>]*>(.*?)<\/h1>/g)].map((match) => match[1])).toEqual([title]);
    expect(markup).toMatch(/<nav aria-label="Ścieżka">[\s\S]*?<a[^>]*href="\/"[^>]*>Wszystkie produkty<\/a>[\s\S]*?<span aria-current="page"[^>]*>/);
    expect(text(markup)).toContain(claim);
  });

  it("links the contact page to the pages of the customer service and to the e-mail of the operator", () => {
    const markup = renderToStaticMarkup(<Contact />);
    for (const href of ["/konto/zamowienia", "/dostawa-i-platnosci", "/zwroty-i-reklamacje", "/o-demo", "/regulamin", "/polityka-prywatnosci"]) {
      expect(markup).toContain(`href="${href}"`);
    }
    expect(markup).toContain(`href="mailto:${CONTACT_EMAIL}"`);
  });

  it("names no prices of delivery: the checkout shows the methods and their costs from the API", () => {
    expect(text(renderToStaticMarkup(<Delivery />))).not.toMatch(/\d+[,.]\d{2}\s*zł/);
  });
});

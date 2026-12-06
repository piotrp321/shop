import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it } from "vitest";
import { CONTACT_EMAIL, OPERATOR } from "@/legal/operator";
import AboutDemo, { metadata, revalidate } from "./page";

const html = () => renderToStaticMarkup(<AboutDemo />);
const text = (markup: string) => markup.replace(/<[^>]*>/g, " ").replace(/\s+/g, " ").trim();

describe("the page about the demo", () => {
  it("has its own title and one heading", () => {
    expect(metadata.title).toBe("O demo");
    expect(html().match(/<h1/g)).toHaveLength(1);
  });

  it("says it is a demo where payments are simulated and no order is fulfilled", () => {
    const content = text(html());
    expect(content).toContain("serwis demonstracyjny");
    expect(content).toContain("Płatności są symulowane");
    expect(content).toContain("Zamówienia nie są realizowane");
  });

  it("names who runs the service, how to reach them, and links the privacy policy", () => {
    const markup = html();
    expect(text(markup)).toContain(OPERATOR);
    expect(markup).toContain(`href="mailto:${CONTACT_EMAIL}"`);
    expect(markup).toContain('href="/polityka-prywatnosci"');
  });

  it("is regenerated at most once an hour, so the menu of the layout comes back after a restart of the store", () => {
    expect(revalidate).toBe(3600);
  });
});

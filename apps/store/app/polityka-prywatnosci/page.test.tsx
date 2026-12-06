import { readdirSync, readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { join } from "node:path";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it } from "vitest";
import { CONTACT_EMAIL, OPERATOR } from "@/legal/operator";
import PrivacyPolicy, { metadata, revalidate } from "./page";

const html = () => renderToStaticMarkup(<PrivacyPolicy />);
const text = (markup: string) => markup.replace(/<[^>]*>/g, " ").replace(/\s+/g, " ").trim();

describe("the privacy policy", () => {
  it("has its own title and one heading", () => {
    expect(metadata.title).toBe("Polityka prywatności");
    expect(html().match(/<h1/g)).toHaveLength(1);
  });

  it("names the controller and the contact", () => {
    const markup = html();
    expect(text(markup)).toContain(OPERATOR);
    expect(markup).toContain(`href="mailto:${CONTACT_EMAIL}"`);
  });

  it("lists the data of the checkout and of the account, the purpose and the retention", () => {
    const content = text(html());
    for (const data of ["e-mail", "imię i nazwisko", "telefon", "adres dostawy"]) {
      expect(content).toContain(data);
    }
    expect(content).toContain("30 dni");
    expect(content).toContain("7 dni");
  });

  it("names the recipients: the hosting, Cloudflare, Brevo for the e-mails of the accounts, the error and log services", () => {
    const content = text(html());
    for (const recipient of ["OVH", "Cloudflare", "Brevo", "Grafana Cloud", "Sentry"]) {
      expect(content).toContain(recipient);
    }
  });

  it("names as necessary every cookie the code of the store declares, so a new cookie cannot be left out", () => {
    const src = fileURLToPath(new URL("../../src", import.meta.url));
    const declared = readdirSync(src, { recursive: true, encoding: "utf8" })
      .filter((file) => /\.tsx?$/.test(file) && !/\.test\.tsx?$/.test(file))
      .flatMap((file) => [...readFileSync(join(src, file), "utf8").matchAll(/_COOKIE = "([^"]+)"/g)].map((match) => match[1]));
    expect(declared.length).toBeGreaterThan(0);
    const content = text(html());
    for (const cookie of declared) {
      expect(content).toContain(cookie);
    }
    expect(content).toContain("wyłącznie ciasteczek niezbędnych");
  });

  it("lists the rights of the person and the authority to complain to", () => {
    const content = text(html());
    expect(content).toContain("sprzeciwu");
    expect(content).toContain("Prezesa Urzędu Ochrony Danych Osobowych");
  });

  it("is regenerated at most once an hour, so the menu of the layout comes back after a restart of the store", () => {
    expect(revalidate).toBe(3600);
  });
});

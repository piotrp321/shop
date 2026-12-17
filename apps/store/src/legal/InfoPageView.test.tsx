import { InfoIcon } from "lucide-react";
import { renderToStaticMarkup } from "react-dom/server";
import { beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/content/load-content", () => ({ loadInfoPageForRequest: vi.fn() }));
vi.mock("next/navigation", () => ({
  notFound: () => {
    throw new Error("NEXT_HTTP_ERROR_FALLBACK;404");
  },
}));

import { makeInfoPage } from "@/content/fixtures";
import { loadInfoPageForRequest as loadPage } from "@/content/load-content";
import { InfoPageView, infoPageMetadata } from "./InfoPageView";

const render = async () => renderToStaticMarkup(await InfoPageView({ slug: "o-demo", icon: InfoIcon, label: "O nas" }));

beforeEach(() => {
  vi.mocked(loadPage).mockReset();
});

describe("InfoPageView", () => {
  it("renders the title as the one h1, the lead and a section per heading with its paragraphs", async () => {
    vi.mocked(loadPage).mockResolvedValue(
      makeInfoPage({ title: "O demo", lead: "Krótko o demo.", sections: [{ heading: "Jak działa", body: "Pierwszy akapit.\n\nDrugi akapit." }, { heading: "Kto", body: "Piotr" }] }),
    );
    const markup = await render();
    expect([...markup.matchAll(/<h1[^>]*>(.*?)<\/h1>/g)].map((match) => match[1])).toEqual(["O demo"]);
    expect([...markup.matchAll(/<h2[^>]*>(.*?)<\/h2>/g)].map((match) => match[1])).toEqual(["Jak działa", "Kto"]);
    expect(markup).toContain("Krótko o demo.");
    expect(markup).toContain("Pierwszy akapit.");
    expect(markup).toContain("Drugi akapit.");
    expect(markup).toMatch(/<nav aria-label="Ścieżka">[\s\S]*Strona główna[\s\S]*aria-current="page"/);
    expect(loadPage).toHaveBeenCalledExactlyOnceWith("o-demo");
  });

  it("makes the addresses and e-mails of the text links and shows no HTML of the text", async () => {
    vi.mocked(loadPage).mockResolvedValue(
      makeInfoPage({ lead: "Pisz na ala@example.com", sections: [{ heading: "Kod", body: 'Repozytorium: https://github.com/x/y <img src=x onerror=alert(1)>' }] }),
    );
    const markup = await render();
    expect(markup).toContain('href="mailto:ala@example.com"');
    expect(markup).toContain('href="https://github.com/x/y"');
    expect(markup).not.toContain("<img");
    expect(markup).toContain("&lt;img src=x onerror=alert(1)&gt;");
  });

  it("has no lead block without a lead", async () => {
    vi.mocked(loadPage).mockResolvedValue(makeInfoPage({ lead: "", sections: [{ heading: "A", body: "B" }] }));
    expect(await render()).not.toContain("max-w-[40rem]");
  });

  it("is a 404 when the API has no such page", async () => {
    vi.mocked(loadPage).mockResolvedValue(null);
    await expect(render()).rejects.toThrow("404");
  });

  it("is an error of the page when the read fails", async () => {
    vi.mocked(loadPage).mockRejectedValue(new Error("GET /api/v1/content/pages/o-demo failed with status 503."));
    await expect(render()).rejects.toThrow("503");
  });
});

describe("infoPageMetadata", () => {
  it("takes the title and the description from the content: the lead", async () => {
    vi.mocked(loadPage).mockResolvedValue(makeInfoPage({ title: "Regulamin", lead: "Zasady serwisu.", sections: [{ heading: "A", body: "Inny tekst" }] }));
    expect(await infoPageMetadata("regulamin")).toEqual({ title: "Regulamin | Worf", description: "Zasady serwisu." });
  });

  it("falls back to the first paragraph of the page and shortens a long one with an ellipsis", async () => {
    vi.mocked(loadPage).mockResolvedValue(makeInfoPage({ title: "T", lead: "", sections: [{ heading: "A", body: `${"ż".repeat(250)}\n\nDrugi` }] }));
    const { description } = await infoPageMetadata("regulamin");
    expect(Array.from(description as string)).toHaveLength(200);
    expect(description).toMatch(/ż…$/);
  });

  it("has no description for an empty page and none at all for a missing one", async () => {
    vi.mocked(loadPage).mockResolvedValue(makeInfoPage({ title: "T" }));
    expect(await infoPageMetadata("regulamin")).toEqual({ title: "T | Worf" });
    vi.mocked(loadPage).mockResolvedValue(null);
    expect(await infoPageMetadata("regulamin")).toEqual({});
  });
});

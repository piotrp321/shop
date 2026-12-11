import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";

vi.mock("next/navigation", () => ({
  usePathname: () => "/szukaj/kurtki",
  useRouter: () => ({ push: vi.fn() }),
}));

import SearchSlot from "./page";

const props = (phrase: string, page?: string[]) => ({ params: Promise.resolve({ phrase, page }) }) as unknown as PageProps<"/szukaj/[phrase]/[[...page]]">;

const fieldOf = (html: string) => html.match(/<input[^>]*id="header-search"[^>]*>/)?.[0];

describe("the search slot of the header on /szukaj/<phrase>", () => {
  it("puts the phrase of the path, decoded, into the field of the server HTML, on every page of the search", async () => {
    expect(fieldOf(renderToStaticMarkup(await SearchSlot(props("kurtki"))))).toContain('value="kurtki"');
    expect(fieldOf(renderToStaticMarkup(await SearchSlot(props("kurtka%20zimowa", ["2"]))))).toContain('value="kurtka zimowa"');
  });

  // No `value` attribute at all, so no page HTML carries a `name="q" value=` that the pages which are no search must not have.
  it("leaves the field without a value for an address that is no search (not decodable, not normalised, a bad page)", async () => {
    for (const [phrase, page] of [["%E0%A4%A"], ["%20kurtka"], ["kurtka", ["x"]], ["kurtka", ["1"]]] as const) {
      expect(fieldOf(renderToStaticMarkup(await SearchSlot(props(phrase, page ? [...page] : undefined)))), phrase).not.toContain("value=");
    }
  });
});

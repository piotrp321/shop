import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it, vi } from "vitest";

vi.mock("next/navigation", () => ({
  usePathname: () => "/szukaj",
  useRouter: () => ({ push: vi.fn() }),
}));

import DefaultSearch from "../default";
import SearchFormSlot from "./page";

const fieldOf = (html: string) => html.match(/<input[^>]*id="header-search"[^>]*>/)?.[0];

describe("the search slot of the header without a phrase", () => {
  // No `value` attribute at all, so no page HTML carries a `name="q" value=` the pages which are no search must not have.
  it("is the field without a value on /szukaj", () => {
    expect(fieldOf(renderToStaticMarkup(<SearchFormSlot />))).not.toContain("value=");
  });

  it("is the field without a value on every other page", () => {
    expect(fieldOf(renderToStaticMarkup(<DefaultSearch />))).not.toContain("value=");
  });
});

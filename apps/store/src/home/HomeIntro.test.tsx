// @vitest-environment jsdom
import { cleanup, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { makeOffer, makeProduct, node } from "@/catalog/fixtures";
import { makeBanner } from "@/content/fixtures";
import { departmentTiles } from "./departments";
import { type HomeIntroData, slidesOf } from "./home-data";
import { hasIntro, HomeIntro } from "./HomeIntro";

beforeEach(() => {
  vi.stubGlobal("matchMedia", () => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const TREE = [node("bieganie", "Bieganie", [node("buty", "Buty"), node("odziez", "Odzież")]), node("turystyka", "Turystyka"), node("kemping", "Kemping")];
const data = (overrides: Partial<HomeIntroData> = {}): HomeIntroData => ({
  slides: slidesOf([makeBanner(1)]),
  departments: departmentTiles(TREE, ["bieganie", "turystyka", "kemping"]),
  sections: [],
  ...overrides,
});

describe("HomeIntro: the hero", () => {
  it("has the one h1 of the page: the title of the first banner, with its text and its link", () => {
    render(<HomeIntro {...data({ slides: slidesOf([makeBanner(1), makeBanner(2)]) })} />);
    expect(screen.getAllByRole("heading", { level: 1 }).map((heading) => heading.textContent)).toEqual(["Baner 1"]);
    expect(screen.getByText("Tekst banera 1")).toBeTruthy();
    expect(screen.getByRole("link", { name: "Zobacz 1" }).getAttribute("href")).toBe("/baner-1");
  });

  it("links „Wszystkie produkty” to the listing under the board", () => {
    render(<HomeIntro {...data()} />);
    expect(screen.getByRole("link", { name: "Wszystkie produkty" }).getAttribute("href")).toBe("#wszystkie-produkty");
  });

  it("gives the loading priority to the photo of the first banner only", () => {
    const { container } = render(<HomeIntro {...data({ slides: slidesOf([makeBanner(1), makeBanner(2)]) })} />);
    expect(container.querySelectorAll('img[fetchpriority="high"]')).toHaveLength(1);
  });
});

describe("HomeIntro: the departments", () => {
  it("lists the featured categories beside the hero and in the circles, in the order of the content", () => {
    render(<HomeIntro {...data()} />);
    for (const label of ["Działy sklepu", "Działy w skrócie"]) {
      const links = within(screen.getByRole("navigation", { name: label })).getAllByRole("link");
      expect(links.map((link) => link.getAttribute("href")), label).toEqual(["/bieganie", "/turystyka", "/kemping"]);
    }
  });

  it("makes the two first departments the tiles beside the hero, with their categories as the text", () => {
    const { container } = render(<HomeIntro {...data()} />);
    const tiles = [...container.querySelectorAll("a.group")].filter((link) => link.closest("nav") === null && link.closest("section") === null);
    expect(tiles.map((tile) => tile.getAttribute("href"))).toEqual(["/bieganie", "/turystyka"]);
    expect(tiles[0]!.textContent).toContain("Buty, Odzież");
  });

  it("has a card for every featured category: the name in an h3 that links to it, under the h2 „Działy”, with up to three categories", () => {
    render(<HomeIntro {...data()} />);
    const section = screen.getByRole("region", { name: "Działy" });
    const names = within(section).getAllByRole("heading", { level: 3 });
    expect(names.map((heading) => within(heading).getByRole("link").getAttribute("href"))).toEqual(["/bieganie", "/turystyka", "/kemping"]);
    const card = names[0]!.closest("article")!;
    expect(
      within(card)
        .getAllByRole("link")
        .map((link) => link.textContent),
    ).toEqual(["Bieganie", "Buty", "Odzież"]);
  });

  it("has no image of a department: a category has no photo", () => {
    const { container } = render(<HomeIntro {...data({ slides: [] })} />);
    expect(container.querySelectorAll("img")).toHaveLength(0);
  });
});

describe("HomeIntro without banners, departments or sections", () => {
  it("has nothing to show (the listing keeps the h1), so no empty frame", () => {
    expect(hasIntro(data({ slides: [], departments: [], sections: [] }))).toBe(false);
    expect(hasIntro(data({ slides: [] }))).toBe(true);
  });

  it("has no board without banners: the circles and the cards of the departments, the h1 out of sight", () => {
    render(<HomeIntro {...data({ slides: [] })} />);
    expect(screen.queryByRole("navigation", { name: "Działy sklepu" })).toBeNull();
    expect(screen.queryByRole("region", { name: /Oferty/ })).toBeNull();
    expect(screen.getByRole("navigation", { name: "Działy w skrócie" })).toBeTruthy();
    expect(screen.getByRole("heading", { level: 1 }).className).toContain("sr-only");
  });

  it("has only the hero without featured categories", () => {
    render(<HomeIntro {...data({ departments: [] })} />);
    expect(screen.queryByRole("navigation", { name: "Działy w skrócie" })).toBeNull();
    expect(screen.queryByRole("region", { name: "Działy" })).toBeNull();
    expect(screen.getByRole("heading", { level: 1, name: "Baner 1" })).toBeTruthy();
  });
});

describe("HomeIntro: the product sections", () => {
  const section = { id: "s1", title: "Nowości", href: "/?sort=najnowsze", products: [makeProduct(1), makeProduct(2)], offers: { [makeProduct(1).id]: makeOffer(1), [makeProduct(2).id]: makeOffer(2) } };

  it("is a region named by its h2 with the cards of its products (h3) and a link to all of them", () => {
    render(<HomeIntro {...data({ sections: [section] })} />);
    const region = screen.getByRole("region", { name: "Nowości" });
    expect(within(region).getAllByRole("heading", { level: 3 }).map((heading) => heading.textContent)).toEqual(["Produkt 1", "Produkt 2"]);
    expect(within(region).getByRole("link", { name: "Zobacz wszystkie" }).getAttribute("href")).toBe("/?sort=najnowsze");
  });

  it("renders the sections in the order of the content", () => {
    render(<HomeIntro {...data({ sections: [section, { ...section, id: "s2", title: "Na biwak" }] })} />);
    expect(screen.getAllByRole("region").map((region) => region.getAttribute("aria-labelledby"))).toContain("home-section-s2");
    const headings = screen.getAllByRole("heading", { level: 2 }).map((heading) => heading.textContent);
    expect(headings.slice(0, 2)).toEqual(["Nowości", "Na biwak"]);
  });
});

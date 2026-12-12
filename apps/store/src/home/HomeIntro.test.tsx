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
  it("has the one h1 of the page, the name of the store outside the carousel, and the titles of the banners as h2, with the text and the link of the first", () => {
    render(<HomeIntro {...data({ slides: slidesOf([makeBanner(1), makeBanner(2)]) })} />);
    expect(screen.getAllByRole("heading", { level: 1 }).map((heading) => heading.textContent)).toEqual(["Worf"]);
    expect(within(screen.getByRole("region", { name: "Oferty sklepu" })).getAllByRole("heading", { level: 2, hidden: true }).map((heading) => heading.textContent)).toEqual(["Baner 1", "Baner 2"]);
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

  it("shows the static photo of a department by the slug of its category, and none for a category without one", () => {
    const { container } = render(<HomeIntro {...data({ slides: [] })} />);
    const circles = within(screen.getByRole("navigation", { name: "Działy w skrócie" }));
    const photoOf = (name: string) => circles.getByRole("link", { name: new RegExp(name) }).querySelector("img");
    expect(photoOf("Bieganie")).not.toBeNull();
    expect(photoOf("Kemping")).toBeNull();
    expect(container.querySelectorAll("img").length).toBeGreaterThan(0);
  });
});

describe("HomeIntro: the product sections", () => {
  const section = (id: string, title: string, href: string | null) => ({ id, title, href, products: [makeProduct(1)], offers: { [makeProduct(1).id]: makeOffer(1) } });

  it("has a link „Zobacz wszystkie” in a section that has a listing, and none in one without (the promotions)", () => {
    render(<HomeIntro {...data({ sections: [section("a", "Nowości", "/?sort=najnowsze"), section("b", "Promocje", null)] })} />);
    const links = (name: string) => within(screen.getByRole("region", { name })).queryAllByRole("link", { name: "Zobacz wszystkie" });
    expect(links("Nowości").map((link) => link.getAttribute("href"))).toEqual(["/?sort=najnowsze"]);
    expect(links("Promocje")).toHaveLength(0);
  });
});

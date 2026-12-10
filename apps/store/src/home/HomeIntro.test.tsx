// @vitest-environment jsdom
import { cleanup, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it } from "vitest";
import { node, TREE } from "@/catalog/fixtures";
import { HomeIntro } from "./HomeIntro";

afterEach(cleanup);

const FULL_TREE = [node("bieganie", "Bieganie"), node("turystyka", "Turystyka"), node("kemping", "Kemping")];
const images = (container: HTMLElement) => [...container.querySelectorAll("img")];

describe("HomeIntro: the hero", () => {
  it("has the one h1 of the page with the text of the mockup and a short text", () => {
    render(<HomeIntro categories={FULL_TREE} />);
    expect(screen.getAllByRole("heading", { level: 1 }).map((heading) => heading.textContent)).toEqual(["Sprzęt na każdy szlak"]);
    expect(screen.getByText("Bieganie, rower, góry i woda. Wszystko, czego potrzebujesz poza miastem, w jednym sklepie.")).toBeTruthy();
  });

  it("links to the department Turystyka by its slug, with the address of the category page", () => {
    render(<HomeIntro categories={[node("turystyka", "Turystyka", [node("plecaki", "Plecaki")])]} />);
    expect(screen.getByRole("link", { name: "Zobacz Turystykę" }).getAttribute("href")).toBe("/turystyka");
  });

  it("has no link when the department is not in the tree", () => {
    render(<HomeIntro categories={TREE} />);
    expect(screen.queryByRole("link", { name: "Zobacz Turystykę" })).toBeNull();
    expect(screen.getByRole("heading", { level: 1, name: "Sprzęt na każdy szlak" })).toBeTruthy();
  });

  it("is one portrait photo (4:5) in three widths, the widest 828, sized for the frame of the hero", () => {
    const { container } = render(<HomeIntro categories={[]} />);
    expect(container.querySelector("picture")).toBeNull();
    const hero = container.querySelector('img[fetchpriority="high"]')!;
    expect(hero.getAttribute("srcset")).toBe(
      "/_next/static/media/hero-portrait-480.webp 480w, /_next/static/media/hero-portrait-640.webp 640w, /_next/static/media/hero-portrait-828.webp 828w",
    );
    expect(hero.getAttribute("src")).toBe("/_next/static/media/hero-portrait-828.webp");
    expect(hero.getAttribute("sizes")).toBe("(min-width: 1280px) 34vw, (min-width: 1024px) 30vw, calc(100vw - 4rem)");
    expect([hero.getAttribute("width"), hero.getAttribute("height")]).toEqual(["828", "1035"]);
  });

  it("describes the photo with the text of the list and loads it with priority (the only image that does)", () => {
    const { container } = render(<HomeIntro categories={FULL_TREE} />);
    const hero = container.querySelector('img[fetchpriority="high"]')!;
    expect(hero.getAttribute("alt")).toBe("Turyści z plecakami idący szlakiem w stronę szczytów");
    expect(hero.getAttribute("loading")).not.toBe("lazy");
    expect(images(container).filter((image) => image.getAttribute("fetchpriority") === "high")).toHaveLength(1);
  });

  it("links „Wszystkie produkty” to the listing under the board", () => {
    render(<HomeIntro categories={[]} />);
    expect(screen.getByRole("link", { name: "Wszystkie produkty" }).getAttribute("href")).toBe("#wszystkie-produkty");
  });
});

describe("HomeIntro: the departments", () => {
  it("lists every root category beside the hero and in the circles, in the order of the tree", () => {
    render(<HomeIntro categories={FULL_TREE} />);
    for (const label of ["Działy sklepu", "Działy w skrócie"]) {
      const links = within(screen.getByRole("navigation", { name: label })).getAllByRole("link");
      expect(
        links.map((link) => [link.textContent, link.getAttribute("href")]),
        label,
      ).toEqual([
        ["Bieganie", "/bieganie"],
        ["Turystyka", "/turystyka"],
        ["Kemping", "/kemping"],
      ]);
    }
  });

  it("has a card for every root category: the name in an h3 that links to it, under the h2 „Działy”, with up to three categories", () => {
    const tree = [
      node("bieganie", "Bieganie", [node("buty", "Buty"), node("odziez", "Odzież"), node("zegarki", "Zegarki"), node("zele", "Żele")]),
      node("kemping", "Kemping"),
    ];
    render(<HomeIntro categories={tree} />);
    const section = screen.getByRole("region", { name: "Działy" });
    const names = within(section).getAllByRole("heading", { level: 3 });
    expect(names.map((heading) => within(heading).getByRole("link").getAttribute("href"))).toEqual(["/bieganie", "/kemping"]);
    const card = names[0]!.closest("article")!;
    expect(
      within(card)
        .getAllByRole("link")
        .map((link) => link.textContent),
    ).toEqual(["Bieganie", "Buty", "Odzież", "Zegarki"]);
  });

  it("has no departments when the tree is empty, only the hero", () => {
    render(<HomeIntro categories={[]} />);
    expect(screen.queryByRole("navigation", { name: "Działy w skrócie" })).toBeNull();
    expect(screen.queryByRole("region", { name: "Działy" })).toBeNull();
    expect(screen.getByRole("heading", { level: 1 })).toBeTruthy();
  });

  it('gives every department photo alt="" (the name is the text of the link), lazy loading and async decoding', () => {
    const { container } = render(<HomeIntro categories={[node("bieganie", "Bieganie")]} />);
    const photos = images(container).filter((image) => image.getAttribute("alt") === "");
    expect(photos.length).toBeGreaterThan(0);
    for (const photo of photos) {
      expect(photo.getAttribute("loading")).toBe("lazy");
      expect(photo.getAttribute("decoding")).toBe("async");
      expect(photo.hasAttribute("fetchpriority")).toBe(false);
      expect(photo.getAttribute("srcset")).toContain("/_next/static/media/dept-bieganie-tile-320.webp 320w");
      expect([photo.getAttribute("width"), photo.getAttribute("height")]).toEqual(["768", "1024"]);
    }
  });

  it("shows a department without a photo with its name and link and no image", () => {
    const { container } = render(<HomeIntro categories={[node("kemping", "Kemping")]} />);
    expect(screen.getAllByRole("link", { name: "Kemping" }).every((link) => link.getAttribute("href") === "/kemping")).toBe(true);
    expect(images(container).filter((image) => image.getAttribute("alt") === "")).toHaveLength(0);
  });
});

// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { makeBanner } from "@/content/fixtures";
import { HeroCarousel } from "./HeroCarousel";
import { slidesOf } from "./home-data";

const slides = (count: number) => slidesOf(Array.from({ length: count }, (_, index) => makeBanner(index + 1)));

function stubMotion(reduced: boolean) {
  vi.stubGlobal("matchMedia", (query: string) => ({ matches: reduced && query.includes("reduce"), addEventListener: () => {}, removeEventListener: () => {} }));
}

beforeEach(() => stubMotion(false));
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

// React in jsdom (no AnimationEvent) listens for the prefixed name of the end of an animation.
const endProgress = (element: Element) => fireEvent(element, new Event("webkitAnimationEnd", { bubbles: true }));

/** The slide that is shown: the one that is not hidden from the accessibility tree. */
const shown = () => screen.getAllByRole("group", { name: /z 3:/ })[0];
const dash = (n: number) => screen.getByRole("button", { name: `Oferta ${n} z 3` });
const titleShown = () => screen.getByRole("heading").textContent;

describe("HeroCarousel with the most banners (10)", () => {
  it("has a dash per banner, all reachable by their labels, and the buttons walk through all ten around the end", () => {
    render(<HeroCarousel slides={slides(10)} />);
    const group = screen.getByRole("group", { name: "Wybór oferty" });
    expect(within(group).getAllByRole("button").map((button) => button.getAttribute("aria-label"))).toEqual(Array.from({ length: 10 }, (_, index) => `Oferta ${index + 1} z 10`));
    // The dashes shrink to the room between the buttons on a phone: the group may shrink, the buttons never do.
    expect(group.className).toContain("min-w-0");
    expect(screen.getByRole("button", { name: "Następna oferta" }).className).toContain("shrink-0");
    for (let step = 0; step < 10; step += 1) fireEvent.click(screen.getByRole("button", { name: "Następna oferta" }));
    expect(screen.getAllByRole("group", { name: "1 z 10: Baner 1" })).toHaveLength(1);
    fireEvent.click(screen.getByRole("button", { name: "Poprzednia oferta" }));
    expect(screen.getByRole("button", { name: "Oferta 10 z 10" }).getAttribute("aria-current")).toBe("true");
  });
});

describe("HeroCarousel with several banners", () => {
  it("is a carousel region of slides named „n z m: title”, with every title an h2 (the h1 is outside the carousel) and the rest hidden from the tree", () => {
    const { container } = render(<HeroCarousel slides={slides(3)} />);
    expect(screen.getByRole("region", { name: "Oferty sklepu" }).getAttribute("aria-roledescription")).toBe("carousel");
    const all = [...container.querySelectorAll('[aria-roledescription="slide"]')];
    expect(all.map((slide) => slide.getAttribute("aria-label"))).toEqual(["1 z 3: Baner 1", "2 z 3: Baner 2", "3 z 3: Baner 3"]);
    expect(all.map((slide) => slide.getAttribute("aria-hidden"))).toEqual([null, "true", "true"]);
    expect(all.map((slide) => slide.hasAttribute("inert"))).toEqual([false, true, true]);
    expect(container.querySelectorAll("h1")).toHaveLength(0);
    expect(container.querySelectorAll("h2")).toHaveLength(3);
    expect(titleShown()).toBe("Baner 1");
  });

  it("loads only the first photo with priority and describes every photo with its alt, srcset and the 4:5 size", () => {
    const { container } = render(<HeroCarousel slides={slides(3)} />);
    const images = [...container.querySelectorAll("img")];
    expect(images.map((image) => image.getAttribute("fetchpriority"))).toEqual(["high", null, null]);
    expect(images.map((image) => image.getAttribute("loading"))).toEqual([null, "lazy", "lazy"]);
    expect(images[0]!.getAttribute("alt")).toBe("Zdjęcie banera 1");
    expect(images[0]!.getAttribute("srcset")).toBe("http://imgproxy.test/b1-320/plain.webp 320w, http://imgproxy.test/b1-480/plain.webp 480w, http://imgproxy.test/b1-768/plain.webp 768w");
    expect(images[0]!.getAttribute("src")).toBe("http://imgproxy.test/b1-768/plain.webp");
    expect([images[0]!.getAttribute("width"), images[0]!.getAttribute("height")]).toEqual(["768", "960"]);
  });

  it("goes to the next and the previous banner with the buttons, around the ends", () => {
    render(<HeroCarousel slides={slides(3)} />);
    fireEvent.click(screen.getByRole("button", { name: "Następna oferta" }));
    expect(screen.getAllByRole("group", { name: "2 z 3: Baner 2" })).toHaveLength(1);
    fireEvent.click(screen.getByRole("button", { name: "Poprzednia oferta" }));
    fireEvent.click(screen.getByRole("button", { name: "Poprzednia oferta" }));
    expect(screen.getAllByRole("group", { name: "3 z 3: Baner 3" })).toHaveLength(1);
    fireEvent.click(screen.getByRole("button", { name: "Następna oferta" }));
    expect(screen.getAllByRole("group", { name: "1 z 3: Baner 1" })).toHaveLength(1);
  });

  it("has the controls as buttons the keyboard reaches in the order of the page: the slide's links, then previous, the dashes, next", () => {
    const { container } = render(<HeroCarousel slides={slides(2)} />);
    const focusable = [...container.querySelectorAll("a, button")].filter((element) => !element.closest("[inert]")).map((element) => element.getAttribute("aria-label") ?? element.textContent);
    expect(focusable).toEqual(["Zobacz 1", "Wszystkie produkty", "Poprzednia oferta", "Oferta 1 z 2", "Oferta 2 z 2", "Następna oferta"]);
  });

  it("marks the dash of the shown banner with aria-current and goes to a banner with its dash", () => {
    render(<HeroCarousel slides={slides(3)} />);
    expect(dash(1).getAttribute("aria-current")).toBe("true");
    expect(dash(3).hasAttribute("aria-current")).toBe(false);
    fireEvent.click(dash(3));
    expect(dash(3).getAttribute("aria-current")).toBe("true");
    expect(within(shown()!).getByRole("link", { name: "Zobacz 3" }).getAttribute("href")).toBe("/baner-3");
  });

  it("advances by itself when the progress of the active dash ends, and stands still with the pointer or the focus in it", () => {
    const { container } = render(<HeroCarousel slides={slides(3)} />);
    const fill = () => container.querySelector(".animate-hero-dash")!;
    expect(fill().classList.contains("anim-paused")).toBe(false);
    endProgress(fill());
    expect(dash(2).getAttribute("aria-current")).toBe("true");
    fireEvent.mouseEnter(screen.getByRole("region", { name: "Oferty sklepu" }));
    expect(fill().classList.contains("anim-paused")).toBe(true);
    fireEvent.mouseLeave(screen.getByRole("region", { name: "Oferty sklepu" }));
    expect(fill().classList.contains("anim-paused")).toBe(false);
    fireEvent.focus(screen.getByRole("button", { name: "Następna oferta" }));
    expect(fill().classList.contains("anim-paused")).toBe(true);
    fireEvent.blur(screen.getByRole("button", { name: "Następna oferta" }), { relatedTarget: document.body });
    expect(fill().classList.contains("anim-paused")).toBe(false);
  });

  it("wraps from the last banner to the first by itself", () => {
    const { container } = render(<HeroCarousel slides={slides(2)} />);
    endProgress(container.querySelector(".animate-hero-dash")!);
    expect(screen.getByRole("button", { name: "Oferta 2 z 2" }).getAttribute("aria-current")).toBe("true");
    endProgress(container.querySelector(".animate-hero-dash")!);
    expect(screen.getByRole("button", { name: "Oferta 1 z 2" }).getAttribute("aria-current")).toBe("true");
  });

  it("announces the slides politely only when it does not advance by itself (paused)", () => {
    const { container } = render(<HeroCarousel slides={slides(2)} />);
    const live = () => container.querySelector("[aria-live]")!.getAttribute("aria-live");
    expect(live()).toBe("off");
    fireEvent.mouseEnter(screen.getByRole("region", { name: "Oferty sklepu" }));
    expect(live()).toBe("polite");
  });

  it("does not advance by itself with reduced motion: no progress, the buttons still work", () => {
    stubMotion(true);
    const { container } = render(<HeroCarousel slides={slides(3)} />);
    expect(container.querySelector(".animate-hero-dash")).toBeNull();
    expect(dash(1).getAttribute("aria-current")).toBe("true");
    fireEvent.click(screen.getByRole("button", { name: "Następna oferta" }));
    expect(dash(2).getAttribute("aria-current")).toBe("true");
  });
});

describe("HeroCarousel when the banners get fewer", () => {
  it("shows the last slide that is left, never none, when the active index is past the new count", () => {
    const { rerender } = render(<HeroCarousel slides={slides(3)} />);
    fireEvent.click(dash(3));
    expect(titleShown()).toBe("Baner 3");
    rerender(<HeroCarousel slides={slides(2)} />);
    expect(titleShown()).toBe("Baner 2");
    rerender(<HeroCarousel slides={slides(1)} />);
    expect(titleShown()).toBe("Baner 1");
  });
});

describe("HeroCarousel with one banner", () => {
  it("is a card without the controls, the roles of a carousel or an autoplay, with its title as an h2", () => {
    const { container } = render(<HeroCarousel slides={slides(1)} />);
    expect(screen.queryByRole("button")).toBeNull();
    expect(container.querySelector("[aria-roledescription]")).toBeNull();
    expect(container.querySelector(".animate-hero-dash")).toBeNull();
    expect(screen.getByRole("region", { name: "Oferty sklepu" })).toBeTruthy();
    expect(screen.getByRole("heading", { level: 2 }).textContent).toBe("Baner 1");
  });

  it("leaves out the label, the text and the link a banner does not have, and keeps the link to the listing", () => {
    render(<HeroCarousel slides={slidesOf([makeBanner(1, { eyebrow: null, text: null, linkPath: null, linkLabel: null })])} />);
    expect(screen.queryByText("Etykieta 1")).toBeNull();
    expect(screen.queryByText("Tekst banera 1")).toBeNull();
    expect(screen.queryByRole("link", { name: "Zobacz 1" })).toBeNull();
    expect(screen.getByRole("link", { name: "Wszystkie produkty" }).getAttribute("href")).toBe("#wszystkie-produkty");
  });
});

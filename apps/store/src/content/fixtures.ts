import type { HomeBanner, HomeContent, HomeSection, InfoPage } from "./load-content";

/** A banner of the home page with the three WebP variants of the `banner` size (4:5). */
export function makeBanner(n: number, overrides: Partial<HomeBanner> = {}): HomeBanner {
  return {
    id: `00000000-0000-4000-a000-${String(n).padStart(12, "0")}`,
    eyebrow: `Etykieta ${n}`,
    title: `Baner ${n}`,
    text: `Tekst banera ${n}`,
    linkPath: `/baner-${n}`,
    linkLabel: `Zobacz ${n}`,
    image: {
      alt: `Zdjęcie banera ${n}`,
      size: "banner",
      aspectRatio: "4:5",
      variants: { webp: [320, 480, 768].map((width) => ({ width, url: `http://imgproxy.test/b${n}-${width}/plain.webp` })) },
    },
    ...overrides,
  };
}

export function makeSection(n: number, kind: HomeSection["kind"], overrides: Partial<HomeSection> = {}): HomeSection {
  return { id: `00000000-0000-4000-b000-${String(n).padStart(12, "0")}`, kind, title: `Sekcja ${n}`, categoryId: null, products: null, ...overrides };
}

export const EMPTY_HOME_CONTENT: HomeContent = { banners: [], sections: [], featuredCategoryIds: [] };

export function makeInfoPage(overrides: Partial<InfoPage> = {}): InfoPage {
  return { slug: "kontakt", title: "Kontakt", lead: "", sections: [], updatedAt: "2026-12-11T12:00:00Z", ...overrides };
}

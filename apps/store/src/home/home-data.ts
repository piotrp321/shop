import type { components } from "@/api/schema";
import { categoryHref } from "@/catalog/catalog-href";
import { buildImageProps, type ImageProps } from "@/catalog/image-props";
import { listingHref } from "@/catalog/listing-query";
import { loadCatalogForRequest, loadOffersOf } from "@/catalog/load-catalog";
import { type HomeBanner, type HomeSection, loadHomeContentForRequest } from "@/content/load-content";
import { categoriesById, type DepartmentTile, departmentTiles } from "./departments";

type CategoryNode = components["schemas"]["CategoryNode"];
type ProductListItem = components["schemas"]["ProductListItem"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

/** Products in a section of the home page (one row of the grid on a wide screen is four). */
const PRODUCTS_PER_SECTION = 8;

// The frame of the hero photo: about 40 % of the hero card from `md`, the card's width on a phone.
export const HERO_SIZES = "(min-width: 768px) 320px, 170px";

/** A banner as the carousel shows it: the texts, the link and the attributes of its photo. */
export type Slide = {
  id: string;
  eyebrow: string | null;
  title: string;
  text: string | null;
  link: { href: string; label: string } | null;
  photo: ImageProps;
};

/** A product section of the home page with its products (never empty). */
export type ProductSection = {
  id: string;
  title: string;
  /** Where „Zobacz wszystkie” leads; null when there is no listing of the same products (the promotions). */
  href: string | null;
  products: ProductListItem[];
  offers: Record<string, ProductOffer>;
};

export type HomeIntroData = { slides: Slide[]; departments: DepartmentTile[]; sections: ProductSection[] };

/** A banner without a photo the store can show (no WebP variant) is left out: the rest of the page stays. */
export function slidesOf(banners: HomeBanner[]): Slide[] {
  return banners.flatMap((banner) => {
    if (!banner.image.variants.webp?.length) return [];
    const link = banner.linkPath !== null && banner.linkLabel !== null ? { href: banner.linkPath, label: banner.linkLabel } : null;
    return [{ id: banner.id, eyebrow: banner.eyebrow, title: banner.title, text: banner.text, link, photo: buildImageProps(banner.image, HERO_SIZES) }];
  });
}

/**
 * The products of one section, read by the listing loader (cached per request by its query): `new` is the newest
 * products, `category` the products of that category (a section whose category is not in the tree is left out). A
 * failed read throws like the listing's. `promotions` has its products in the content (`products`, up to 8, no list
 * read); only their offers are read, in one request. There is no listing of them, so the section has no link.
 */
async function readSection(section: HomeSection, byId: Map<string, CategoryNode>): Promise<ProductSection | null> {
  let query;
  let href;
  if (section.kind === "promotions") {
    const products = section.products ?? [];
    if (products.length === 0) return null;
    return { id: section.id, title: section.title, href: null, products, offers: await loadOffersOf(products) };
  }
  if (section.kind === "new") {
    query = { sort: "newest", perPage: PRODUCTS_PER_SECTION } as const;
    href = listingHref("/", { options: [], brands: [], parameters: [], sort: "najnowsze" });
  } else if (section.kind === "category") {
    const category = section.categoryId === null ? undefined : byId.get(section.categoryId);
    if (category === undefined) return null;
    query = { category: category.id, perPage: PRODUCTS_PER_SECTION } as const;
    href = categoryHref(category.path);
  } else {
    return null;
  }
  const result = await loadCatalogForRequest(query);
  if (result.kind !== "ok" || result.products.items.length === 0) return null;
  return { id: section.id, title: section.title, href, products: result.products.items, offers: result.offers };
}

/**
 * What the home page shows above the listing, from the content the operator edits: the banners, the featured
 * departments and the product sections. One read of the content and, for every section, one of its products and their
 * offers; the tree is the one the header reads.
 */
export async function loadHomeIntro(tree: CategoryNode[]): Promise<HomeIntroData> {
  const content = await loadHomeContentForRequest();
  const byId = categoriesById(tree);
  const sections = (await Promise.all(content.sections.map((section) => readSection(section, byId)))).filter((section) => section !== null);
  return { slides: slidesOf(content.banners), departments: departmentTiles(tree, content.featuredCategoryIds), sections };
}

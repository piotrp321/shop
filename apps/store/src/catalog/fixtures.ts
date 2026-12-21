import type { components } from "@/api/schema";

type ProductImage = components["schemas"]["ProductImage"];
type ProductListItem = components["schemas"]["ProductListItem"];
type CategoryNode = components["schemas"]["CategoryNode"];
type ProductFacets = components["schemas"]["ProductFacets"];

export const EMPTY_FACETS: ProductFacets = { categories: [], options: [], brands: [], parameters: [], price: null, availableCount: 0, total: 0, reachable: 0 };

export const WIDTHS = [256, 384, 512, 768] as const;

export function makeImage(overrides: Partial<ProductImage> = {}): ProductImage {
  return {
    alt: "Biegaczka na leśnej ścieżce",
    size: "listing",
    aspectRatio: "1:1",
    variants: {
      webp: WIDTHS.map((width) => ({ width, url: `http://imgproxy.test/u${width}/plain.webp` })),
    },
    ...overrides,
  };
}

export function makeProduct(n: number, overrides: Partial<ProductListItem> = {}): ProductListItem {
  return {
    id: `00000000-0000-4000-8000-${String(n).padStart(12, "0")}`,
    publicId: n,
    name: `Produkt ${n}`,
    slug: `produkt-${n}`,
    shortDescription: `Opis ${n}`,
    image: makeImage({ alt: `Zdjęcie ${n}` }),
    rating: null,
    ...overrides,
  };
}

/** A category whose slug is its id; the paths of the children are rebuilt under it, as the API computes them. */
export function node(id: string, name: string, children: CategoryNode[] = []): CategoryNode {
  return { id, name, slug: id, path: id, children: children.map((child) => underParent(child, id)) };
}

function underParent(category: CategoryNode, parentPath: string): CategoryNode {
  const path = `${parentPath}/${category.slug}`;
  return { ...category, path, children: category.children.map((child) => underParent(child, path)) };
}

// Two branches: Bieganie > Buty > Trailowe, and Rower > Kaski.
export const TREE: CategoryNode[] = [
  node("bieganie", "Bieganie", [node("buty", "Buty", [node("trailowe", "Trailowe")]), node("odziez", "Odzież")]),
  node("rower", "Rower", [node("kaski", "Kaski")]),
];

type ProductOffer = components["schemas"]["ProductOfferResponse"];
type VariantOffer = components["schemas"]["VariantOfferResponse"];

/** A variant id of product n: never the id of the product. */
export function variantId(n: number, v: number): string {
  return `00000000-0000-4000-9000-${String(n * 100 + v).padStart(12, "0")}`;
}

/** Outside a promotion by default: the catalog price is the price. */
export function makeVariant(n: number, v: number, overrides: Partial<VariantOffer> = {}): VariantOffer {
  const gross = overrides.gross === undefined ? 12300 : overrides.gross;
  return {
    variantId: variantId(n, v),
    label: "",
    gross,
    regularGross: gross,
    promotion: null,
    level: "in_stock",
    purchasable: true,
    ...overrides,
  };
}

/** The offer of product n; by default one purchasable default variant at 123 zł. */
export function makeOffer(n: number, overrides: Partial<ProductOffer> = {}): ProductOffer {
  return {
    productId: makeProduct(n).id,
    variantAxes: [],
    fromGross: 12300,
    fromPromotion: null,
    hasPriceRange: false,
    currency: "PLN",
    level: "in_stock",
    variants: [makeVariant(n, 1)],
    ...overrides,
  };
}

type ProductDetails = components["schemas"]["ProductDetails"];

export const PRODUCT_WIDTHS = [640, 960, 1280, 1600] as const;

/** A photo of the product page: the `product` size (640 to 1600 px). */
export function makeProductPhoto(overrides: Partial<ProductImage> = {}): ProductImage {
  return {
    alt: "Zdjęcie produktu",
    size: "product",
    aspectRatio: "1:1",
    variants: {
      webp: PRODUCT_WIDTHS.map((width) => ({ width, url: `http://imgproxy.test/p${width}/plain.webp` })),
    },
    ...overrides,
  };
}

export const ZOOM_WIDTHS = [1280, 1920, 2560] as const;

type ZoomImage = components["schemas"]["ZoomImage"];

/** A photo of the enlargement: the `zoom` size (1280 to 2560 px), no aspect ratio. */
export function makeZoomPhoto(alt: string, key: string): ZoomImage {
  return { alt, size: "zoom", variants: { webp: ZOOM_WIDTHS.map((width) => ({ width, url: `http://imgproxy.test/z${key}-${width}/plain.webp` })) } };
}

/** The details of product n: two photos (and their `zoom` twins), the path Bieganie > Buty and one default variant (the id of makeVariant(n, 1)). */
export function makeDetails(n: number, overrides: Partial<ProductDetails> = {}): ProductDetails {
  return {
    id: makeProduct(n).id,
    publicId: n,
    slug: `produkt-${n}`,
    name: `Produkt ${n}`,
    shortDescription: `Opis ${n}`,
    brand: "",
    description: "",
    parameters: [],
    breadcrumb: [
      { id: "bieganie", name: "Bieganie", path: "bieganie" },
      { id: "buty", name: "Buty", path: "bieganie/buty" },
    ],
    images: [
      makeProductPhoto({ alt: `Zdjęcie ${n}, pierwsze`, variants: { webp: PRODUCT_WIDTHS.map((width) => ({ width, url: `http://imgproxy.test/a${n}-${width}/plain.webp` })) } }),
      makeProductPhoto({ alt: `Zdjęcie ${n}, drugie`, variants: { webp: PRODUCT_WIDTHS.map((width) => ({ width, url: `http://imgproxy.test/b${n}-${width}/plain.webp` })) } }),
    ],
    zoomImages: [makeZoomPhoto(`Zdjęcie ${n}, pierwsze`, `a${n}`), makeZoomPhoto(`Zdjęcie ${n}, drugie`, `b${n}`)],
    variantAxes: [],
    variants: [{ variantId: variantId(n, 1), label: "", values: [], sku: "", ean: "", gtin: "" }],
    ...overrides,
  };
}

type ProductReviews = components["schemas"]["ProductReviews"];
type PublishedReview = components["schemas"]["PublishedReview"];

/** Published review n of 5 stars with a text, published on 12 October 2026 (Warsaw). */
export function makeReview(n: number, overrides: Partial<PublishedReview> = {}): PublishedReview {
  return {
    id: `0199a0b0-0000-7000-8000-${String(n).padStart(12, "0")}`,
    authorName: `Klient ${n}.`,
    rating: 5,
    body: `Opinia ${n}`,
    publishedAt: "2026-10-12T10:00:00+00:00",
    verifiedPurchase: true,
    ...overrides,
  };
}

/** A product without published reviews: the empty summary of the API. */
export function makeReviews(overrides: Partial<ProductReviews> = {}): ProductReviews {
  return {
    summary: { average: null, count: 0, stars: [5, 4, 3, 2, 1].map((rating) => ({ rating, count: 0, percent: 0 })) },
    items: [],
    nextPage: null,
    ...overrides,
  };
}

/** The summary of two reviews of 5 and 4 stars (4.5) with both on the page. */
export function makeRatedReviews(): ProductReviews {
  return makeReviews({
    summary: {
      average: 4.5,
      count: 2,
      stars: [
        { rating: 5, count: 1, percent: 50 },
        { rating: 4, count: 1, percent: 50 },
        { rating: 3, count: 0, percent: 0 },
        { rating: 2, count: 0, percent: 0 },
        { rating: 1, count: 0, percent: 0 },
      ],
    },
    items: [makeReview(1), makeReview(2, { rating: 4, body: null, authorName: "Anna N." })],
  });
}

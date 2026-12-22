import type { components } from "@/api/schema";

type ProductPage = components["schemas"]["ProductPage"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];
/** A page of the list with its totals (`ProductPage` of the contract has them `null` when the count is left out). */
export type CountedProductPage = Omit<ProductPage, "total" | "pageCount"> & { total: number; pageCount: number };
type ProductFacets = components["schemas"]["ProductFacets"];
type SimilarProducts = components["schemas"]["SimilarProducts"];
type SearchSuggestions = components["schemas"]["SearchSuggestions"];

/**
 * The shape of the answers of a listing (`GET /api/v1/products`, `GET /api/v1/product-facets`,
 * `GET /api/v1/product-offers`) as the OpenAPI contract of the API requires it, for the fields the listing renders:
 * `ListingFilters` (facets), `ProductTile` and
 * `ProductPhoto` (items), `TileOffer` and `formatPrice` (offers), the pagination and the metadata (numbers of the page).
 * The client of the API is typed but does not check an answer, so a 200 of another shape (a proxy, a broken upstream or
 * deploy) would otherwise throw while rendering or show garbage (docs/features/overload-protection/spec.md, R3).
 */

type Data = Record<string, unknown>;

const isRecord = (value: unknown): value is Data => typeof value === "object" && value !== null && !Array.isArray(value);
const isText = (value: unknown) => typeof value === "string";
const isInt = (value: unknown) => Number.isInteger(value);
const isIntOrNull = (value: unknown) => value === null || Number.isInteger(value);
const isListOf = (value: unknown, check: (item: unknown) => boolean) => Array.isArray(value) && value.every(check);
const hasTexts = (value: Data, ...fields: string[]) => fields.every((field) => isText(value[field]));
const LEVELS: readonly unknown[] = ["in_stock", "low_stock", "out_of_stock"];
// `formatPrice` gives the code to Intl.NumberFormat, which throws on anything that is not a currency code.
const isCurrency = (value: unknown) => isText(value) && /^[A-Z]{3}$/.test(value as string);

const isImage = (value: unknown) =>
  value === null ||
  (isRecord(value) &&
    hasTexts(value, "alt", "size", "aspectRatio") &&
    isRecord(value.variants) &&
    Object.values(value.variants).every((widths) => isListOf(widths, (width) => isRecord(width) && isInt(width.width) && isText(width.url))));

const isItem = (value: unknown) =>
  isRecord(value) && hasTexts(value, "id", "name", "slug", "shortDescription") && Number.isSafeInteger(value.publicId) && isImage(value.image);

const isCount = (list: unknown) => isListOf(list, (entry) => isRecord(entry) && isText(entry.value) && isInt(entry.count));

const isFacets = (value: unknown) =>
  isRecord(value) &&
  isListOf(value.categories, (category) => isRecord(category) && hasTexts(category, "id", "name", "slug", "path") && isInt(category.count)) &&
  isListOf(value.options, (option) => isRecord(option) && isText(option.axis) && isCount(option.values)) &&
  isCount(value.brands) &&
  isListOf(value.parameters, (parameter) => isRecord(parameter) && isText(parameter.name) && isCount(parameter.values)) &&
  (value.price === null || (isRecord(value.price) && isInt(value.price.min) && isInt(value.price.max))) &&
  isInt(value.availableCount) &&
  isInt(value.total) &&
  isInt(value.reachable);

export const isProductFacets = (value: unknown): value is ProductFacets => isFacets(value);

export const isProductPage = (value: unknown): value is CountedProductPage =>
  isRecord(value) && ["page", "perPage", "total", "pageCount"].every((field) => isInt(value[field])) && isListOf(value.items, isItem);

/** The page of `GET /api/v1/products?count=false`: the page without its totals, which are `null`. */
export const isUncountedProductPage = (value: unknown): value is ProductPage =>
  isRecord(value) && ["page", "perPage"].every((field) => isInt(value[field])) && value.total === null && value.pageCount === null && isListOf(value.items, isItem);

/** `GET /api/v1/products/{publicId}/similar`: the items of a list, nothing else. */
export const isSimilarProducts = (value: unknown): value is SimilarProducts => isRecord(value) && isListOf(value.items, isItem);

const isSuggestedProduct = (value: unknown) =>
  isRecord(value) && hasTexts(value, "id", "name", "slug") && Number.isSafeInteger(value.publicId) && (value.brand === null || isText(value.brand)) && isImage(value.image);

/** `GET /api/v1/search-suggestions`: what the box of the header renders. */
export const isSearchSuggestions = (value: unknown): value is SearchSuggestions =>
  isRecord(value) &&
  isListOf(value.products, isSuggestedProduct) &&
  isListOf(value.categories, (category) => isRecord(category) && hasTexts(category, "id", "name", "slug", "path"));

const isPromotion = (value: unknown, ...texts: string[]) => value === null || (isRecord(value) && isIntOrNull(value.lowestPriorGross) && hasTexts(value, ...texts));

const isVariant = (value: unknown) =>
  isRecord(value) &&
  hasTexts(value, "variantId", "label") &&
  isIntOrNull(value.gross) &&
  isIntOrNull(value.regularGross) &&
  isPromotion(value.promotion, "endsAt") &&
  LEVELS.includes(value.level) &&
  typeof value.purchasable === "boolean";

export const isProductOffer = (value: unknown): value is ProductOffer =>
  isRecord(value) &&
  isText(value.productId) &&
  isListOf(value.variantAxes, isText) &&
  isIntOrNull(value.fromGross) &&
  isPromotion(value.fromPromotion) &&
  typeof value.hasPriceRange === "boolean" &&
  isCurrency(value.currency) &&
  LEVELS.includes(value.level) &&
  isListOf(value.variants, isVariant);

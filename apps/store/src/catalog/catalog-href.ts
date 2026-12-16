/**
 * The addresses of the catalog pages (docs/features/storefront-urls/spec.md, "Adresy"): the only place that writes
 * them. A listing is `/`, `/<category path>` or `/szukaj/<phrase>`; its later pages add `/<n>`, the first page has no
 * number.
 */

/** A page number of an address: digits without a leading zero, at most 9 of them. */
const PAGE_SEGMENT = /^[1-9][0-9]{0,8}$/;

/** The address of a product: `p<public id>`, then `-<slug>` in the canonical form. */
const PRODUCT_SEGMENT = /^p([1-9][0-9]{0,15})(?:-(.*))?$/;

/** The page of a segment of the address, or `null` when the segment is not a page number. */
export function pageOfSegment(segment: string): number | null {
  return PAGE_SEGMENT.test(segment) ? Number(segment) : null;
}

/** `path` (a listing without its page) on `page`: the first page (or none) is the path itself. */
export function withPage(path: string, page?: number | string): string {
  if (page === undefined || Number(page) <= 1) return path;
  return path === "/" ? `/${page}` : `${path}/${page}`;
}

/** Catalogue URL (all products) for the page. */
export function catalogHref({ page }: { page?: number } = {}): string {
  return withPage("/", page);
}

/** Category page URL for the slug path from the API (`bieganie/buty`), with the page. */
export function categoryHref(path: string, page?: number): string {
  return withPage(`/${path}`, page);
}

/**
 * The search for the phrase (already trimmed by the caller): one segment, `encodeURIComponent`, with the page. `.` and
 * `..` (also as `%2E`) are dot segments a browser resolves to another page, so they go to the search without a phrase (and a page).
 */
export function searchHref(phrase: string, page?: number): string {
  return phrase === "" || phrase === "." || phrase === ".." ? "/szukaj" : withPage(`/szukaj/${encodeURIComponent(phrase)}`, page);
}

/** The canonical address of a product page from the `publicId` and the `slug` the API gives. */
export function productHref(product: { publicId: number; slug: string }): string {
  return `/p${product.publicId}-${product.slug}`;
}

/**
 * The public id and the slug of a product address segment (`p123-buty` → `{ publicId: "123", slug: "buty" }`), or
 * `null` when the segment is not a product address. The id stays text: the API judges its range.
 */
export function parseProductSegment(segment: string): { publicId: string; slug: string | undefined } | null {
  const match = PRODUCT_SEGMENT.exec(segment);
  return match === null ? null : { publicId: match[1], slug: match[2] };
}

/**
 * `path` with the query of the request: every parameter, every value of a repeated one, in the order they came. The
 * redirects of the catalog keep the query (the filters and the sort are judged at the new address).
 */
export function withQuery(path: string, query: Record<string, string | string[] | undefined>): string {
  const params = new URLSearchParams();
  for (const [name, value] of Object.entries(query)) {
    if (value === undefined) continue;
    for (const item of Array.isArray(value) ? value : [value]) params.append(name, item);
  }
  const search = params.toString();
  return search ? `${path}?${search}` : path;
}

/**
 * The values of a repeated query parameter of the request, in the order they came; empty ones (a form sends every field)
 * and an absent parameter give none.
 */
export function repeated(value: string | string[] | undefined): string[] {
  return (Array.isArray(value) ? value : [value]).filter((item): item is string => item !== undefined && item !== "");
}

/**
 * The brands and the parameters of the filters of a listing as they stand in the address: `marka=<brand>` and
 * `parametr=<name>:<value>`, both repeated. A parameter is the token `<name>:<value>` the API takes as it is, split on
 * its first colon, so the name cannot hold a colon and the value can. The only place that writes and reads them.
 */
export type ListingFilterParams = { brands: string[]; parameters: string[] };

export function readFilterParams(query: Record<string, string | string[] | undefined>): ListingFilterParams {
  return { brands: repeated(query.marka), parameters: repeated(query.parametr) };
}

export function appendFilterParams(params: URLSearchParams, { brands, parameters }: ListingFilterParams): void {
  for (const brand of brands) params.append("marka", brand);
  for (const parameter of parameters) params.append("parametr", parameter);
}

/** The token of a parameter filter, or `null` for a name the token cannot carry (one with a colon). */
export function parameterToken(name: string, value: string): string | null {
  return name.includes(":") ? null : `${name}:${value}`;
}

/** The name and the value of a parameter token (split on the first colon); a token without a colon is all name. */
export function splitParameterToken(token: string): { name: string; value: string } {
  const colon = token.indexOf(":");
  return colon < 0 ? { name: token, value: "" } : { name: token.slice(0, colon), value: token.slice(colon + 1) };
}

/** A slug of a category (`CategorySlug` in the API). */
const CATEGORY_SLUG = /^[a-z0-9]+(-[a-z0-9]+)*$/;
/** The depth of the category tree (`CategoryTree::MAX_DEPTH` in the API). */
const MAX_DEPTH = 4;

/**
 * What a path of the catch-all route of the catalog (`app/[...path]`) is: a product, a listing (the slugs of a
 * category, none for the list of all products) on a page, an address of a first page with its number (`/…/1`, to be
 * redirected to `path`), or nothing (404) — a segment that is no slug, a page number with a leading zero, a path deeper
 * than the tree.
 */
export type CatalogPath =
  | { kind: "product"; publicId: string; slug: string | undefined }
  | { kind: "listing"; slugs: string[]; page: number | undefined }
  | { kind: "first-page"; path: string }
  | { kind: "not-found" };

export function parseCatalogPath(segments: string[]): CatalogPath {
  const product = segments.length === 1 ? parseProductSegment(segments[0]) : null;
  if (product !== null) return { kind: "product", ...product };
  const last = segments.at(-1) ?? "";
  const numbered = /^[0-9]+$/.test(last);
  const slugs = numbered ? segments.slice(0, -1) : segments;
  if (slugs.length > MAX_DEPTH || !slugs.every((slug) => CATEGORY_SLUG.test(slug))) return { kind: "not-found" };
  if (!numbered) return { kind: "listing", slugs, page: undefined };
  if (last === "1") return { kind: "first-page", path: slugs.length === 0 ? "/" : `/${slugs.join("/")}` };
  const page = pageOfSegment(last);
  return page === null ? { kind: "not-found" } : { kind: "listing", slugs, page };
}

/** Whether `page` (absent: the first) is past the last page of a list of `pageCount` pages; the first page always exists. */
export function isPastLastPage(page: number | undefined, pageCount: number): boolean {
  return page !== undefined && page > Math.max(pageCount, 1);
}

import { expect, type APIRequestContext, type Locator, type Page } from "@playwright/test";
import { urls } from "./urls";

/** The address of a product page (docs/features/storefront-urls/spec.md): `/p<publicId>-<slug>`. */
export const productHref = (product: { publicId: number; slug: string }): string => `/p${product.publicId}-${product.slug}`;

export type PublishedProduct = { id: string; publicId: number; slug: string; name: string };

/**
 * The published product of this exact name, from the list of the store API. The public id is given by the database when
 * the product is saved, so it differs from one seed to the next: the tests read it instead of writing it down.
 */
export async function findProduct(request: APIRequestContext, name: string): Promise<PublishedProduct> {
  const response = await request.get(`${urls.api}/api/v1/products`, { params: { q: name } });
  expect(response.status(), `GET /api/v1/products?q=${name}: ${await response.text()}`).toBe(200);
  const page = (await response.json()) as { items: PublishedProduct[] };
  const product = page.items.find((item) => item.name === name);
  expect(product, `no published product named "${name}" (is the demo data loaded?)`).toBeDefined();
  return product!;
}

/** The address of the published product of this exact name. */
export async function productPath(request: APIRequestContext, name: string): Promise<string> {
  return productHref(await findProduct(request, name));
}

/** An element of the product itself: the tiles of "Podobne produkty", outside "product-details", carry the same test ids (price, availability). */
export const mainTestId = (page: Page, id: "price" | "availability"): Locator =>
  page.getByTestId("product-details").getByTestId(id);

export const mainPrice = (page: Page): Locator => mainTestId(page, "price");

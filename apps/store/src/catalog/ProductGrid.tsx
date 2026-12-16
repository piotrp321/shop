import type { components } from "@/api/schema";
import { ProductTile } from "./ProductTile";

type ProductListItem = components["schemas"]["ProductListItem"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

// The columns of the grid below: 4 from `lg` (1024px), otherwise 2, as the template. From `lg` the filter column makes the
// real width smaller than 25vw, so the browser picks a file that is a little larger than needed, never smaller.
const TILE_SIZES = "(min-width: 1024px) 25vw, 50vw";
// The first row is above the fold on large screens.
const EAGER_TILES = 4;

/**
 * The tiles of a listing. On the home page (`home`) the names are h3 under the h2 „Wszystkie produkty” and no photo
 * loads with priority (the hero does); elsewhere the names are h2 and the first row does. `data-testid` lets the tests find
 * the grid whatever the level of the names: `product-grid` is the listing, a section of the home page gives its own.
 */
export function ProductGrid({
  products,
  offers,
  home = false,
  testId = "product-grid",
}: {
  products: ProductListItem[];
  offers: Record<string, ProductOffer>;
  home?: boolean;
  testId?: string;
}) {
  return (
    // The cards keep their own height (`items-start`): an open variant choice makes its card taller, never the
    // neighbours of its row (#850).
    <ul data-testid={testId} className="mb-12 grid grid-cols-2 items-start gap-x-4 gap-y-10 md:gap-x-6 md:gap-y-12 lg:grid-cols-4">
      {products.map((product, index) => (
        <li key={product.id} className="min-w-0 anim-fade-up">
          <ProductTile
            product={product}
            offer={offers[product.id]}
            sizes={TILE_SIZES}
            priority={!home && index < EAGER_TILES}
            headingLevel={home ? "h3" : "h2"}
          />
        </li>
      ))}
    </ul>
  );
}

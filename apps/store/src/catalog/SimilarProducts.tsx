import type { components } from "@/api/schema";
import { Surface } from "@/components/Surface";
import { ProductTile } from "./ProductTile";
import { ShelfRail } from "./ShelfRail";

type ProductListItem = components["schemas"]["ProductListItem"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

// The cards of the rail: 1.6, 2.6, 4 and 5 in view, as the rail of the template.
const SHELF_SIZES = "(min-width: 1440px) 18vw, (min-width: 1024px) 22vw, (min-width: 640px) 38vw, 60vw";

/**
 * „Podobne produkty” of the product page (docs/features/store-design/spec.md, „Półka podobnych produktów”): the white
 * shelf of the template with the tiles of a listing in a rail of CSS scroll-snap. The products and their offers are
 * what the API gives for the product (a strict read of the page); without products there is no shelf, not even a head.
 */
export function SimilarProducts({ products, offers }: { products: ProductListItem[]; offers: Record<string, ProductOffer> }) {
  if (products.length === 0) return null;
  return (
    <section aria-labelledby="podobne-produkty" data-testid="similar-products" className="mt-[calc(clamp(3rem,2rem+2vw,4.5rem)-1.5rem)]">
      <Surface padding="none" className="p-shelf">
        <ShelfRail title="Podobne produkty" titleId="podobne-produkty">
          {products.map((product) => (
            <li key={product.id} className="min-w-0 shrink-0 basis-[calc((100%-(var(--n)-1)*var(--gap))/var(--n))] snap-start">
              <ProductTile product={product} offer={offers[product.id]} sizes={SHELF_SIZES} headingLevel="h3" />
            </li>
          ))}
        </ShelfRail>
      </Surface>
    </section>
  );
}

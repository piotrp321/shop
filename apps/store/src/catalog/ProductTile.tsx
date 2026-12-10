import Link from "next/link";
import type { components } from "@/api/schema";
import { cn } from "@/lib/utils";
import { productHref } from "./catalog-href";
import { AvailabilityLabel } from "./availability-label";
import { formatPrice } from "./format-price";
import { ProductPhoto } from "./ProductPhoto";
import { PromotionNotice } from "./PromotionNotice";
import { TileOffer, type TileOfferData } from "./TileOffer";

type ProductListItem = components["schemas"]["ProductListItem"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

/**
 * A product of the list: no frame, the photo over the whole width of the tile and the text under it. The name links to
 * the product page (`productHref`), and the photo is the area of the same link. The server renders the name, the photo, the price („od X zł” when the
 * purchasable variants cost differently; the effective one, with the badge „Promocja” and the Omnibus line when the variant
 * of that price is in a promotion that has the Omnibus price) and the level of the product; the variant choice and the
 * button are the client part (TileOffer). Without an offer (the call failed) the tile has no price, level, choice or
 * button; a product without a purchasable variant is „Niedostępny” without a price, a choice or a button, and its photo
 * is faded.
 */
export function ProductTile({
  product,
  offer,
  sizes,
  priority,
  headingLevel: Heading = "h2",
}: {
  product: ProductListItem;
  offer?: ProductOffer;
  sizes: string;
  priority?: boolean;
  /** `h3` under the „Wszystkie produkty” h2 of the home page, `h2` under the h1 of every other listing. */
  headingLevel?: "h2" | "h3";
}) {
  const href = productHref(product);
  const unavailable = offer !== undefined && offer.fromGross === null;
  return (
    <div className="flex h-full flex-col">
      {/* One link per tile, the name: its pseudo-element stretches over the box of the photo and the name, so the photo is
          the same link for the pointer, while the keyboard and screen readers meet it once. No prefetch: a listing
          would otherwise ask the server for every product page in view. */}
      <div className="relative">
        {/* The photo (or its placeholder) repeats the name for a screen reader, which meets the tile by the link. */}
        <div aria-hidden="true">
          <ProductPhoto image={product.image} sizes={sizes} priority={priority} className={cn("rounded-md", unavailable && "opacity-60 grayscale")} />
        </div>
        <Heading className="pt-3 text-ui leading-snug font-medium lg:text-base">
          <Link href={href} prefetch={false} className="underline-offset-4 after:absolute after:inset-0 hover:underline">
            {product.name}
          </Link>
        </Heading>
      </div>
      <div className="flex flex-1 flex-col gap-1.5 pt-1.5">
        {offer === undefined ? (
          <p data-testid="price" className="text-sm text-muted-foreground">
            Cena niedostępna
          </p>
        ) : offer.fromGross === null ? (
          <AvailabilityLabel level="out_of_stock" />
        ) : (
          <TileOffer offer={tileOffer(offer)}>
            <p data-testid="price" className="text-lg leading-snug font-semibold">
              {offer.hasPriceRange ? `od ${formatPrice(offer.fromGross, offer.currency)}` : formatPrice(offer.fromGross, offer.currency)}
            </p>
            <PromotionNotice lowestPriorGross={offer.fromPromotion?.lowestPriorGross} currency={offer.currency} />
            <AvailabilityLabel level={offer.level} />
          </TileOffer>
        )}
      </div>
    </div>
  );
}

/**
 * The fields of the offer that TileOffer shows or sends; the rest would only make the RSC payload of the page bigger. The
 * Omnibus price of a variant is sent only when the tile would show it (a promotion with that price).
 */
export function tileOffer(offer: ProductOffer): TileOfferData {
  return {
    currency: offer.currency,
    variantAxes: offer.variantAxes,
    variants: offer.variants.map(({ variantId, label, gross, level, purchasable, promotion }) => {
      const lowestPriorGross = promotion?.lowestPriorGross;
      return lowestPriorGross === null || lowestPriorGross === undefined
        ? { variantId, label, gross, level, purchasable }
        : { variantId, label, gross, level, purchasable, lowestPriorGross };
    }),
  };
}

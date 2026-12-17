import Link from "next/link";
import type { components } from "@/api/schema";
import { cn } from "@/lib/utils";
import { productHref } from "./catalog-href";
import { AvailabilityLabel } from "./availability-label";
import { formatPrice } from "./format-price";
import { formatCount, ratingLabel } from "@/reviews/format";
import { RatingStars } from "@/reviews/RatingStars";
import { ProductPhoto } from "./ProductPhoto";
import { hasOmnibus, PromotionNotice, SaleBadge } from "./PromotionNotice";
import { WishlistButton } from "@/wishlist/WishlistButton";
import { TileOffer, type TileOfferData } from "./TileOffer";

type ProductListItem = components["schemas"]["ProductListItem"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

/**
 * A product of the list, the product card of the template (docs/features/store-design/spec.md, „Karta produktu na
 * liście”): a white card without a shadow, the photo in a 16 px frame on the product background, the pill „Promocja”
 * over its top left corner, and the text under it. The name links to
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
  const onSale = offer !== undefined && hasOmnibus(offer.fromPromotion?.lowestPriorGross);
  return (
    <div className="group/tile flex flex-col rounded-xl bg-card p-2 pb-5">
      {/* One link per tile, the name: its pseudo-element stretches over the box of the photo and the name, so the photo is
          the same link for the pointer, while the keyboard and screen readers meet it once. No prefetch: a listing
          would otherwise ask the server for every product page in view. */}
      <div className="relative">
        {/* The photo frame is the box of the heart (`.product-card-actions` of the template). */}
        <div className="relative">
          {/* The photo (or its placeholder) repeats the name for a screen reader, which meets the tile by the link. */}
          <div aria-hidden="true" className="relative overflow-hidden rounded-lg bg-product">
            <ProductPhoto image={product.image} sizes={sizes} priority={priority} className={cn("mix-blend-multiply transition-transform duration-1200 [@media(hover:hover)]:group-hover/tile:scale-104", unavailable && "opacity-60 grayscale")} />
            {/* The badge of the „od” price; a chosen variant has its own price and badge, so it hides this one. */}
            {onSale && <SaleBadge className="absolute top-3.5 left-3.5 group-has-[[data-variant-chosen]]/tile:hidden" />}
          </div>
          {/* Over the link of the tile (its pseudo-element), so the heart is a button of its own and the photo stays a link. */}
          <WishlistButton productId={product.id} name={product.name} placement="tile" />
        </div>
        {/* Two lines, at least and at most (a longer name is cut with an ellipsis, the link keeps it whole), so the cards
            of a row line up their prices and keep one height. */}
        <Heading className="line-clamp-2 min-h-15 px-3 pt-4 text-ui font-medium">
          <Link href={href} prefetch={false} className="after:absolute after:inset-0 after:rounded-lg hover:text-primary">
            {product.name}
          </Link>
        </Heading>
      </div>
      <div className="flex flex-1 flex-col gap-1.5 px-3 pt-1.5">
        {/* The rating of the template between the name and the price; a line high in every tile, so the prices line up. */}
        <div className="flex h-4 items-center gap-1 text-xs leading-none text-soft-foreground">
          {product.rating && (
            <span data-testid="tile-rating" role="img" aria-label={`${ratingLabel(product.rating.average)}. Opinie: ${formatCount(product.rating.count)}`} className="inline-flex items-center gap-1">
              <RatingStars rating={product.rating.average} />({formatCount(product.rating.count)})
            </span>
          )}
        </div>
        {offer === undefined ? (
          <p data-testid="price" className="text-sm text-muted-foreground">
            Cena niedostępna
          </p>
        ) : offer.fromGross === null ? (
          <AvailabilityLabel level="out_of_stock" />
        ) : (
          <TileOffer offer={tileOffer(offer)}>
            <p data-testid="price" className="text-ui leading-[1.7] font-semibold tabular-nums">
              {offer.hasPriceRange ? `od ${formatPrice(offer.fromGross, offer.currency)}` : formatPrice(offer.fromGross, offer.currency)}
            </p>
            <PromotionNotice lowestPriorGross={offer.fromPromotion?.lowestPriorGross} currency={offer.currency} badge={false} />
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

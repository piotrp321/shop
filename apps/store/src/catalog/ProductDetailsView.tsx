import type { components } from "@/api/schema";
import { AvailabilityLabel } from "./availability-label";
import { crumbsOf } from "./breadcrumb";
import { Breadcrumbs } from "./Breadcrumbs";
import { formatPrice } from "./format-price";
import { ProductGallery } from "./ProductGallery";
import { ProductPrice } from "./ProductPrice";
import { ProductDescription, ProductParameters } from "./ProductTexts";
import { VariantCodes } from "./VariantCodes";
import { VariantChoice } from "./VariantChoice";

type ProductDetails = components["schemas"]["ProductDetails"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];

/**
 * The product page: the path, then the gallery (`ProductGallery`: a strip of photos with thumbnails, a counter and the
 * enlargement) beside the data on a desktop and above it on a phone. The data: the name, the short description, and the
 * price and level of the product as the API computed them („od X zł” when the purchasable variants cost differently).
 * Below them `VariantChoice` (a Client Component) takes the choice of the variant and the „Do koszyka” button and
 * replaces the price and level with those of the chosen variant, and shows the product code and the EAN of the variant
 * (of the only variant of a product at once, also an unavailable one, which has no choice). The brand is above the name.
 * Under the photos and the data, over the whole width, are the sections „Opis” and „Parametry”, each only with content. A product without a purchasable variant
 * (`fromGross = null`) is „Niedostępny” without a price, a choice and a button. Nothing here depends on the session, so
 * Varnish can share the HTML.
 */
export function ProductDetailsView({ details, offer }: { details: ProductDetails; offer: ProductOffer }) {
  return (
    <main className="container-page flex flex-col gap-5 pt-6 pb-16 lg:gap-8 lg:pt-8 lg:pb-24">
      <Breadcrumbs items={crumbsOf(details.breadcrumb)} />
      <div className="flex flex-col gap-8 lg:grid lg:grid-cols-[minmax(0,7fr)_minmax(0,5fr)] lg:items-start lg:gap-12 xl:gap-16">
        <ProductGallery name={details.name} images={details.images} zoomImages={details.zoomImages} />
        <div className="flex min-w-0 flex-col gap-5">
          {details.brand !== "" && (
            <p data-testid="brand" className="-mb-2 text-2xs font-bold tracking-wide text-primary uppercase wrap-anywhere">
              {details.brand}
            </p>
          )}
          <h1 className="text-3xl font-bold tracking-tight wrap-anywhere lg:text-4xl">{details.name}</h1>
          {details.shortDescription !== "" && (
            <p data-testid="description" className="max-w-xl text-lg text-soft-foreground">
              {details.shortDescription}
            </p>
          )}
          {offer.fromGross === null ? (
            <>
              <AvailabilityLabel level="out_of_stock" />
              {details.variants.length === 1 && <VariantCodes variant={details.variants[0]} />}
            </>
          ) : (
            <VariantChoice details={details} offer={offer}>
              <ProductPrice
                price={offer.hasPriceRange ? `od ${formatPrice(offer.fromGross, offer.currency)}` : formatPrice(offer.fromGross, offer.currency)}
                lowestPriorGross={offer.fromPromotion?.lowestPriorGross}
                currency={offer.currency}
                level={offer.level}
              />
            </VariantChoice>
          )}
        </div>
      </div>
      <div className="mt-4 grid gap-5 lg:mt-8 lg:grid-cols-2 lg:items-start">
        <ProductDescription description={details.description} />
        <ProductParameters parameters={details.parameters} />
      </div>
    </main>
  );
}

import type { components } from "@/api/schema";
import { AvailabilityLabel } from "./availability-label";
import { crumbsOf } from "./breadcrumb";
import { Breadcrumbs } from "./Breadcrumbs";
import { formatPrice } from "./format-price";
import { ProductGallery } from "./ProductGallery";
import { ProductPrice } from "./ProductPrice";
import { ProductTabs } from "./ProductTabs";
import { SimilarProducts } from "./SimilarProducts";
import { ProductDescription, ProductParameters } from "./ProductTexts";
import { VariantCodes } from "./VariantCodes";
import { VariantChoice } from "./VariantChoice";
import { ProductReviews } from "@/reviews/ProductReviews";
import { WishlistButton } from "@/wishlist/WishlistButton";
import { RatingLink, REVIEWS_ANCHOR } from "@/reviews/RatingLink";

type ProductDetails = components["schemas"]["ProductDetails"];
type ProductOffer = components["schemas"]["ProductOfferResponse"];
type Reviews = components["schemas"]["ProductReviews"];
type ProductListItem = components["schemas"]["ProductListItem"];

/**
 * The product page: the path, then the gallery (`ProductGallery`: a strip of photos with thumbnails, a counter and the
 * enlargement) beside the data on a desktop and above it on a phone. The data: the name, the short description, and the
 * price and level of the product as the API computed them („od X zł” when the purchasable variants cost differently).
 * Below them `VariantChoice` (a Client Component) takes the choice of the variant and the „Do koszyka” button and
 * replaces the price and level with those of the chosen variant, and shows the product code and the EAN of the variant
 * (of the only variant of a product at once, also an unavailable one, which has no choice). The brand is above the name.
 * A product with published ratings has the stars, the average and the count under the name, a link to the reviews.
 * Under the photos and the data, over the whole width, is one panel with the tabs „Opis” and „Parametry”, each only with
 * content, and „Opinie (n)” (`ProductReviews`: the summary, the first page of reviews and the form of the customer,
 * which is loaded in the browser). After them comes the shelf „Podobne produkty” (`SimilarProducts`, hidden when the API
 * gives no similar products). A product without a purchasable variant
 * (`fromGross = null`) is „Niedostępny” without a price, a choice and a button. Nothing here depends on the session, so
 * Varnish can share the HTML.
 */
export function ProductDetailsView({
  details,
  offer,
  reviews,
  similar = { products: [], offers: {} },
}: {
  details: ProductDetails;
  offer: ProductOffer;
  reviews: Reviews;
  similar?: { products: ProductListItem[]; offers: Record<string, ProductOffer> };
}) {
  const { average, count } = reviews.summary;
  const tabs = [
    ...(details.description.trim() !== "" ? [{ id: "description", label: "Opis", content: <ProductDescription description={details.description} /> }] : []),
    ...(details.parameters.length > 0 ? [{ id: "parameters", label: "Parametry", content: <ProductParameters parameters={details.parameters} /> }] : []),
    { id: "reviews", label: "Opinie", note: `(${count})`, anchor: REVIEWS_ANCHOR, content: <ProductReviews productId={details.id} reviews={reviews} /> },
  ];
  return (
    <main className="container-page flex flex-col gap-6 pt-6 pb-[clamp(3rem,2rem+2vw,4.5rem)]">
      <Breadcrumbs items={crumbsOf(details.breadcrumb)} />
      <div data-testid="product-details" className="flex flex-col gap-8 lg:grid lg:grid-cols-12 lg:items-start lg:gap-12">
        <div className="relative min-w-0 lg:sticky lg:top-20 lg:col-span-7">
          <ProductGallery name={details.name} images={details.images} zoomImages={details.zoomImages} />
          <WishlistButton productId={details.id} name={details.name} placement="card" />
        </div>
        <div className="flex min-w-0 flex-col gap-5 lg:col-span-5">
          {details.brand !== "" && (
            <p data-testid="brand" className="-mb-2 text-2xs leading-[1.6] font-semibold tracking-wide text-primary uppercase wrap-anywhere">
              {details.brand}
            </p>
          )}
          <h1 className="text-product-title font-bold tracking-tight wrap-anywhere">{details.name}</h1>
          {average !== null && <RatingLink average={average} count={count} />}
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
            <VariantChoice axes={details.variantAxes} detailsVariants={details.variants} offer={offer}>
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
      <ProductTabs tabs={tabs} />
      <SimilarProducts products={similar.products} offers={similar.offers} />
    </main>
  );
}

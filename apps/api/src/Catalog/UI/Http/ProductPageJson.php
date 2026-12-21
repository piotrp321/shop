<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\ProductPage\ProductPageOffer;
use App\Catalog\Application\ProductPage\ProductPageReview;
use App\Catalog\Application\ProductPage\ProductPageReviews;
use App\Catalog\Application\ProductPage\ProductPageVariantOffer;

/**
 * The offer and the reviews of the answer of GET /api/v1/product-views/{publicId}, in the schemas ProductOfferResponse and
 * ProductReviews of openapi.json (the bodies of the endpoints of the offers and of the reviews). Moments in RFC 3339
 * and UTC.
 */
final class ProductPageJson
{
    /**
     * @return array<string, mixed>
     */
    public static function offer(ProductPageOffer $offer): array
    {
        return [
            'productId' => $offer->productId,
            'variantAxes' => $offer->variantAxes,
            'fromGross' => $offer->fromGross,
            'fromPromotion' => null === $offer->fromPromotion ? null : ['lowestPriorGross' => $offer->fromPromotion->lowestPriorGross],
            'hasPriceRange' => $offer->hasPriceRange,
            'currency' => $offer->currency,
            'level' => $offer->level,
            'variants' => array_map(static fn (ProductPageVariantOffer $variant): array => [
                'variantId' => $variant->variantId,
                'label' => $variant->label,
                'gross' => $variant->gross,
                'regularGross' => $variant->regularGross,
                'promotion' => null === $variant->promotion ? null : [
                    'endsAt' => self::utc($variant->promotion->endsAt),
                    'lowestPriorGross' => $variant->promotion->lowestPriorGross,
                ],
                'level' => $variant->level,
                'purchasable' => $variant->purchasable,
            ], $offer->variants),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function reviews(ProductPageReviews $reviews): array
    {
        return [
            'summary' => ['average' => $reviews->average, 'count' => $reviews->count, 'stars' => $reviews->stars],
            'items' => array_map(static fn (ProductPageReview $review): array => [
                'id' => $review->id,
                'authorName' => $review->authorName,
                'rating' => $review->rating,
                'body' => $review->body,
                'publishedAt' => self::utc($review->publishedAt),
                'verifiedPurchase' => true,
            ], $reviews->items),
            'nextPage' => $reviews->nextPage,
        ];
    }

    private static function utc(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}

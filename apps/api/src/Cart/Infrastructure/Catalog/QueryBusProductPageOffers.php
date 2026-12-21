<?php

declare(strict_types=1);

namespace App\Cart\Infrastructure\Catalog;

use App\Cart\Application\Query\GetProductOffers;
use App\Cart\Application\View\ProductOfferView;
use App\Cart\Application\View\VariantOfferView;
use App\Catalog\Application\Port\ProductPageOffers;
use App\Catalog\Application\ProductPage\ProductPageFromPromotion;
use App\Catalog\Application\ProductPage\ProductPageOffer;
use App\Catalog\Application\ProductPage\ProductPagePromotion;
use App\Catalog\Application\ProductPage\ProductPageVariantOffer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The offer on the page of a product is Cart's GetProductOffers on query.bus, with the Omnibus prices: the same read
 * as the endpoint of the offers, so the page shows what the tile of the list shows.
 */
final class QueryBusProductPageOffers implements ProductPageOffers
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function of(string $productId): ProductPageOffer
    {
        $offers = $this->handle(new GetProductOffers([$productId], withLowestPriorPrice: true));
        \assert(\is_array($offers));
        $offer = $offers[0] ?? throw new \LogicException('A published product has an offer.');
        \assert($offer instanceof ProductOfferView);

        return new ProductPageOffer(
            $offer->productId,
            $offer->variantAxes,
            $offer->fromGross,
            null === $offer->fromPromotion ? null : new ProductPageFromPromotion($offer->fromPromotion->lowestPriorGross),
            $offer->hasPriceRange,
            $offer->currency,
            $offer->level,
            array_map(static fn (VariantOfferView $variant): ProductPageVariantOffer => new ProductPageVariantOffer(
                $variant->variantId,
                $variant->label,
                $variant->gross,
                $variant->regularGross,
                null === $variant->promotion ? null : new ProductPagePromotion($variant->promotion->endsAt, $variant->promotion->lowestPriorGross),
                $variant->level,
                $variant->purchasable,
            ), $offer->variants),
        );
    }
}

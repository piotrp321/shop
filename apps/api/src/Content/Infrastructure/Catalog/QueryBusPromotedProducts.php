<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Catalog;

use App\Catalog\Application\Query\ListPromotedProducts;
use App\Catalog\Application\Query\ProductListItem;
use App\Content\Application\Port\PromotedProducts;
use App\Content\Application\Query\HomeProductRatingView;
use App\Content\Application\Query\HomeProductView;
use App\Content\Application\Query\ImageData;
use App\Pricing\Application\Query\ListPromotedVariantIds;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The products on promotion through the queries of Pricing (the variants of the promotions active now, the newest
 * promotion first) and of Catalog (their published products as the tiles of a listing) on query.bus. Neither reads the
 * search index.
 */
final class QueryBusPromotedProducts implements PromotedProducts
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function now(int $limit): array
    {
        $variantIds = $this->handle(new ListPromotedVariantIds());
        \assert(\is_array($variantIds) && array_is_list($variantIds));
        /** @var list<string> $variantIds */
        $items = $this->handle(new ListPromotedProducts($variantIds, $limit));
        \assert(\is_array($items));

        $products = [];
        foreach ($items as $item) {
            \assert($item instanceof ProductListItem);
            $image = $item->image;
            $products[] = new HomeProductView(
                $item->id,
                $item->publicId,
                $item->name,
                $item->slug,
                $item->shortDescription,
                null === $image ? null : new ImageData($image->alt, $image->size, $image->aspectRatio, $image->variants),
                null === $item->rating ? null : new HomeProductRatingView($item->rating->average, $item->rating->count),
            );
        }

        return $products;
    }
}

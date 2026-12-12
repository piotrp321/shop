<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Image\ListingImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Application\Port\ProductSearchSource;
use App\Catalog\Domain\Product\ProductStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductTilesHandler
{
    public function __construct(
        private ProductSearchSource $source,
        private ProductRatingSource $ratings,
        private ImageUrlGenerator $imageUrls,
    ) {
    }

    /**
     * @return list<ProductListItem>
     *
     * @throws \InvalidArgumentException no ids, too many or one that is no UUID
     */
    public function __invoke(GetProductTiles $query): array
    {
        $count = \count($query->productIds);
        if ($count < 1 || $count > GetProductTiles::MAX_PRODUCTS) {
            throw new \InvalidArgumentException(\sprintf('Between 1 and %d products must be given.', GetProductTiles::MAX_PRODUCTS));
        }
        $ids = array_values(array_unique(array_map(strtolower(...), $query->productIds)));

        $published = [];
        foreach ($this->source->findMany($ids) as $snapshot) {
            if (ProductStatus::Published === $snapshot->status) {
                $published[$snapshot->id] = $snapshot;
            }
        }
        $ratings = [] === $published ? [] : $this->ratings->of(array_keys($published));

        $tiles = [];
        foreach ($ids as $id) {
            $snapshot = $published[$id] ?? null;
            if (null === $snapshot) {
                continue;
            }
            $tiles[] = new ProductListItem(
                $snapshot->id,
                $snapshot->publicId,
                $snapshot->name,
                ProductSlug::of($snapshot->name),
                $snapshot->shortDescription,
                null === $snapshot->mainImage ? null : ListingImage::view($this->imageUrls, $snapshot->mainImage['key'], $snapshot->mainImage['alt']),
                ProductRatingView::of($ratings[$id] ?? null),
            );
        }

        return $tiles;
    }
}

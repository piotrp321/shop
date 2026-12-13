<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Image\SizedImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\VariantSource;
use App\Catalog\Domain\Product\ProductId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One read of the products of the request (VariantSource::ofProducts); the thumbnail URLs are signed here, so the
 * other modules never see the key of imgproxy.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductLabelsHandler
{
    public function __construct(private VariantSource $source, private ImageUrlGenerator $imageUrls)
    {
    }

    /**
     * @return array<string, ProductLabel>
     *
     * @throws \InvalidArgumentException no ids, too many or one that is no UUID
     */
    public function __invoke(GetProductLabels $query): array
    {
        $count = \count($query->productIds);
        if ($count < 1 || $count > GetProductLabels::MAX_PRODUCTS) {
            throw new \InvalidArgumentException(\sprintf('Between 1 and %d products must be given.', GetProductLabels::MAX_PRODUCTS));
        }
        $ids = [];
        foreach ($query->productIds as $raw) {
            $id = ProductId::fromString($raw);
            $ids[$id->toString()] = $id;
        }
        $labels = [];
        foreach ($this->source->ofProducts(array_values($ids)) as $row) {
            $image = $row['mainImage'];
            $labels[$row['productId']] = new ProductLabel(
                $row['name'],
                null === $image || !$query->thumbnails ? null : SizedImage::view($this->imageUrls, ImageSize::Thumbnail, $image['key'], $image['alt']),
            );
        }

        return $labels;
    }
}

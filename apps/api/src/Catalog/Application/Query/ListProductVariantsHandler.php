<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Image\SizedImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\VariantSource;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\ProductVariant;
use App\Catalog\Domain\Product\VariantId;
use App\Catalog\Domain\Product\VariantValues;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListProductVariantsHandler
{
    public function __construct(private VariantSource $source, private ImageUrlGenerator $imageUrls)
    {
    }

    /**
     * One read for all the products. The lists follow the order of the request; a repeated id answers once,
     * a product that does not exist is left out, and so is a draft unless the query includes drafts.
     *
     * @return list<ProductVariantList>
     *
     * @throws \InvalidArgumentException when no id or more than 100 are given, or an id is not a UUID
     */
    public function __invoke(ListProductVariants $query): array
    {
        $count = \count($query->productIds);
        if ($count < 1 || $count > ListProductVariants::MAX_PRODUCTS) {
            throw new \InvalidArgumentException(\sprintf('Between 1 and %d products must be given.', ListProductVariants::MAX_PRODUCTS));
        }

        $ids = [];
        foreach ($query->productIds as $raw) {
            $id = ProductId::fromString($raw);
            $ids[$id->toString()] = $id;
        }

        $found = [];
        foreach ($this->source->ofProducts(array_values($ids), $query->withName || $query->withImages) as $row) {
            $found[$row['productId']] = $row;
        }

        $lists = [];
        foreach (array_keys($ids) as $key) {
            $row = $found[$key] ?? null;
            if (null === $row || (!$row['published'] && !$query->includeDrafts)) {
                continue;
            }
            $lists[] = new ProductVariantList(
                $key,
                $row['axes'],
                array_map(
                    static function (array $variant): VariantOption {
                        $id = VariantId::fromString($variant['id']);

                        return new VariantOption($id->toString(), new ProductVariant($id, VariantValues::stored($variant['values']))->label(), $variant['sku']);
                    },
                    $row['variants'],
                ),
                $row['taxClass'],
                $row['name'],
                $query->withImages && null !== $row['mainImage'] ? SizedImage::view($this->imageUrls, ImageSize::Thumbnail, $row['mainImage']['key'], $row['mainImage']['alt']) : null,
            );
        }

        return $lists;
    }
}

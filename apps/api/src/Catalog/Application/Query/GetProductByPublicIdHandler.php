<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Image\SizedImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductDetailsSource;
use App\Catalog\Domain\Product\Ean;
use App\Catalog\Domain\Product\ProductVariant;
use App\Catalog\Domain\Product\VariantId;
use App\Catalog\Domain\Product\VariantValues;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductByPublicIdHandler
{
    public function __construct(
        private ProductDetailsSource $source,
        private ImageUrlGenerator $imageUrls,
    ) {
    }

    /**
     * A draft gives null: the store sees it as a product that does not exist (decision A3). The slug is worked out
     * from the current name.
     */
    public function __invoke(GetProductByPublicId $query): ?ProductDetails
    {
        $row = $this->source->byPublicId($query->publicId);
        if (null === $row || !$row['published']) {
            return null;
        }

        return new ProductDetails(
            $row['id'],
            $row['publicId'],
            ProductSlug::of($row['name']),
            $row['name'],
            $row['shortDescription'],
            $row['brand'],
            $row['description'],
            array_map(static fn (array $parameter): ProductParameterView => new ProductParameterView($parameter['name'], $parameter['value']), $row['parameters']),
            self::breadcrumb($row['breadcrumb']),
            array_map(fn (array $image): ImageView => SizedImage::view($this->imageUrls, ImageSize::Product, $image['key'], $image['alt']), $row['images']),
            array_map(fn (array $image): ZoomImageView => SizedImage::zoomView($this->imageUrls, $image['key'], $image['alt']), $row['images']),
            $row['axes'],
            array_map(static function (array $variant): ProductDetailsVariant {
                $id = VariantId::fromString($variant['id']);
                $values = VariantValues::stored($variant['values']);

                // Whether the code is a global trade item number is the rule of the domain (Ean), never the shop's.
                $gtin = '' === $variant['ean'] ? '' : Ean::stored($variant['ean'])->gtin();

                return new ProductDetailsVariant($id->toString(), new ProductVariant($id, $values)->label(), $variant['values'], $variant['sku'], $variant['ean'], $gtin);
            }, $row['variants']),
        );
    }

    /**
     * @param list<array{id: string, name: string, slug: string}> $categories from the root
     *
     * @return list<BreadcrumbItem> each with the slugs from the root to its category joined with `/`
     */
    private static function breadcrumb(array $categories): array
    {
        $items = [];
        $path = '';
        foreach ($categories as $category) {
            $path = '' === $path ? $category['slug'] : $path.'/'.$category['slug'];
            $items[] = new BreadcrumbItem($category['id'], $category['name'], $path);
        }

        return $items;
    }
}

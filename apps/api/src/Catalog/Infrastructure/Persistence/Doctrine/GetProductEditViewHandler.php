<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Image\SizedImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Port\ProductOfferFacts;
use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Application\Query\BackofficePriceRange;
use App\Catalog\Application\Query\GetProductEditView;
use App\Catalog\Application\Query\ProductEditImage;
use App\Catalog\Application\Query\ProductEditVariant;
use App\Catalog\Application\Query\ProductEditView;
use App\Catalog\Application\Query\ProductParameterView;
use App\Catalog\Application\Query\ProductRatingView;
use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\ProductNotFound;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The stored state of a product with the metadata of its last write, for the edit form of the panel; also of a draft.
 * Read with DBAL: the row of the product (primary key), its additional categories (by id) and its variants (in
 * position order, indexes of the product).
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductEditViewHandler
{
    public function __construct(
        private Connection $connection,
        private ImageUrlGenerator $imageUrls,
        private ProductRatingSource $ratings,
        private ProductOfferFacts $offers,
    ) {
    }

    /**
     * @throws ProductNotFound when there is no product with the id, or the id is no id
     */
    public function __invoke(GetProductEditView $query): ProductEditView
    {
        try {
            $id = ProductId::fromString($query->productId);
        } catch (\InvalidArgumentException) {
            throw new ProductNotFound();
        }
        $product = $this->connection->fetchAssociative(
            'SELECT id, code, version, status, first_published_at, name, public_id, short_description, brand, description, parameters, primary_category_id, tax_class, images, variant_axes, updated_at
             FROM catalog_product WHERE id = CAST(:id AS uuid)',
            ['id' => $id->toString()],
        );
        if (false === $product) {
            throw new ProductNotFound();
        }
        \assert(\is_string($product['id']) && \is_int($product['version']) && \is_string($product['status']) && \is_string($product['name']));
        \assert(\is_int($product['public_id']) && \is_string($product['short_description']) && \is_string($product['primary_category_id']));
        \assert(\is_string($product['brand']) && \is_string($product['description']));
        \assert(\is_string($product['tax_class']) && \is_string($product['updated_at']));
        \assert(null === $product['first_published_at'] || \is_string($product['first_published_at']));
        \assert(null === $product['code'] || \is_string($product['code']));

        $additional = $this->connection->fetchFirstColumn(
            'SELECT category_id FROM catalog_product_category WHERE product_id = CAST(:id AS uuid) ORDER BY category_id',
            ['id' => $product['id']],
        );
        $variants = $this->connection->fetchAllAssociative(
            'SELECT id, option_values, sku, ean FROM catalog_product_variant WHERE product_id = CAST(:id AS uuid) ORDER BY position',
            ['id' => $product['id']],
        );
        $firstPublishedAt = null === $product['first_published_at'] ? null : new \DateTimeImmutable($product['first_published_at']);

        // The price and availability of the list (Cart's offer), so the preview says what the list says.
        $offer = $this->offers->of([$product['id']])[$product['id']] ?? null;

        return new ProductEditView(
            $product['id'],
            // A product stored without a code has the code of its id (CSV-TRANSFER, K3).
            $product['code'] ?? ProductCode::ofId($id)->value(),
            $product['version'],
            $product['status'],
            $firstPublishedAt,
            $product['name'],
            $product['public_id'],
            ProductSlug::of($product['name']),
            $product['short_description'],
            $product['brand'],
            $product['description'],
            array_map(static fn (array $parameter): ProductParameterView => new ProductParameterView($parameter['name'], $parameter['value']), ProductJsonColumns::parameters($product['parameters'])),
            $product['primary_category_id'],
            array_map(static fn (mixed $categoryId): string => \is_string($categoryId) ? $categoryId : throw new \UnexpectedValueException('Expected a category id.'), $additional),
            $product['tax_class'],
            array_map(
                fn (array $image): ProductEditImage => new ProductEditImage(
                    $image['key'],
                    $image['alt'],
                    SizedImage::view($this->imageUrls, ImageSize::Thumbnail, $image['key'], $image['alt']),
                    SizedImage::view($this->imageUrls, ImageSize::Product, $image['key'], $image['alt']),
                ),
                self::images($product['images']),
            ),
            ProductJsonColumns::strings($product['variant_axes']),
            array_map(static function (array $variant): ProductEditVariant {
                \assert(\is_string($variant['id']) && (null === $variant['sku'] || \is_string($variant['sku'])) && (null === $variant['ean'] || \is_string($variant['ean'])));

                return new ProductEditVariant($variant['id'], ProductJsonColumns::strings($variant['option_values']), $variant['sku'] ?? '', $variant['ean'] ?? '');
            }, $variants),
            new \DateTimeImmutable($product['updated_at']),
            ProductRatingView::of($this->ratings->of([$product['id']])[$product['id']] ?? null),
            BackofficePriceRange::of($offer),
            null !== $offer && null !== $offer->fromGross,
        );
    }

    /**
     * @return list<array{key: string, alt: string}>
     */
    private static function images(mixed $json): array
    {
        \assert(\is_string($json));
        $images = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($images) && array_is_list($images));

        /** @var list<array{key: string, alt: string}> $images */
        return $images;
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Image\SizedImage;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Query\GetProductEditView;
use App\Catalog\Application\Query\ProductEditImage;
use App\Catalog\Application\Query\ProductEditVariant;
use App\Catalog\Application\Query\ProductEditView;
use App\Catalog\Application\Query\ProductParameterView;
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
            'SELECT id, code, version, status, first_published_at, name, slug, short_description, brand, description, parameters, primary_category_id, tax_class, images, variant_axes, updated_at
             FROM catalog_product WHERE id = CAST(:id AS uuid)',
            ['id' => $id->toString()],
        );
        if (false === $product) {
            throw new ProductNotFound();
        }
        \assert(\is_string($product['id']) && \is_int($product['version']) && \is_string($product['status']) && \is_string($product['name']));
        \assert(\is_string($product['slug']) && \is_string($product['short_description']) && \is_string($product['primary_category_id']));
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

        return new ProductEditView(
            $product['id'],
            // A product the backfill has not reached yet has the code of its id (CSV-TRANSFER, K3).
            $product['code'] ?? ProductCode::ofId($id)->value(),
            $product['version'],
            $product['status'],
            $firstPublishedAt,
            $product['name'],
            $product['slug'],
            null !== $firstPublishedAt,
            $product['short_description'],
            $product['brand'],
            $product['description'],
            array_map(static fn (array $parameter): ProductParameterView => new ProductParameterView($parameter['name'], $parameter['value']), self::parameters($product['parameters'])),
            $product['primary_category_id'],
            array_map(static fn (mixed $categoryId): string => \is_string($categoryId) ? $categoryId : throw new \UnexpectedValueException('Expected a category id.'), $additional),
            $product['tax_class'],
            array_map(
                fn (array $image): ProductEditImage => new ProductEditImage($image['key'], $image['alt'], SizedImage::view($this->imageUrls, ImageSize::Thumbnail, $image['key'], $image['alt'])),
                self::images($product['images']),
            ),
            self::strings($product['variant_axes']),
            array_map(static function (array $variant): ProductEditVariant {
                \assert(\is_string($variant['id']) && (null === $variant['sku'] || \is_string($variant['sku'])) && (null === $variant['ean'] || \is_string($variant['ean'])));

                return new ProductEditVariant($variant['id'], self::strings($variant['option_values']), $variant['sku'] ?? '', $variant['ean'] ?? '');
            }, $variants),
            new \DateTimeImmutable($product['updated_at']),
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

    /**
     * @return list<array{name: string, value: string}>
     */
    private static function parameters(mixed $json): array
    {
        \assert(\is_string($json));
        $parameters = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($parameters) && array_is_list($parameters));

        /** @var list<array{name: string, value: string}> $parameters */
        return $parameters;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $json): array
    {
        \assert(\is_string($json));
        $values = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($values) && array_is_list($values));

        /** @var list<string> $values */
        return $values;
    }
}

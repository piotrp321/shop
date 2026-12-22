<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\ProductDetailsSource;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryPath;
use App\Catalog\Domain\Product\ProductStatus;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Reads the product page with DBAL, three statements on indexed columns: the product with the path of its main
 * category (unique public number), the names along the path (primary keys), the variants (index of the product).
 */
final readonly class DbalProductDetailsSource implements ProductDetailsSource
{
    public function __construct(private Connection $connection)
    {
    }

    public function byPublicId(int $publicId): ?array
    {
        $product = $this->connection->fetchAssociative(
            'SELECT p.id, p.public_id, p.name, p.short_description, p.brand, p.description, p.parameters, p.images, p.variant_axes, main.path, p.status = :published AS published
             FROM catalog_product p
             JOIN catalog_category main ON main.id = p.primary_category_id
             WHERE p.public_id = :public_id',
            ['public_id' => $publicId, 'published' => ProductStatus::Published->value],
            ['public_id' => ParameterType::INTEGER],
        );
        if (false === $product) {
            return null;
        }
        \assert(\is_string($product['id']) && \is_int($product['public_id']) && \is_string($product['name']));
        \assert(\is_string($product['short_description']) && \is_string($product['path']) && \is_bool($product['published']));
        \assert(\is_string($product['brand']) && \is_string($product['description']));

        $variants = $this->connection->fetchAllAssociative(
            'SELECT id, option_values, sku, ean FROM catalog_product_variant WHERE product_id = CAST(:id AS uuid) ORDER BY position',
            ['id' => $product['id']],
        );

        return [
            'id' => $product['id'],
            'publicId' => $product['public_id'],
            'name' => $product['name'],
            'shortDescription' => $product['short_description'],
            'brand' => $product['brand'],
            'description' => $product['description'],
            'parameters' => ProductJsonColumns::parameters($product['parameters']),
            'breadcrumb' => $this->breadcrumb(CategoryPath::fromString($product['path'])),
            'images' => self::images($product['images']),
            'axes' => ProductJsonColumns::strings($product['variant_axes']),
            'variants' => array_map(static function (array $variant): array {
                \assert(\is_string($variant['id']) && (null === $variant['sku'] || \is_string($variant['sku'])) && (null === $variant['ean'] || \is_string($variant['ean'])));

                return ['id' => $variant['id'], 'values' => ProductJsonColumns::strings($variant['option_values']), 'sku' => $variant['sku'] ?? '', 'ean' => $variant['ean'] ?? ''];
            }, $variants),
            'published' => $product['published'],
        ];
    }

    public function publishedIdByPublicId(int $publicId): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM catalog_product WHERE public_id = :public_id AND status = :published',
            ['public_id' => $publicId, 'published' => ProductStatus::Published->value],
            ['public_id' => ParameterType::INTEGER],
        );
        if (false === $id) {
            return null;
        }
        \assert(\is_string($id));

        return $id;
    }

    /**
     * @return list<array{id: string, name: string, slug: string}> from the root to the category of the path
     */
    private function breadcrumb(CategoryPath $path): array
    {
        $ids = array_map(static fn (CategoryId $id): string => $id->toString(), $path->ancestorIds());
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.name, c.slug
             FROM unnest(CAST(:ids AS uuid[])) WITH ORDINALITY AS t(id, position)
             JOIN catalog_category c ON c.id = t.id
             ORDER BY t.position',
            ['ids' => '{'.implode(',', $ids).'}'],
        );

        return array_map(static function (array $row): array {
            \assert(\is_string($row['id']) && \is_string($row['name']) && \is_string($row['slug']));

            return ['id' => $row['id'], 'name' => $row['name'], 'slug' => $row['slug']];
        }, $rows);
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
        return array_map(static fn (array $image): array => ['key' => $image['key'], 'alt' => $image['alt']], $images);
    }
}

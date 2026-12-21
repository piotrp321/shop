<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\VariantSource;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Domain\Product\VariantId;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Reads variants straight from the Catalog tables with DBAL, one statement per call, on the primary keys.
 */
final readonly class DbalVariantSource implements VariantSource
{
    public function __construct(private Connection $connection)
    {
    }

    public function summaries(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT v.id, v.product_id, v.sku, p.name, v.option_values, p.images->0 AS main_image, p.status = :published AS published
             FROM catalog_product_variant v
             JOIN catalog_product p ON p.id = v.product_id
             WHERE v.id = ANY(CAST(:ids AS uuid[]))',
            [
                'ids' => self::uuidArray(array_map(static fn (VariantId $id): string => $id->toString(), $ids)),
                'published' => ProductStatus::Published->value,
            ],
        );

        return array_map(static function (array $row): array {
            \assert(\is_string($row['id']) && \is_string($row['product_id']) && \is_string($row['name']) && \is_bool($row['published']) && (null === $row['sku'] || \is_string($row['sku'])));

            return [
                'id' => $row['id'],
                'productId' => $row['product_id'],
                'name' => $row['name'],
                'values' => self::values($row['option_values']),
                'mainImage' => self::mainImage($row['main_image']),
                'published' => $row['published'],
                'sku' => $row['sku'],
            ];
        }, $rows);
    }

    public function find(VariantId $id): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT v.id, v.product_id, p.tax_class
             FROM catalog_product_variant v
             JOIN catalog_product p ON p.id = v.product_id
             WHERE v.id = CAST(:id AS uuid)',
            ['id' => $id->toString()],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['id']) && \is_string($row['product_id']) && \is_string($row['tax_class']));

        return ['id' => $row['id'], 'productId' => $row['product_id'], 'taxClass' => $row['tax_class']];
    }

    public function findMany(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT v.id, v.product_id, p.tax_class
             FROM catalog_product_variant v
             JOIN catalog_product p ON p.id = v.product_id
             WHERE v.id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => self::uuidArray(array_map(static fn (VariantId $id): string => $id->toString(), $ids))],
        );

        return array_map(static function (array $row): array {
            \assert(\is_string($row['id']) && \is_string($row['product_id']) && \is_string($row['tax_class']));

            return ['id' => $row['id'], 'productId' => $row['product_id'], 'taxClass' => $row['tax_class']];
        }, $rows);
    }

    public function idsBySku(array $skus): array
    {
        if ([] === $skus) {
            return [];
        }

        $ids = [];
        foreach ($this->connection->fetchAllKeyValue('SELECT sku, id FROM catalog_product_variant WHERE sku IN (:skus)', ['skus' => $skus], ['skus' => ArrayParameterType::STRING]) as $sku => $id) {
            \assert(\is_string($id));
            $ids[(string) $sku] = $id;
        }

        return $ids;
    }

    public function ofProducts(array $ids, bool $withDetails = true): array
    {
        if ([] === $ids) {
            return [];
        }

        // Without the details the statement leaves out the name and the images, the wide columns of the table: it then
        // reads only the columns of the covering indexes catalog_product_offer_idx and catalog_product_variant_offer_idx.
        $details = $withDetails ? 'p.name, p.images->0 AS main_image' : "'' AS name, NULL AS main_image";
        $rows = $this->connection->fetchAllAssociative(
            'SELECT p.id AS product_id, '.$details.', p.variant_axes, p.tax_class, p.status = :published AS published, v.id AS variant_id, v.option_values, v.sku
             FROM catalog_product p
             JOIN catalog_product_variant v ON v.product_id = p.id
             WHERE p.id = ANY(CAST(:ids AS uuid[]))
             ORDER BY p.id, v.position',
            [
                'ids' => self::uuidArray(array_map(static fn (ProductId $id): string => $id->toString(), $ids)),
                'published' => ProductStatus::Published->value,
            ],
        );

        $products = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['product_id']) && \is_string($row['variant_id']));
            \assert(\is_string($row['tax_class']) && \is_bool($row['published']) && \is_string($row['name']));
            $products[$row['product_id']] ??= [
                'productId' => $row['product_id'],
                'name' => $row['name'],
                'axes' => self::values($row['variant_axes']),
                'taxClass' => $row['tax_class'],
                'published' => $row['published'],
                'mainImage' => self::mainImage($row['main_image']),
                'variants' => [],
            ];
            // A variant without an SKU has NULL in the column.
            $products[$row['product_id']]['variants'][] = ['id' => $row['variant_id'], 'values' => self::values($row['option_values']), 'sku' => \is_string($row['sku']) ? $row['sku'] : ''];
        }

        return array_values($products);
    }

    public function page(?VariantId $after, int $limit): array
    {
        // Two statements rather than "IS NULL OR", so the cursor stays an index condition of the primary key.
        $select = 'SELECT v.id, p.name, v.option_values, p.tax_class
                   FROM catalog_product_variant v
                   JOIN catalog_product p ON p.id = v.product_id';
        $rows = null === $after
            ? $this->connection->fetchAllAssociative(
                $select.' ORDER BY v.id LIMIT :limit',
                ['limit' => $limit],
                ['limit' => ParameterType::INTEGER],
            )
            : $this->connection->fetchAllAssociative(
                $select.' WHERE v.id > CAST(:after AS uuid) ORDER BY v.id LIMIT :limit',
                ['after' => $after->toString(), 'limit' => $limit],
                ['limit' => ParameterType::INTEGER],
            );

        return array_map(static function (array $row): array {
            \assert(\is_string($row['id']) && \is_string($row['name']) && \is_string($row['tax_class']));

            return [
                'id' => $row['id'],
                'productName' => $row['name'],
                'values' => self::values($row['option_values']),
                'taxClass' => $row['tax_class'],
            ];
        }, $rows);
    }

    /**
     * The first image of the JSON list of the product (`images->0`), null for a product without images.
     *
     * @return array{key: string, alt: string}|null
     */
    private static function mainImage(mixed $json): ?array
    {
        if (!\is_string($json)) {
            return null;
        }
        $image = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($image) && \is_string($image['key']) && \is_string($image['alt']));

        return ['key' => $image['key'], 'alt' => $image['alt']];
    }

    /**
     * A PostgreSQL array literal of validated UUIDs (hex digits and dashes only), bound as one parameter.
     *
     * @param list<string> $ids
     */
    private static function uuidArray(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }

    /**
     * @return list<string>
     */
    private static function values(mixed $json): array
    {
        \assert(\is_string($json));
        $values = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($values) && array_is_list($values));

        /** @var list<string> $values */
        return $values;
    }
}

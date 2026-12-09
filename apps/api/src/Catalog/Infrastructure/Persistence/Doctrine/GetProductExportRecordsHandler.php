<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\GetProductExportRecords;
use App\Catalog\Application\Query\ProductExportRecord;
use App\Catalog\Application\Query\ProductExportVariant;
use App\Catalog\Application\Query\ProductParameterView;
use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductId;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Read with DBAL in four queries for a page, each by primary keys or the indexes of the product: the products, their
 * additional categories, their variants and the slug paths of every category they name (from the ids of the category's
 * materialized path).
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductExportRecordsHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<ProductExportRecord>
     */
    public function __invoke(GetProductExportRecords $query): array
    {
        if (\count($query->productIds) > GetProductExportRecords::MAX_IDS) {
            throw new \InvalidArgumentException(\sprintf('At most %d products at once.', GetProductExportRecords::MAX_IDS));
        }
        $ids = array_values(array_unique(array_map(strtolower(...), array_filter($query->productIds, Uuid::isValid(...)))));
        if ([] === $ids) {
            return [];
        }
        $idList = '{'.implode(',', $ids).'}';

        $products = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, code, slug, name, brand, short_description, description, status, tax_class, primary_category_id, parameters, variant_axes, version
             FROM catalog_product WHERE id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => $idList],
        ) as $row) {
            \assert(\is_string($row['id']));
            $products[$row['id']] = $row;
        }
        if ([] === $products) {
            return [];
        }

        $additional = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT product_id, category_id FROM catalog_product_category WHERE product_id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => $idList],
        ) as $row) {
            \assert(\is_string($row['product_id']) && \is_string($row['category_id']));
            $additional[$row['product_id']][] = $row['category_id'];
        }

        $variants = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, product_id, sku, ean, option_values FROM catalog_product_variant WHERE product_id = ANY(CAST(:ids AS uuid[])) ORDER BY product_id, position',
            ['ids' => $idList],
        ) as $row) {
            \assert(\is_string($row['id']) && \is_string($row['product_id']) && (null === $row['sku'] || \is_string($row['sku'])) && (null === $row['ean'] || \is_string($row['ean'])));
            $variants[$row['product_id']][] = new ProductExportVariant($row['id'], $row['sku'] ?? '', $row['ean'] ?? '', ProductJsonColumns::strings($row['option_values']));
        }

        $categoryIds = array_values(array_unique([...array_map(static fn (array $product): string => self::string($product['primary_category_id']), $products), ...array_merge([], ...array_values($additional))]));
        $paths = $this->slugPaths($categoryIds);

        $records = [];
        foreach ($ids as $id) {
            $product = $products[$id] ?? null;
            if (null === $product) {
                continue;
            }
            $additionalPaths = array_map(static fn (string $categoryId): string => $paths[$categoryId] ?? '', $additional[$id] ?? []);
            sort($additionalPaths);
            $code = $product['code'];
            \assert(null === $code || \is_string($code));
            $records[] = new ProductExportRecord(
                $id,
                // A product stored without a code has the code of its id (CSV-TRANSFER, K3).
                $code ?? ProductCode::ofId(ProductId::fromString($id))->value(),
                self::string($product['slug']),
                self::string($product['name']),
                self::string($product['brand']),
                self::string($product['short_description']),
                self::string($product['description']),
                self::string($product['status']),
                self::string($product['tax_class']),
                $paths[self::string($product['primary_category_id'])] ?? '',
                $additionalPaths,
                array_map(static fn (array $parameter): ProductParameterView => new ProductParameterView($parameter['name'], $parameter['value']), ProductJsonColumns::parameters($product['parameters'])),
                ProductJsonColumns::strings($product['variant_axes']),
                $variants[$id] ?? [],
                \is_int($product['version']) ? $product['version'] : (int) self::string($product['version']),
            );
        }

        return $records;
    }

    /**
     * @param list<string> $categoryIds
     *
     * @return array<string, string> the slug path of each category, e.g. `odziez/koszulki`, by id
     */
    private function slugPaths(array $categoryIds): array
    {
        if ([] === $categoryIds) {
            return [];
        }
        $paths = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT c.id, string_agg(a.slug, '/' ORDER BY p.position) AS slug_path
             FROM catalog_category c
             CROSS JOIN LATERAL unnest(string_to_array(trim(BOTH '/' FROM c.path), '/')) WITH ORDINALITY AS p(ancestor_id, position)
             JOIN catalog_category a ON a.id = CAST(p.ancestor_id AS uuid)
             WHERE c.id = ANY(CAST(:ids AS uuid[]))
             GROUP BY c.id",
            ['ids' => '{'.implode(',', $categoryIds).'}'],
        ) as $row) {
            \assert(\is_string($row['id']) && \is_string($row['slug_path']));
            $paths[$row['id']] = $row['slug_path'];
        }

        return $paths;
    }

    private static function string(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }
}

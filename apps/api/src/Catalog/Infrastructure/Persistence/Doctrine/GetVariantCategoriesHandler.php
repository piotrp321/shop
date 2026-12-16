<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\GetVariantCategories;
use App\Catalog\Application\Query\VariantCategoriesView;
use App\Catalog\Domain\Product\VariantId;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One statement over the primary keys and the index of catalog_product_category: the main and the additional
 * categories of the products of the variants, with their materialized paths, which name every ancestor.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetVariantCategoriesHandler
{
    private const string SQL = <<<'SQL'
        WITH v AS (SELECT id, product_id FROM catalog_product_variant WHERE id = ANY(CAST(:ids AS uuid[])))
        SELECT v.id AS variant_id, v.product_id, c.path
        FROM v JOIN catalog_product p ON p.id = v.product_id JOIN catalog_category c ON c.id = p.primary_category_id
        UNION ALL
        SELECT v.id, v.product_id, c.path
        FROM v JOIN catalog_product_category pc ON pc.product_id = v.product_id JOIN catalog_category c ON c.id = pc.category_id
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, VariantCategoriesView> by variant id
     */
    public function __invoke(GetVariantCategories $query): array
    {
        if ([] === $query->variantIds) {
            return [];
        }
        if (\count($query->variantIds) > GetVariantCategories::MAX_VARIANTS) {
            throw new \InvalidArgumentException('Too many variants.');
        }
        $ids = array_map(static fn (string $id): string => VariantId::fromString($id)->toString(), $query->variantIds);

        $products = [];
        $categories = [];
        foreach ($this->connection->fetchAllAssociative(self::SQL, ['ids' => '{'.implode(',', $ids).'}']) as $row) {
            \assert(\is_string($row['variant_id']) && \is_string($row['product_id']) && \is_string($row['path']));
            $products[$row['variant_id']] = $row['product_id'];
            foreach (explode('/', trim($row['path'], '/')) as $categoryId) {
                $categories[$row['variant_id']][$categoryId] = true;
            }
        }

        $views = [];
        foreach ($products as $variantId => $productId) {
            $views[$variantId] = new VariantCategoriesView($variantId, $productId, array_keys($categories[$variantId] ?? []));
        }

        return $views;
    }
}

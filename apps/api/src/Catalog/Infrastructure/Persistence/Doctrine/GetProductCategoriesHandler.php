<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\GetProductCategories;
use App\Catalog\Domain\Product\ProductId;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One statement over the primary key of catalog_product and the product_id index of catalog_product_category: the
 * main and the additional categories of the products, with their materialized paths, which name every ancestor.
 * Unlike GetVariantCategoriesHandler it does not look the variants up in their primary key, a random read per variant.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductCategoriesHandler
{
    private const string SQL = <<<'SQL'
        SELECT p.id AS product_id, c.path
        FROM catalog_product p JOIN catalog_category c ON c.id = p.primary_category_id
        WHERE p.id = ANY(CAST(:ids AS uuid[]))
        UNION ALL
        SELECT pc.product_id, c.path
        FROM catalog_product_category pc JOIN catalog_category c ON c.id = pc.category_id
        WHERE pc.product_id = ANY(CAST(:ids AS uuid[]))
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, list<string>> the categories of the product and their ancestors, each once, by product id
     *
     * @throws \InvalidArgumentException a product id is not a UUID, or there are too many
     */
    public function __invoke(GetProductCategories $query): array
    {
        if ([] === $query->productIds) {
            return [];
        }
        if (\count($query->productIds) > GetProductCategories::MAX_PRODUCTS) {
            throw new \InvalidArgumentException('Too many products.');
        }
        $ids = array_values(array_unique(array_map(static fn (string $id): string => ProductId::fromString($id)->toString(), $query->productIds)));

        $categories = [];
        foreach ($this->connection->fetchAllAssociative(self::SQL, ['ids' => '{'.implode(',', $ids).'}']) as $row) {
            \assert(\is_string($row['product_id']) && \is_string($row['path']));
            foreach (explode('/', trim($row['path'], '/')) as $categoryId) {
                $categories[$row['product_id']][$categoryId] = true;
            }
        }

        return array_map(array_keys(...), $categories);
    }
}

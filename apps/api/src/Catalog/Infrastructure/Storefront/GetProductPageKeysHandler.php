<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Storefront;

use App\Catalog\Application\Query\GetProductPageKeys;
use App\Catalog\Application\Query\ProductPageKeys;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One query: the slug of each product and the materialized paths (`/<id>/<id>/`, from the root) of its primary and
 * additional categories, so the ancestors come with them.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetProductPageKeysHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, ProductPageKeys> by the product id in lowercase; an unknown product is left out
     *
     * @throws \InvalidArgumentException when there are more than MAX_PRODUCTS ids
     */
    public function __invoke(GetProductPageKeys $query): array
    {
        if (\count($query->productIds) > GetProductPageKeys::MAX_PRODUCTS) {
            throw new \InvalidArgumentException('At most 1000 products can be read at once.');
        }
        $ids = array_values(array_unique(array_map(strtolower(...), $query->productIds)));
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT p.id::text AS id, p.slug, c.path
                FROM catalog_product p
                JOIN catalog_category c ON c.id = p.primary_category_id
                WHERE p.id IN (:ids)
                UNION ALL
                SELECT p.id::text, p.slug, c.path
                FROM catalog_product p
                JOIN catalog_product_category pc ON pc.product_id = p.id
                JOIN catalog_category c ON c.id = pc.category_id
                WHERE p.id IN (:ids)
                SQL,
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        /** @var list<array{id: string, slug: string, path: string}> $rows */
        $slugs = [];
        $categories = [];
        foreach ($rows as $row) {
            $id = strtolower($row['id']);
            $slugs[$id] = $row['slug'];
            foreach (explode('/', trim($row['path'], '/')) as $categoryId) {
                $categories[$id][strtolower($categoryId)] = true;
            }
        }

        $keys = [];
        foreach ($slugs as $id => $slug) {
            $keys[$id] = new ProductPageKeys($id, $slug, array_keys($categories[$id] ?? []));
        }

        return $keys;
    }
}

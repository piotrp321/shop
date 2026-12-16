<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\CategoryMembershipHistory;
use App\Catalog\Application\Query\GetCategoryMembershipHistory;
use App\Catalog\Domain\Product\ProductId;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Four statements: the current categories of the products (primary keys and the index of catalog_product_category),
 * their changes since the moment (the index on product and moment), the changes of parents since the moment (the
 * index on the moment; moves of categories are rare) and the paths of every category those name, from which the
 * current parent of each category on the paths follows.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetCategoryMembershipHistoryHandler
{
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    public function __construct(private Connection $connection)
    {
    }

    public function __invoke(GetCategoryMembershipHistory $query): CategoryMembershipHistory
    {
        $ids = '{'.implode(',', array_map(static fn (string $id): string => ProductId::fromString($id)->toString(), $query->productIds)).'}';
        $since = $query->since->format(self::MOMENT);
        $named = [];

        $productCategories = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT id AS product_id, primary_category_id AS category_id FROM catalog_product WHERE id = ANY(CAST(:ids AS uuid[])) '
            .'UNION ALL SELECT product_id, category_id FROM catalog_product_category WHERE product_id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => $ids],
        ) as $row) {
            \assert(\is_string($row['product_id']) && \is_string($row['category_id']));
            $productCategories[$row['product_id']][$row['category_id']] = $row['category_id'];
            $named[$row['category_id']] = true;
        }

        $productChanges = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT product_id, categories_before, changed_at FROM catalog_product_category_change '
            .'WHERE product_id = ANY(CAST(:ids AS uuid[])) AND changed_at > CAST(:since AS timestamptz) ORDER BY changed_at, id',
            ['ids' => $ids, 'since' => $since],
        ) as $row) {
            \assert(\is_string($row['product_id']) && \is_string($row['categories_before']) && \is_string($row['changed_at']));
            $before = json_decode($row['categories_before'], true, flags: \JSON_THROW_ON_ERROR);
            \assert(\is_array($before));
            $before = array_values(array_filter($before, '\is_string'));
            foreach ($before as $categoryId) {
                $named[$categoryId] = true;
            }
            $productChanges[] = ['productId' => $row['product_id'], 'before' => $before, 'at' => new \DateTimeImmutable($row['changed_at'])];
        }

        $parentChanges = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT category_id, parent_before, changed_at FROM catalog_category_parent_change '
            .'WHERE changed_at > CAST(:since AS timestamptz) ORDER BY changed_at, id',
            ['since' => $since],
        ) as $row) {
            \assert(\is_string($row['category_id']) && (null === $row['parent_before'] || \is_string($row['parent_before'])) && \is_string($row['changed_at']));
            $named[$row['category_id']] = true;
            if (null !== $row['parent_before']) {
                $named[$row['parent_before']] = true;
            }
            $parentChanges[] = ['categoryId' => $row['category_id'], 'before' => $row['parent_before'], 'at' => new \DateTimeImmutable($row['changed_at'])];
        }

        $parents = [];
        if ([] !== $named) {
            foreach ($this->connection->fetchFirstColumn(
                'SELECT path FROM catalog_category WHERE id = ANY(CAST(:ids AS uuid[]))',
                ['ids' => '{'.implode(',', array_keys($named)).'}'],
            ) as $path) {
                \assert(\is_string($path));
                $parent = null;
                foreach (explode('/', trim($path, '/')) as $categoryId) {
                    $parents[$categoryId] = $parent;
                    $parent = $categoryId;
                }
            }
        }

        return new CategoryMembershipHistory(
            array_map(static fn (array $categories): array => array_values($categories), $productCategories),
            $productChanges,
            $parents,
            $parentChanges,
        );
    }
}

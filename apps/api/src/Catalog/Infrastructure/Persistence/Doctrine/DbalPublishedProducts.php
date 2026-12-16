<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Domain\Product\ProductStatus;
use App\Customer\Application\Port\PublishedProducts;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The port of the favourites of Customer: one read by the primary key (at most 500 ids of a merge).
 */
final readonly class DbalPublishedProducts implements PublishedProducts
{
    public function __construct(private Connection $connection)
    {
    }

    public function among(array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $found = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT id FROM catalog_product WHERE id IN (:ids) AND status = :status',
            ['ids' => $productIds, 'status' => ProductStatus::Published->value],
            ['ids' => ArrayParameterType::STRING],
        ) as $id) {
            if (\is_string($id)) {
                $found[$id] = true;
            }
        }

        return array_values(array_filter($productIds, static fn (string $id): bool => isset($found[$id])));
    }
}

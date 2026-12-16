<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\GetCategoryNames;
use App\Catalog\Domain\Category\CategoryId;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetCategoryNamesHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, string> the name by category id
     */
    public function __invoke(GetCategoryNames $query): array
    {
        if ([] === $query->categoryIds) {
            return [];
        }
        $ids = array_map(static fn (string $id): string => CategoryId::fromString($id)->toString(), $query->categoryIds);
        $names = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, name FROM catalog_category WHERE id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => '{'.implode(',', $ids).'}'],
        ) as $row) {
            \assert(\is_string($row['id']) && \is_string($row['name']));
            $names[$row['id']] = $row['name'];
        }

        return $names;
    }
}

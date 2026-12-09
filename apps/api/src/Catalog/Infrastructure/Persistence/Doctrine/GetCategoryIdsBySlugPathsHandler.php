<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\GetCategoryIdsBySlugPaths;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The slug path of a category is built from the ids of its materialized path, as the export of products builds it
 * (GetProductExportRecordsHandler). The tree has at most a few thousand categories, so one read builds every path.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetCategoryIdsBySlugPathsHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, string> the category id by slug path
     */
    public function __invoke(GetCategoryIdsBySlugPaths $query): array
    {
        $paths = array_values(array_unique($query->paths));
        if ([] === $paths) {
            return [];
        }
        $ids = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT id, slug_path FROM (
                 SELECT c.id, string_agg(a.slug, '/' ORDER BY p.position) AS slug_path
                 FROM catalog_category c
                 CROSS JOIN LATERAL unnest(string_to_array(trim(BOTH '/' FROM c.path), '/')) WITH ORDINALITY AS p(ancestor_id, position)
                 JOIN catalog_category a ON a.id = CAST(p.ancestor_id AS uuid)
                 GROUP BY c.id
             ) paths WHERE slug_path IN (:paths)",
            ['paths' => $paths],
            ['paths' => ArrayParameterType::STRING],
        ) as $row) {
            \assert(\is_string($row['id']) && \is_string($row['slug_path']));
            $ids[$row['slug_path']] = $row['id'];
        }

        return $ids;
    }
}

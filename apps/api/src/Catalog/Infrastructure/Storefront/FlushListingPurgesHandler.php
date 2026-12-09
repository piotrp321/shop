<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Storefront;

use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Purges the listings waiting in ListingPurges with their ancestors: for every such category the list of the API
 * filtered by it (`category-<id>`) and the HTML of its listing (`listing-<path of slugs>`), in one purge and once more
 * after the second purge delay (StorefrontCache::invalidateTags). The paths are read when the window ends, so they
 * are current; a category that no longer exists is passed over (a change of the tree drops the whole catalog). A
 * failure leaves the categories in the set and the message is retried.
 */
#[AsMessageHandler(bus: 'indexing.bus')]
final readonly class FlushListingPurgesHandler
{
    public function __construct(
        private ListingPurges $listings,
        private StorefrontCache $cache,
        private Connection $connection,
    ) {
    }

    /**
     * @throws StorefrontCacheFailure|\RedisException a transient failure; Messenger retries the message
     */
    public function __invoke(FlushListingPurges $message): void
    {
        $categoryIds = $this->listings->take();
        if ([] === $categoryIds) {
            return;
        }

        $tags = $this->tags($categoryIds);
        if ([] !== $tags) {
            $this->cache->invalidateTags($tags);
        }
        $this->listings->done($categoryIds);
    }

    /**
     * One query by the primary keys: the categories and the ancestors on their materialized paths (`/<id>/<id>/`).
     *
     * @param list<string> $categoryIds
     *
     * @return list<string>
     */
    private function tags(array $categoryIds): array
    {
        /** @var list<array{id: string, slug: string, path: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT DISTINCT a.id::text AS id, a.slug, a.path
                FROM catalog_category c
                JOIN catalog_category a ON a.id = ANY (CAST(string_to_array(trim(BOTH '/' FROM c.path), '/') AS uuid[]))
                WHERE c.id IN (:ids)
                SQL,
            ['ids' => $categoryIds],
            ['ids' => ArrayParameterType::STRING],
        );

        $slugs = [];
        foreach ($rows as $row) {
            $slugs[strtolower($row['id'])] = $row['slug'];
        }
        $tags = [];
        foreach ($rows as $row) {
            $path = array_map(static fn (string $id): string => $slugs[strtolower($id)], explode('/', trim($row['path'], '/')));
            $tags[] = CacheTags::category($row['id']);
            $tags[] = CacheTags::listing($path);
        }

        return $tags;
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Storefront;

use App\Catalog\Application\Port\StorefrontCatalogCache;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * StorefrontCatalogCache over StorefrontCache: the tags of a product page (`product-<id>` for the reads of the API,
 * `product-page-<publicId>` for the HTML and the 404 of the read by the number) and the categories of the products for ListingPurges,
 * read with one query by the primary keys (drafts included, so an unpublished product drops its pages too).
 */
final readonly class HttpStorefrontCatalogCache implements StorefrontCatalogCache
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(
        private StorefrontCache $cache,
        private ListingPurges $listings,
        private Connection $connection,
    ) {
    }

    public function invalidateCatalog(): void
    {
        $this->cache->invalidateTags([CacheTags::CATALOG]);
    }

    public function invalidateProducts(array $productIds, array $categoryIdsBefore = []): void
    {
        $productIds = self::uuids($productIds);
        $categoryIds = array_fill_keys(self::uuids($categoryIdsBefore), true);
        if ([] === $productIds) {
            $this->listings->add(array_keys($categoryIds));

            return;
        }

        /** @var list<array{id: string, public_id: int, category_id: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT p.id::text AS id, p.public_id, p.primary_category_id::text AS category_id
                FROM catalog_product p
                WHERE p.id IN (:ids)
                UNION ALL
                SELECT p.id::text, p.public_id, pc.category_id::text
                FROM catalog_product_category pc
                JOIN catalog_product p ON p.id = pc.product_id
                WHERE pc.product_id IN (:ids)
                SQL,
            ['ids' => $productIds],
            ['ids' => ArrayParameterType::STRING],
        );

        $tags = [];
        foreach ($rows as $row) {
            $tags[CacheTags::product($row['id'])] = true;
            $tags[CacheTags::productPage($row['public_id'])] = true;
            $categoryIds[strtolower($row['category_id'])] = true;
        }
        if ([] !== $tags) {
            $this->cache->invalidateTags(array_keys($tags));
        }
        $this->listings->add(array_map(strval(...), array_keys($categoryIds)));
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string> in lower case, each once
     *
     * @throws \InvalidArgumentException
     */
    private static function uuids(array $ids): array
    {
        foreach ($ids as $id) {
            if (1 !== preg_match(self::UUID, $id)) {
                throw new \InvalidArgumentException('A product or a category must be named by its UUID.');
            }
        }

        return array_values(array_unique(array_map(strtolower(...), $ids)));
    }
}

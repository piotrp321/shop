<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\PromotedProduct;
use App\Catalog\Application\Port\PromotedProducts;
use App\Catalog\Domain\Product\VariantId;
use Doctrine\DBAL\Connection;

/**
 * The published products of a list of variants in one statement over the primary keys (the variants by id, their
 * products by id), in the order of the list. The list is short (the home page names at most 200 variants).
 */
final readonly class DbalPromotedProducts implements PromotedProducts
{
    // The ids are validated UUIDs in a text array parameter, never concatenated into the statement.
    public const string SQL = <<<'SQL'
        SELECT p.id, p.public_id, p.name, p.short_description, p.images->0 AS main_image
        FROM unnest(CAST(:ids AS uuid[])) WITH ORDINALITY AS wanted(variant_id, rank)
        JOIN catalog_product_variant v ON v.id = wanted.variant_id
        JOIN catalog_product p ON p.id = v.product_id
        WHERE p.status = 'published'
        ORDER BY wanted.rank
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    public function of(array $variantIds, int $limit): array
    {
        if ([] === $variantIds) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn (string $id): string => VariantId::fromString($id)->toString(), $variantIds)));

        $products = [];
        foreach ($this->connection->fetchAllAssociative(self::SQL, ['ids' => '{'.implode(',', $ids).'}']) as $row) {
            \assert(\is_string($row['id']) && \is_int($row['public_id']) && \is_string($row['name']) && \is_string($row['short_description']));
            if (isset($products[$row['id']])) {
                continue;
            }
            $image = null;
            if (\is_string($row['main_image'])) {
                $decoded = json_decode($row['main_image'], true, flags: \JSON_THROW_ON_ERROR);
                \assert(\is_array($decoded) && \is_string($decoded['key'] ?? null) && \is_string($decoded['alt'] ?? null));
                $image = ['key' => $decoded['key'], 'alt' => $decoded['alt']];
            }
            $products[$row['id']] = new PromotedProduct($row['id'], $row['public_id'], $row['name'], $row['short_description'], $image);
            if (\count($products) >= $limit) {
                break;
            }
        }

        return array_values($products);
    }
}

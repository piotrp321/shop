<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\Sku;
use Doctrine\DBAL\Connection;

/**
 * The product whose code is the search term of the product list of the panel (CSV-TRANSFER, K4): the term by the rule of
 * the code (so `namiot-1` finds NAMIOT-1), one read of the unique index; else the product of the variant whose SKU is the
 * term by the rule of the SKU, one read of its unique index (docs/features/stock-transfers/spec.md, A6: the stock list and
 * the form of a transfer find a variant by its SKU). The database source of the list (the fallback) adds the product found
 * to the products whose name has the term; the search index finds the same by its fields `code` and `skus`.
 */
final class ProductByCode
{
    private function __construct()
    {
    }

    /**
     * @return list<string> the ids of the product of the code and of the product of the SKU, empty when the term is neither
     */
    public static function ids(Connection $connection, string $term): array
    {
        return array_values(array_unique(array_filter([self::byCode($connection, $term), self::bySku($connection, $term)])));
    }

    private static function byCode(Connection $connection, string $term): ?string
    {
        try {
            $code = ProductCode::optional($term);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (null === $code) {
            return null;
        }
        $id = $code->hasTheFormOfAnId()
            // A product stored without a code has the code of its id (K3): its primary key finds it.
            ? $connection->fetchOne('SELECT id FROM catalog_product WHERE code = :code OR (code IS NULL AND id = CAST(:code AS uuid))', ['code' => $code->value()])
            : $connection->fetchOne('SELECT id FROM catalog_product WHERE code = :code', ['code' => $code->value()]);

        return \is_string($id) ? $id : null;
    }

    private static function bySku(Connection $connection, string $term): ?string
    {
        try {
            $sku = Sku::optional($term);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (null === $sku) {
            return null;
        }
        $id = $connection->fetchOne('SELECT product_id FROM catalog_product_variant WHERE sku = :sku', ['sku' => $sku->value()]);

        return \is_string($id) ? $id : null;
    }
}

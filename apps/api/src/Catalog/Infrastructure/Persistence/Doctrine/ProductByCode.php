<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Domain\Product\ProductCode;
use Doctrine\DBAL\Connection;

/**
 * The product whose code is the search term of the product list of the panel (CSV-TRANSFER, K4): the term by the rule of
 * the code (so `namiot-1` finds NAMIOT-1), one read of the unique index. Both sources of the list add the product found to
 * the products whose name has the term, so the search index needs no field of the code.
 */
final class ProductByCode
{
    private function __construct()
    {
    }

    /**
     * @return string|null the id of the product, null when the term is no code or no product has it
     */
    public static function id(Connection $connection, string $term): ?string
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
            // A product the backfill has not reached yet has the code of its id (K3): its primary key finds it.
            ? $connection->fetchOne('SELECT id FROM catalog_product WHERE code = :code OR (code IS NULL AND id = CAST(:code AS uuid))', ['code' => $code->value()])
            : $connection->fetchOne('SELECT id FROM catalog_product WHERE code = :code', ['code' => $code->value()]);

        return \is_string($id) ? $id : null;
    }
}

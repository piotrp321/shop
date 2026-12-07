<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory;

use App\Inventory\Domain\Warehouse\Warehouse;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Stored stocks of variants for the tests, written on the given connection (the test's own, rolled back, or an
 * independent one that commits). A stock is written as a receipt would leave it: the row and one receipt movement,
 * which keeps physical = the sum of the physical deltas of the history, and the units in the main warehouse (or in the
 * given ones, which then must sum up to physical), as the migration and the receipts leave them.
 */
final class StockFixture
{
    /**
     * @param array<string, int>|null $warehouses the units by warehouse id; null puts all of them in the main one
     *
     * @return string the variant id
     */
    public static function stock(Connection $connection, int $physical, int $reserved = 0, int $version = 1, ?string $variantId = null, ?string $productId = null, ?array $warehouses = null): string
    {
        $variantId ??= (string) Uuid::v7();
        $connection->executeStatement(
            'INSERT INTO inventory_stock_item (variant_id, product_id, physical, reserved, version, updated_at) VALUES (?, ?, ?, ?, ?, now())',
            [$variantId, $productId, $physical, $reserved, $version],
        );
        $connection->executeStatement(
            "INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reference, source, occurred_at) VALUES (?, ?, 'receipt', ?, 0, ?, 0, ?, 'seed', now())",
            [(string) Uuid::v7(), $variantId, $physical, $physical, 'fixture:'.Uuid::v7()->toRfc4122()],
        );
        foreach ($warehouses ?? [Warehouse::MAIN_ID => $physical] as $warehouseId => $units) {
            if ($units > 0) {
                $connection->executeStatement(
                    'INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) VALUES (?, ?, ?)',
                    [$variantId, $warehouseId, $units],
                );
            }
        }

        return $variantId;
    }

    /**
     * Deletes everything Inventory stored for the variants and the reservations, on a connection that commits.
     *
     * @param list<string> $variantIds
     * @param list<string> $reservationKeys
     */
    public static function delete(Connection $connection, array $variantIds, array $reservationKeys): void
    {
        if ([] !== $reservationKeys) {
            $connection->executeStatement('DELETE FROM inventory_reservation_line WHERE reservation_key IN (?)', [$reservationKeys], [ArrayParameterType::STRING]);
            $connection->executeStatement('DELETE FROM inventory_reservation WHERE reservation_key IN (?)', [$reservationKeys], [ArrayParameterType::STRING]);
        }
        if ([] !== $variantIds) {
            $connection->executeStatement('DELETE FROM inventory_warehouse_stock WHERE variant_id IN (?)', [$variantIds], [ArrayParameterType::STRING]);
            $connection->executeStatement('DELETE FROM inventory_stock_movement WHERE variant_id IN (?)', [$variantIds], [ArrayParameterType::STRING]);
            $connection->executeStatement('DELETE FROM inventory_stock_item WHERE variant_id IN (?)', [$variantIds], [ArrayParameterType::STRING]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine;

use App\Inventory\Application\Port\StockTransferReader;
use App\Inventory\Application\Query\StockTransferDetail;
use App\Inventory\Application\Query\StockTransferLineView;
use App\Inventory\Application\Query\StockTransferStepView;
use App\Inventory\Application\Query\StockTransferSummary;
use App\Inventory\Application\Query\WarehouseRef;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Transfer\StockTransfer;
use App\Inventory\Domain\Transfer\TransferStatus;
use App\Inventory\Domain\Warehouse\WarehouseId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The transfers of the panel with plain statements. A page is read by the unique number (newest first); within a
 * status by (status, number), within a warehouse by the indexes of the source and the destination, merged; the page is
 * limited before the warehouses are joined (StockTransferListPlanTest).
 */
final readonly class DbalStockTransferReader implements StockTransferReader
{
    private const string SELECT = 'SELECT t.id, t.number, t.status, t.line_count, t.total_quantity, t.created_at, t.created_by, t.note, t.version,
        t.dispatched_at, t.dispatched_by, t.received_at, t.received_by, t.cancelled_at, t.cancelled_by,
        s.id AS source_id, s.code AS source_code, s.name AS source_name, d.id AS destination_id, d.code AS destination_code, d.name AS destination_name
        FROM inventory_stock_transfer t
        JOIN inventory_warehouse s ON s.id = t.source_warehouse_id
        JOIN inventory_warehouse d ON d.id = t.destination_warehouse_id';

    public function __construct(private Connection $connection)
    {
    }

    public function page(?string $status, ?string $warehouseId, ?int $after, int $limit): array
    {
        $where = [];
        $parameters = ['limit' => $limit];
        $types = ['limit' => ParameterType::INTEGER];
        if (null !== $status) {
            $where[] = 'status = :status';
            $parameters['status'] = $status;
        }
        if (null !== $after) {
            $where[] = 'number < :after';
            $parameters['after'] = $after;
            $types['after'] = ParameterType::INTEGER;
        }
        $condition = static fn (string ...$where): string => [] === $where ? '' : ' WHERE '.implode(' AND ', $where);
        if (null === $warehouseId) {
            $from = 'inventory_stock_transfer'.$condition(...$where);
            $transfers = '(SELECT * FROM '.$from.' ORDER BY number DESC LIMIT :limit)';
        } else {
            // The transfers out of and into the warehouse, each in the order of its index and merged (a source is never
            // the destination, so no transfer is in both), instead of an OR the planner would sort.
            $parameters['warehouse'] = $warehouseId;
            $transfers = '(SELECT * FROM inventory_stock_transfer'.$condition(...[...$where, 'source_warehouse_id = :warehouse'])
                .' UNION ALL SELECT * FROM inventory_stock_transfer'.$condition(...[...$where, 'destination_warehouse_id = :warehouse'])
                .' ORDER BY number DESC LIMIT :limit)';
        }

        $rows = $this->connection->fetchAllAssociative(
            str_replace('FROM inventory_stock_transfer t', 'FROM '.$transfers.' t', self::SELECT),
            $parameters,
            $types,
        );
        // The join with the warehouses may give the page in any order: the page is ordered here, not sorted in the query.
        usort($rows, static fn (array $a, array $b): int => $b['number'] <=> $a['number']);

        return array_map(static function (array $row): array {
            \assert(\is_int($row['number']));

            return [$row['number'], self::summary($row)];
        }, $rows);
    }

    public function detail(string $id): ?StockTransferDetail
    {
        $row = $this->connection->fetchAssociative(self::SELECT.' WHERE t.id = :id', ['id' => $id]);
        if (false === $row) {
            return null;
        }
        \assert((null === $row['note'] || \is_string($row['note'])) && \is_int($row['version']));

        $lines = array_map(static function (array $line): StockTransferLineView {
            \assert(\is_string($line['variant_id']) && \is_string($line['product_id']) && \is_string($line['sku']));
            \assert(\is_string($line['product_name']) && \is_string($line['variant_label']) && \is_int($line['quantity']));

            return new StockTransferLineView($line['variant_id'], $line['product_id'], $line['sku'], $line['product_name'], $line['variant_label'], $line['quantity']);
        }, $this->connection->fetchAllAssociative(
            'SELECT variant_id, product_id, sku, product_name, variant_label, quantity FROM inventory_stock_transfer_line WHERE transfer_id = :id ORDER BY sku, variant_id',
            ['id' => $id],
        ));

        return new StockTransferDetail(
            self::summary($row),
            $row['note'],
            $row['version'],
            self::step($row, 'dispatched'),
            self::step($row, 'received'),
            self::step($row, 'cancelled'),
            $lines,
        );
    }

    public function inTransitOf(array $variantIds, ?WarehouseId $destinationWarehouseId): array
    {
        if ([] === $variantIds) {
            return [];
        }
        // By the index of the lines on the variant: the lines of a page of variants, then their transfers by key.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.variant_id, SUM(l.quantity)::int AS units FROM inventory_stock_transfer_line l
                JOIN inventory_stock_transfer t ON t.id = l.transfer_id
                WHERE l.variant_id = ANY(CAST(:ids AS uuid[])) AND t.status = :status'
                .(null === $destinationWarehouseId ? '' : ' AND t.destination_warehouse_id = :destination')
                .' GROUP BY l.variant_id',
            [
                'ids' => '{'.implode(',', array_map(static fn (VariantId $id): string => $id->toString(), $variantIds)).'}',
                'status' => TransferStatus::InTransit->value,
                ...(null === $destinationWarehouseId ? [] : ['destination' => $destinationWarehouseId->toString()]),
            ],
        );
        $units = [];
        foreach ($rows as $row) {
            \assert(\is_string($row['variant_id']) && \is_int($row['units']));
            $units[$row['variant_id']] = $row['units'];
        }

        return $units;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function summary(array $row): StockTransferSummary
    {
        \assert(\is_string($row['id']) && \is_int($row['number']) && \is_string($row['status']) && \is_int($row['line_count']) && \is_int($row['total_quantity']));
        \assert(\is_string($row['created_at']) && (null === $row['created_by'] || \is_string($row['created_by'])));
        \assert(\is_string($row['source_id']) && \is_string($row['source_code']) && \is_string($row['source_name']));
        \assert(\is_string($row['destination_id']) && \is_string($row['destination_code']) && \is_string($row['destination_name']));

        return new StockTransferSummary(
            $row['id'],
            StockTransfer::referenceOf($row['number']),
            $row['status'],
            new WarehouseRef($row['source_id'], $row['source_code'], $row['source_name']),
            new WarehouseRef($row['destination_id'], $row['destination_code'], $row['destination_name']),
            $row['line_count'],
            $row['total_quantity'],
            new \DateTimeImmutable($row['created_at']),
            $row['created_by'],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function step(array $row, string $column): ?StockTransferStepView
    {
        $at = $row[$column.'_at'];
        $by = $row[$column.'_by'];
        \assert((null === $at || \is_string($at)) && (null === $by || \is_string($by)));

        return null === $at ? null : new StockTransferStepView(new \DateTimeImmutable($at), $by);
    }
}

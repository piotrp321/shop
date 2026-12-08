<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine;

use App\Inventory\Application\Port\StockHistoryReader;
use App\Inventory\Application\Query\StockHistoryCursor;
use App\Inventory\Application\Query\StockHistoryItem;
use App\Inventory\Application\Query\WarehouseRef;
use App\Inventory\Domain\Stock\VariantId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Reads straight on the connection, one statement per page. The index (variant_id, occurred_at DESC, id) serves the
 * variant and the time order; the id is descending, so the later of two entries within one second comes first (the
 * ids are time-ordered, see DoctrineStockItemRepository), which the database finishes by sorting the few rows of
 * one second. The cursor is a row comparison of the same two columns in the same direction (EXPLAIN on PostgreSQL 18:
 * an index-only scan from the cursor position plus an incremental sort, no extra index needed). Nothing here
 * writes. The id of the actor is not even selected. The warehouse of an entry is one lookup by the primary key of the
 * small warehouse table for each row of the page.
 */
final readonly class DbalStockHistoryReader implements StockHistoryReader
{
    private const string COLUMNS = 'm.id, m.occurred_at, m.type, m.physical_delta, m.reserved_delta, m.physical_after, m.reserved_after, m.reason, m.note, m.reference, m.source, m.actor_name, m.warehouse_id, w.code AS warehouse_code, w.name AS warehouse_name';

    public function __construct(private Connection $connection)
    {
    }

    public function page(VariantId $variantId, ?StockHistoryCursor $after, int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The limit must be at least 1.');
        }

        $sql = 'SELECT '.self::COLUMNS.' FROM inventory_stock_movement m LEFT JOIN inventory_warehouse w ON w.id = m.warehouse_id WHERE m.variant_id = CAST(:variant AS uuid)';
        $parameters = ['variant' => $variantId->toString(), 'limit' => $limit];
        $types = ['limit' => ParameterType::INTEGER];
        if (null !== $after) {
            $sql .= ' AND (m.occurred_at, m.id) < (CAST(:after_time AS timestamptz), CAST(:after_id AS uuid))';
            $parameters['after_time'] = $after->occurredAt->format('Y-m-d H:i:s.uP');
            $parameters['after_id'] = $after->id;
        }
        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY m.occurred_at DESC, m.id DESC LIMIT :limit', $parameters, $types);

        return array_map($this->fromRow(...), $rows);
    }

    /**
     * @param array<string, mixed> $row the columns of self::COLUMNS
     */
    private function fromRow(array $row): StockHistoryItem
    {
        \assert(\is_string($row['id']) && \is_string($row['occurred_at']) && \is_string($row['type']) && \is_string($row['source']));
        \assert(\is_int($row['physical_delta']) && \is_int($row['reserved_delta']) && \is_int($row['physical_after']) && \is_int($row['reserved_after']));
        \assert(null === $row['reason'] || \is_string($row['reason']));
        \assert(null === $row['note'] || \is_string($row['note']));
        \assert(null === $row['reference'] || \is_string($row['reference']));
        \assert(null === $row['actor_name'] || \is_string($row['actor_name']));
        \assert(null === $row['warehouse_id'] || (\is_string($row['warehouse_id']) && \is_string($row['warehouse_code']) && \is_string($row['warehouse_name'])));

        return new StockHistoryItem(
            $row['id'],
            new \DateTimeImmutable($row['occurred_at']),
            $row['type'],
            $row['physical_delta'],
            $row['reserved_delta'],
            $row['physical_after'],
            $row['reserved_after'],
            $row['reason'],
            $row['note'],
            $row['reference'],
            $row['source'],
            $row['actor_name'],
            null === $row['warehouse_id'] ? null : new WarehouseRef($row['warehouse_id'], $row['warehouse_code'], $row['warehouse_name']),
        );
    }
}

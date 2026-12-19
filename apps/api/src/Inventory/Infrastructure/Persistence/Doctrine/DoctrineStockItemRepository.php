<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine;

use App\Inventory\Domain\Stock\ReceiptKey;
use App\Inventory\Domain\Stock\ReceiptKeyReused;
use App\Inventory\Domain\Stock\StockChangeOrigin;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockItemRepository;
use App\Inventory\Domain\Stock\StockMovement;
use App\Inventory\Domain\Stock\StockMovementType;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Infrastructure\Persistence\Doctrine\Record\StockMovementRecord;
use App\Shared\Domain\Event\DomainEventPublisher;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * Maps the StockItem aggregate to and from its row (see Record\StockItemRecord) and appends its movements (see
 * Record\StockMovementRecord), with plain statements on the connection of the entity manager, so they join the
 * transaction of command.bus. No identity map: a row is always read as stored, and a rolled-back write leaves no
 * managed record behind. The locking and the versioned write are explicit SQL. The StockLevelChanged of a save goes
 * to the outbox (the same connection) in the same transaction, so a rollback, also to the savepoint of a nested
 * dispatch, takes the event back with the change.
 */
final readonly class DoctrineStockItemRepository implements StockItemRepository
{
    private const string COLUMNS = 'variant_id, physical, reserved, version, updated_at';

    public function __construct(
        private Connection $connection,
        private DomainEventPublisher $events,
    ) {
    }

    /**
     * One statement. PostgreSQL sorts the rows by the primary key before it locks them (LockRows above the ordered
     * scan), so the locks are taken in ascending variant id whatever the order of $ids. Under READ COMMITTED a row
     * changed by the transaction that held its lock is returned as that transaction committed it, so the stock is
     * read anew once locked.
     */
    public function lockMany(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM inventory_stock_item WHERE variant_id = ANY(CAST(:ids AS uuid[])) ORDER BY variant_id FOR UPDATE',
            ['ids' => self::uuidArray($ids)],
        );

        return array_map($this->fromRow(...), $rows);
    }

    /**
     * lockMany(), then one read of the warehouse rows of the locked variants by the primary key, with the order of
     * the warehouses. The rows are changed only by a transaction holding the lock of their variant, so under READ
     * COMMITTED this read sees them as the previous holder of the lock left them; no lock of their own is needed.
     */
    public function lockManyWithWarehouses(array $ids): array
    {
        $locked = $this->lockMany($ids);
        if ([] === $locked) {
            return [];
        }

        $warehouses = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT s.variant_id, s.warehouse_id, s.physical FROM inventory_warehouse_stock s JOIN inventory_warehouse w ON w.id = s.warehouse_id
             WHERE s.variant_id = ANY(CAST(:ids AS uuid[])) ORDER BY s.variant_id, w.priority, w.code',
            ['ids' => self::uuidArray(array_map(static fn (StockItem $item): VariantId => $item->id(), $locked))],
        ) as $row) {
            \assert(\is_string($row['variant_id']) && \is_string($row['warehouse_id']) && \is_int($row['physical']));
            $warehouses[$row['variant_id']][] = new WarehouseStock(WarehouseId::fromString($row['warehouse_id']), $row['physical']);
        }

        return array_map(
            static fn (StockItem $item): StockItem => StockItem::reconstitute($item->id(), $item->physical(), $item->reserved(), $item->version(), $item->updatedAt(), $warehouses[$item->id()->toString()] ?? []),
            $locked,
        );
    }

    /**
     * INSERT … ON CONFLICT DO NOTHING of a row with zeros at version 0, then SELECT … FOR UPDATE. PostgreSQL makes an
     * insert of a key that another, uncommitted transaction inserted wait for it; once that one ends, the insert
     * either adds the row (the other rolled back) or skips it, and the lock reads the row as the other committed it.
     * The row inserted here is locked by this transaction anyway.
     */
    public function lockOrCreate(VariantId $id): StockItem
    {
        $this->connection->executeStatement(
            'INSERT INTO inventory_stock_item (variant_id, physical, reserved, version, updated_at) VALUES (:variant_id, 0, 0, 0, :now) ON CONFLICT (variant_id) DO NOTHING',
            ['variant_id' => $id->toString(), 'now' => new \DateTimeImmutable()],
            ['now' => Types::DATETIMETZ_IMMUTABLE],
        );

        return $this->lockManyWithWarehouses([$id])[0] ?? throw new \LogicException('A stock just created or found is not stored.');
    }

    /**
     * One lookup of the partial unique index of receipt keys.
     */
    public function findReceipt(ReceiptKey $key): ?StockMovement
    {
        $row = $this->connection->fetchAssociative(
            "SELECT variant_id, warehouse_id, physical_delta, reserved_delta, physical_after, reserved_after, note, reference, source, actor_id, actor_name, occurred_at FROM inventory_stock_movement WHERE type = 'receipt' AND reference = :reference",
            ['reference' => $key->toString()],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['variant_id']) && \is_string($row['source']) && \is_string($row['occurred_at']));
        \assert(\is_int($row['physical_delta']) && \is_int($row['reserved_delta']) && \is_int($row['physical_after']) && \is_int($row['reserved_after']));
        \assert((null === $row['note'] || \is_string($row['note'])) && \is_string($row['reference']));
        \assert((null === $row['actor_id'] || \is_string($row['actor_id'])) && (null === $row['actor_name'] || \is_string($row['actor_name'])));
        \assert(null === $row['warehouse_id'] || \is_string($row['warehouse_id']));

        return new StockMovement(
            VariantId::fromString($row['variant_id']),
            StockMovementType::Receipt,
            $row['physical_delta'],
            $row['reserved_delta'],
            $row['physical_after'],
            $row['reserved_after'],
            null,
            $row['note'],
            $row['reference'],
            match (StockChangeSource::from($row['source'])) {
                StockChangeSource::Staff => StockChangeOrigin::staff($row['actor_id'] ?? '', $row['actor_name'] ?? ''),
                StockChangeSource::Seed => StockChangeOrigin::seed(),
                StockChangeSource::System => StockChangeOrigin::system(),
            },
            new \DateTimeImmutable($row['occurred_at']),
            null === $row['warehouse_id'] ? null : WarehouseId::fromString($row['warehouse_id']),
        );
    }

    /**
     * One statement, `variant_id = ANY(:ids)`, without a lock.
     */
    public function findMany(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM inventory_stock_item WHERE variant_id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => self::uuidArray($ids)],
        );

        return array_map($this->fromRow(...), $rows);
    }

    /**
     * Every stock was read at version() − 1 (all its unsaved changes share one version step). Three statements
     * whatever the number of stocks: one UPDATE of the stock rows that compares the versions and must change exactly
     * one row per stock with movements, so a write that did not hold a row lock and lost a race (or a stock given
     * twice as two objects) cannot pass silently; one upsert of the changed warehouse rows; one INSERT of the
     * movements. The CHECK constraint of the table refuses a state breaking the invariant. The movements are inserted
     * by the same transaction, so there is no change without its movement and no movement without its change. The
     * partial unique index of receipt keys refuses a receipt with a key another transaction stored after this one
     * looked it up (two variants received with one key at the same time): the transaction fails as ReceiptKeyReused
     * and must be rolled back. The level changes of the save, if any, are published last, in the order of the
     * stocks, in the same transaction. The rows travel as one JSON parameter per statement, so the statements stay
     * the same whatever their number.
     */
    public function save(StockItem ...$items): void
    {
        $stocks = [];
        $warehouses = [];
        $movements = [];
        $events = [];
        foreach ($items as $item) {
            $released = $item->releaseMovements();
            $itemEvents = $item->releaseEvents();
            if ([] === $released) {
                continue;
            }
            $stocks[] = [
                'variant_id' => $item->id()->toString(),
                'physical' => $item->physical(),
                'reserved' => $item->reserved(),
                'version' => $item->version(),
                'updated_at' => $this->timestamp($item->updatedAt()),
            ];
            foreach ($item->releaseWarehouseChanges() as $warehouse) {
                $warehouses[] = ['variant_id' => $item->id()->toString(), 'warehouse_id' => $warehouse->warehouseId->toString(), 'physical' => $warehouse->physical];
            }
            foreach ($released as $movement) {
                $movements[] = $this->movementRow($movement);
            }
            array_push($events, ...$itemEvents);
        }
        if ([] === $stocks) {
            return;
        }

        $updated = $this->connection->executeStatement(
            'UPDATE inventory_stock_item s SET physical = u.physical, reserved = u.reserved, version = u.version, updated_at = u.updated_at
             FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS u(variant_id uuid, physical int, reserved int, version int, updated_at timestamptz)
             WHERE s.variant_id = u.variant_id AND s.version = u.version - 1',
            ['rows' => self::json($stocks)],
        );
        if (\count($stocks) !== $updated) {
            throw new \LogicException('The stock is not stored at the version it was read with: it was changed without holding its lock.');
        }

        if ([] !== $warehouses) {
            $this->connection->executeStatement(
                'INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical)
                 SELECT variant_id, warehouse_id, physical FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS w(variant_id uuid, warehouse_id uuid, physical int)
                 ON CONFLICT (variant_id, warehouse_id) DO UPDATE SET physical = excluded.physical',
                ['rows' => self::json($warehouses)],
            );
        }
        $this->append($movements);
        if ([] !== $events) {
            $this->events->publish(...$events);
        }
    }

    /**
     * @param list<array<string, int|string|null>> $movements
     *
     * @throws ReceiptKeyReused
     */
    private function append(array $movements): void
    {
        try {
            $this->connection->executeStatement(
                'INSERT INTO inventory_stock_movement (id, variant_id, warehouse_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reason, note, reference, source, actor_id, actor_name, occurred_at)
                 SELECT id, variant_id, warehouse_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reason, note, reference, source, actor_id, actor_name, occurred_at
                 FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS m(id uuid, variant_id uuid, warehouse_id uuid, type varchar, physical_delta int, reserved_delta int, physical_after int, reserved_after int, reason varchar, note varchar, reference varchar, source varchar, actor_id varchar, actor_name varchar, occurred_at timestamptz)',
                ['rows' => self::json($movements)],
            );
        } catch (UniqueConstraintViolationException $violation) {
            if (str_contains($violation->getMessage(), StockMovementRecord::RECEIPT_REFERENCE_INDEX)) {
                throw new ReceiptKeyReused($violation);
            }

            throw $violation;
        }
    }

    /**
     * @return array<string, int|string|null>
     */
    private function movementRow(StockMovement $movement): array
    {
        return [
            // Time-ordered, so the movements of one second keep their order in the history.
            'id' => Uuid::v7()->toRfc4122(),
            'variant_id' => $movement->variantId()->toString(),
            'warehouse_id' => $movement->warehouseId()?->toString(),
            'type' => $movement->type()->value,
            'physical_delta' => $movement->physicalDelta(),
            'reserved_delta' => $movement->reservedDelta(),
            'physical_after' => $movement->physicalAfter(),
            'reserved_after' => $movement->reservedAfter(),
            'reason' => $movement->reason(),
            'note' => $movement->note(),
            'reference' => $movement->reference(),
            'source' => $movement->origin()->source()->value,
            'actor_id' => $movement->origin()->actorId(),
            'actor_name' => $movement->origin()->actorName(),
            'occurred_at' => $this->timestamp($movement->occurredAt()),
        ];
    }

    /**
     * A moment as Doctrine's DATETIMETZ type writes it (whole seconds with the offset), so a stock saved in bulk is
     * stored to the second like one written through the type.
     */
    private function timestamp(\DateTimeImmutable $moment): string
    {
        return $moment->format($this->connection->getDatabasePlatform()->getDateTimeTzFormatString());
    }

    /**
     * @param list<array<string, int|string|null>> $rows
     */
    private static function json(array $rows): string
    {
        return json_encode($rows, \JSON_THROW_ON_ERROR);
    }

    /**
     * A PostgreSQL array literal of validated UUIDs (hex digits and dashes only), bound as one parameter.
     *
     * @param list<VariantId> $ids
     */
    private static function uuidArray(array $ids): string
    {
        return '{'.implode(',', array_map(static fn (VariantId $id): string => $id->toString(), $ids)).'}';
    }

    /**
     * @param array<string, mixed> $row the columns of self::COLUMNS
     */
    private function fromRow(array $row): StockItem
    {
        \assert(\is_string($row['variant_id']) && \is_string($row['updated_at']));
        \assert(\is_int($row['physical']) && \is_int($row['reserved']) && \is_int($row['version']));

        return StockItem::reconstitute(
            VariantId::fromString($row['variant_id']),
            $row['physical'],
            $row['reserved'],
            $row['version'],
            new \DateTimeImmutable($row['updated_at']),
        );
    }
}

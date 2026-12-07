<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Backfill;

use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockLevelChanged;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Shared\Domain\Event\DomainEventPublisher;
use App\Shared\Infrastructure\Backfill\BackfillStep;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Uid\Uuid;

/**
 * Levels the warehouses with the sums after the migration to many warehouses (docs/features/warehouses/spec.md, G3).
 * The copy into the main warehouse ran on a snapshot while the previous version kept writing the sums, so a variant
 * it changed meanwhile has a sum other than its warehouses, and the guard of StockItem refuses its receipts,
 * corrections and commits until this step runs (after the rollout, when nothing writes the sums alone any more).
 *
 * One scan without a lock finds the variants (a stock without any warehouse row too), then batches of them, each in
 * its own transaction: the stocks locked like every stock change (FOR UPDATE, ascending variant id), the difference
 * computed again under the lock, and the main warehouse set to physical − Σ other warehouses. When the other
 * warehouses hold more than the sum, the main one gets 0 and the sum is raised to the warehouses, with a correction
 * `migration_reconcile` in the history and the level change for the store; those variants are reported to be
 * counted. A variant never stays inconsistent, and a second run finds nothing.
 *
 * Writes with plain statements, not through StockItem: the aggregate cannot be read with warehouses that disagree
 * with its sum, which is exactly what is repaired here.
 */
#[AsTaggedItem(priority: 290)]
final readonly class ReconcileWarehouseStockStep implements BackfillStep
{
    private const int BATCH = 500;

    public function __construct(
        private Connection $connection,
        private DomainEventPublisher $events,
    ) {
    }

    public function name(): string
    {
        return 'inventory:warehouse-stock:reconcile';
    }

    public function run(\Closure $report): void
    {
        /** @var list<string> $drifted */
        $drifted = $this->connection->fetchFirstColumn(
            'SELECT i.variant_id FROM inventory_stock_item i
             LEFT JOIN (SELECT variant_id, sum(physical) AS physical FROM inventory_warehouse_stock GROUP BY variant_id) w ON w.variant_id = i.variant_id
             WHERE i.physical <> coalesce(w.physical, 0) ORDER BY i.variant_id',
        );

        $levelled = 0;
        $raised = [];
        foreach (array_chunk($drifted, self::BATCH) as $batch) {
            [$batchLevelled, $batchRaised] = $this->connection->transactional(fn (): array => $this->level($batch));
            $levelled += $batchLevelled;
            array_push($raised, ...$batchRaised);
        }

        $report(\sprintf('levelled: %d, raised to the warehouses: %d', $levelled, \count($raised)));
        foreach ($raised as $variantId) {
            $report('count the stock of: '.$variantId);
        }
    }

    /**
     * @param list<string> $variantIds
     *
     * @return array{int, list<string>} the number of variants levelled and those whose sum was raised
     */
    private function level(array $variantIds): array
    {
        $ids = '{'.implode(',', $variantIds).'}';
        $stocks = $this->connection->fetchAllAssociative(
            'SELECT variant_id, physical, reserved, version FROM inventory_stock_item WHERE variant_id = ANY(CAST(:ids AS uuid[])) ORDER BY variant_id FOR UPDATE',
            ['ids' => $ids],
        );
        $others = [];
        $main = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT variant_id, warehouse_id, physical FROM inventory_warehouse_stock WHERE variant_id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => $ids],
        ) as $row) {
            \assert(\is_string($row['variant_id']) && \is_int($row['physical']));
            if (Warehouse::MAIN_ID === $row['warehouse_id']) {
                $main[$row['variant_id']] = $row['physical'];
            } else {
                $others[$row['variant_id']] = ($others[$row['variant_id']] ?? 0) + $row['physical'];
            }
        }

        $levelled = 0;
        $raised = [];
        foreach ($stocks as $stock) {
            \assert(\is_string($stock['variant_id']) && \is_int($stock['physical']) && \is_int($stock['reserved']) && \is_int($stock['version']));
            $variantId = $stock['variant_id'];
            $inOthers = $others[$variantId] ?? 0;
            $inMain = $main[$variantId] ?? 0;
            if ($inOthers + $inMain === $stock['physical']) {
                continue;
            }
            ++$levelled;
            $this->setMain($variantId, max(0, $stock['physical'] - $inOthers));
            if ($inOthers > $stock['physical']) {
                $this->raise($variantId, $stock['physical'], $inOthers, $stock['reserved'], $stock['version']);
                $raised[] = $variantId;
            }
        }

        return [$levelled, $raised];
    }

    private function setMain(string $variantId, int $physical): void
    {
        $this->connection->executeStatement(
            'INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) VALUES (:variant_id, :warehouse_id, :physical)
             ON CONFLICT (variant_id, warehouse_id) DO UPDATE SET physical = excluded.physical',
            ['variant_id' => $variantId, 'warehouse_id' => Warehouse::MAIN_ID, 'physical' => $physical],
        );
    }

    /**
     * The sum becomes the units of the warehouses, recorded as a correction like any change of the sum.
     */
    private function raise(string $variantId, int $before, int $after, int $reserved, int $version): void
    {
        $now = new \DateTimeImmutable();
        $this->connection->executeStatement(
            'UPDATE inventory_stock_item SET physical = :physical, version = :version, updated_at = :now WHERE variant_id = :variant_id',
            ['physical' => $after, 'version' => $version + 1, 'now' => $now, 'variant_id' => $variantId],
            ['now' => Types::DATETIMETZ_IMMUTABLE],
        );
        $this->connection->executeStatement(
            "INSERT INTO inventory_stock_movement (id, variant_id, warehouse_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reason, source, occurred_at)
             VALUES (:id, :variant_id, :warehouse_id, 'correction', :delta, 0, :physical, :reserved, 'migration_reconcile', 'system', :now)",
            ['id' => Uuid::v7()->toRfc4122(), 'variant_id' => $variantId, 'warehouse_id' => Warehouse::MAIN_ID, 'delta' => $after - $before, 'physical' => $after, 'reserved' => $reserved, 'now' => $now],
            ['now' => Types::DATETIMETZ_IMMUTABLE],
        );

        $levelBefore = AvailabilityLevel::of($before - $reserved);
        $level = AvailabilityLevel::of($after - $reserved);
        if ($level !== $levelBefore) {
            $this->events->publish(new StockLevelChanged($variantId, $level, StockChangeSource::System, $now, $levelBefore));
        }
    }
}

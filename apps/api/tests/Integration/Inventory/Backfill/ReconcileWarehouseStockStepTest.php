<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Backfill;

use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockLevelChanged;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Infrastructure\Backfill\ReconcileWarehouseStockStep;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\InMemory\RecordingDomainEventPublisher;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The levelling of the warehouses after the migration (docs/features/warehouses/spec.md, G3): a stock the previous
 * version changed while the copy ran has a sum other than its warehouses. shop_test, rolled back after each test.
 */
final class ReconcileWarehouseStockStepTest extends KernelTestCase
{
    private Connection $connection;
    private RecordingDomainEventPublisher $events;
    private ReconcileWarehouseStockStep $step;
    private string $other;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->events = new RecordingDomainEventPublisher();
        $this->step = new ReconcileWarehouseStockStep($connection, $this->events);
        $this->other = (string) Uuid::v7();
        $connection->executeStatement("INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, 'T-WAW', 'Warszawa', 2, 1)", [$this->other]);
    }

    public function testThePositiveDifferenceGoesToTheMainWarehouse(): void
    {
        $id = StockFixture::stock($this->connection, 12, 2, 4, warehouses: [Warehouse::MAIN_ID => 3, $this->other => 4]);

        $this->reconcile();

        self::assertSame([[Warehouse::MAIN_ID, 8], [$this->other, 4]], $this->warehouses($id));
        self::assertSame([12, 2, 4], $this->sums($id), 'the sums and the version stay');
        self::assertSame(0, $this->reconcileMovements($id));
        self::assertSame([], $this->events->published);
    }

    public function testAStockWithoutAnyWarehouseRowGetsTheMainOne(): void
    {
        $id = StockFixture::stock($this->connection, 6, warehouses: []);

        $this->reconcile();

        self::assertSame([[Warehouse::MAIN_ID, 6]], $this->warehouses($id));
    }

    public function testASmallerSumTakesTheMainWarehouseDown(): void
    {
        $id = StockFixture::stock($this->connection, 5, warehouses: [Warehouse::MAIN_ID => 7, $this->other => 1]);

        $this->reconcile();

        self::assertSame([[Warehouse::MAIN_ID, 4], [$this->other, 1]], $this->warehouses($id));
    }

    public function testOtherWarehousesHoldingMoreThanTheSumRaiseTheSumWithACorrection(): void
    {
        $id = StockFixture::stock($this->connection, 5, 1, 3, warehouses: [Warehouse::MAIN_ID => 1, $this->other => 7]);

        $lines = $this->reconcile();

        self::assertSame([[Warehouse::MAIN_ID, 0], [$this->other, 7]], $this->warehouses($id));
        self::assertSame([7, 1, 4], $this->sums($id));
        self::assertSame(
            [['type' => 'correction', 'warehouse_id' => Warehouse::MAIN_ID, 'physical_delta' => 2, 'reserved_delta' => 0, 'physical_after' => 7, 'reserved_after' => 1, 'reason' => 'migration_reconcile', 'source' => 'system']],
            $this->connection->fetchAllAssociative("SELECT type, warehouse_id, physical_delta, reserved_delta, physical_after, reserved_after, reason, source FROM inventory_stock_movement WHERE variant_id = ? AND type = 'correction'", [$id]),
        );
        self::assertCount(1, $this->events->published);
        $event = $this->events->published[0];
        self::assertInstanceOf(StockLevelChanged::class, $event);
        self::assertSame([$id, AvailabilityLevel::InStock, AvailabilityLevel::LowStock, StockChangeSource::System], [$event->variantId, $event->level, $event->previousLevel, $event->source]);
        self::assertContains('count the stock of: '.$id, $lines);
    }

    public function testASecondRunChangesNothing(): void
    {
        $id = StockFixture::stock($this->connection, 5, warehouses: [Warehouse::MAIN_ID => 1, $this->other => 7]);
        $this->reconcile();
        $movements = $this->connection->fetchOne('SELECT count(*) FROM inventory_stock_movement WHERE variant_id = ?', [$id]);

        $lines = $this->reconcile();

        self::assertSame(['levelled: 0, raised to the warehouses: 0'], $lines);
        self::assertSame($movements, $this->connection->fetchOne('SELECT count(*) FROM inventory_stock_movement WHERE variant_id = ?', [$id]));
        self::assertSame('inventory:warehouse-stock:reconcile', $this->step->name());
    }

    public function testAConsistentStockAndAnEmptyOneAreLeftAlone(): void
    {
        $consistent = StockFixture::stock($this->connection, 4, warehouses: [Warehouse::MAIN_ID => 1, $this->other => 3]);
        $empty = StockFixture::stock($this->connection, 0);

        $this->reconcile();

        self::assertSame([[Warehouse::MAIN_ID, 1], [$this->other, 3]], $this->warehouses($consistent));
        self::assertSame([], $this->warehouses($empty));
    }

    /**
     * @return list<string>
     */
    private function reconcile(): array
    {
        $lines = [];
        $this->step->run(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        return $lines;
    }

    /**
     * @return list<list<mixed>> the warehouse id and the units, by priority and code
     */
    private function warehouses(string $variantId): array
    {
        return array_map(
            static fn (array $row): array => [$row['warehouse_id'], $row['physical']],
            $this->connection->fetchAllAssociative('SELECT s.warehouse_id, s.physical FROM inventory_warehouse_stock s JOIN inventory_warehouse w ON w.id = s.warehouse_id WHERE s.variant_id = ? ORDER BY w.priority, w.code', [$variantId]),
        );
    }

    /**
     * @return list<mixed> physical, reserved and version
     */
    private function sums(string $variantId): array
    {
        $row = $this->connection->fetchAssociative('SELECT physical, reserved, version FROM inventory_stock_item WHERE variant_id = ?', [$variantId]);
        self::assertIsArray($row);

        return [$row['physical'], $row['reserved'], $row['version']];
    }

    private function reconcileMovements(string $variantId): mixed
    {
        return $this->connection->fetchOne("SELECT count(*) FROM inventory_stock_movement WHERE variant_id = ? AND reason = 'migration_reconcile'", [$variantId]);
    }
}

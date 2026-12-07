<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Persistence;

use App\Inventory\Domain\Reservation\ReservationKey;
use App\Inventory\Domain\Stock\CorrectionReason;
use App\Inventory\Domain\Stock\StockChangeOrigin;
use App\Inventory\Domain\Stock\StockInvariantViolation;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Infrastructure\Persistence\Doctrine\DoctrineStockItemRepository;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\InMemory\RecordingDomainEventPublisher;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The units of a variant in its warehouses on PostgreSQL (docs/features/warehouses/spec.md, S1–S4): read with the
 * lock of the sums in the order shipments take them, refused when they disagree with the sum, written with the sums.
 * shop_test, rolled back after each test.
 */
final class DoctrineStockItemRepositoryWarehousesTest extends KernelTestCase
{
    private Connection $connection;
    private DoctrineStockItemRepository $repository;
    private string $second;
    private string $third;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->repository = new DoctrineStockItemRepository($connection, new RecordingDomainEventPublisher());
        // Priority 2 for both: the code breaks the tie, B before C.
        $this->third = $this->warehouse('T-C', 2);
        $this->second = $this->warehouse('T-B', 2);
    }

    public function testTheWarehousesAreReadInTheOrderOfTheirPriorityAndCode(): void
    {
        $id = StockFixture::stock($this->connection, 6, warehouses: [$this->third => 3, Warehouse::MAIN_ID => 1, $this->second => 2]);

        $item = $this->connection->transactional(fn (): StockItem => $this->repository->lockManyWithWarehouses([VariantId::fromString($id)])[0]);

        self::assertEquals(
            [new WarehouseStock(WarehouseId::fromString(Warehouse::MAIN_ID), 1), new WarehouseStock(WarehouseId::fromString($this->second), 2), new WarehouseStock(WarehouseId::fromString($this->third), 3)],
            $item->warehouses(),
        );
    }

    public function testAStockWhoseWarehousesDisagreeWithItsSumIsRefused(): void
    {
        $id = StockFixture::stock($this->connection, 6, warehouses: [Warehouse::MAIN_ID => 5]);

        $this->expectException(StockInvariantViolation::class);

        $this->connection->transactional(fn (): array => $this->repository->lockManyWithWarehouses([VariantId::fromString($id)]));
    }

    public function testTheSumsAloneDoNotReadTheWarehouses(): void
    {
        $id = StockFixture::stock($this->connection, 6, warehouses: [Warehouse::MAIN_ID => 5]);

        $item = $this->connection->transactional(fn (): StockItem => $this->repository->lockMany([VariantId::fromString($id)])[0]);

        self::assertSame(6, $item->physical());
    }

    public function testACommitAndACorrectionWriteTheWarehousesTheyChangedAndTheirMovements(): void
    {
        $id = StockFixture::stock($this->connection, 5, 3, warehouses: [Warehouse::MAIN_ID => 2, $this->second => 3]);

        $this->connection->transactional(function () use ($id): void {
            $item = $this->repository->lockManyWithWarehouses([VariantId::fromString($id)])[0];
            $item->commit(3, ReservationKey::fromString('order-1'), [new WarehouseStock(WarehouseId::fromString(Warehouse::MAIN_ID), 2), new WarehouseStock(WarehouseId::fromString($this->second), 1)]);
            $item->correct(WarehouseId::fromString($this->third), 4, CorrectionReason::InventoryCount, StockNote::none(), StockChangeOrigin::staff('sub-1', 'Wanda Magazyn'));
            $this->repository->save($item);
        });

        self::assertSame(
            [[Warehouse::MAIN_ID, 0], [$this->second, 2], [$this->third, 4]],
            array_map(static fn (array $row): array => [$row['warehouse_id'], $row['physical']], $this->connection->fetchAllAssociative(
                'SELECT s.warehouse_id, s.physical FROM inventory_warehouse_stock s JOIN inventory_warehouse w ON w.id = s.warehouse_id WHERE s.variant_id = ? ORDER BY w.priority, w.code',
                [$id],
            )),
        );
        self::assertSame(
            [['commit', Warehouse::MAIN_ID, -2], ['commit', $this->second, -1], ['correction', $this->third, 4]],
            array_map(static fn (array $row): array => [$row['type'], $row['warehouse_id'], $row['physical_delta']], $this->connection->fetchAllAssociative(
                "SELECT type, warehouse_id, physical_delta FROM inventory_stock_movement WHERE variant_id = ? AND type <> 'receipt' ORDER BY id",
                [$id],
            )),
        );
        self::assertSame(6, $this->connection->fetchOne('SELECT physical FROM inventory_stock_item WHERE variant_id = ?', [$id]));
    }

    public function testTheDatabaseRefusesNegativeUnitsInAWarehouse(): void
    {
        $id = StockFixture::stock($this->connection, 1);

        $this->expectExceptionMessageMatches('/inventory_warehouse_stock_physical_check/');

        $this->connection->executeStatement('UPDATE inventory_warehouse_stock SET physical = -1 WHERE variant_id = ?', [$id]);
    }

    private function warehouse(string $code, int $priority): string
    {
        $id = (string) Uuid::v7();
        $this->connection->executeStatement(
            'INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, ?, 1)',
            [$id, $code, 'Magazyn '.$code, $priority],
        );

        return $id;
    }
}

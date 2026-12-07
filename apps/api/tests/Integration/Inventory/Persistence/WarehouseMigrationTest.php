<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Persistence;

use App\Inventory\Domain\Warehouse\Warehouse;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The migrations of the warehouses (docs/features/warehouses/spec.md, G1–G2) on stocks stored before them, in the
 * transaction DAMA rolls back after each test: the schema with the main warehouse first, the copy into it second.
 * Nothing is committed.
 */
final class WarehouseMigrationTest extends KernelTestCase
{
    private const string ADD = __DIR__.'/../../../../migrations/Version20261206150000AddWarehouses.php';
    private const string COPY = __DIR__.'/../../../../migrations/Version20261206150100CopyStockToMainWarehouse.php';

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
    }

    public function testEveryStockWithUnitsGoesIntoTheMainWarehouseAndAnEmptyOneGetsNoRow(): void
    {
        $this->runMigration(self::COPY, 'down');
        $this->runMigration(self::ADD, 'down');
        self::assertFalse($this->connection->fetchOne("SELECT to_regclass('inventory_warehouse_stock') IS NOT NULL"));
        $stocked = $this->stockBefore(7, 2);
        $empty = $this->stockBefore(0, 0);
        $movements = $this->connection->fetchOne('SELECT count(*) FROM inventory_stock_movement WHERE variant_id IN (?, ?)', [$stocked, $empty]);

        $this->runMigration(self::ADD, 'up');
        $this->runMigration(self::COPY, 'up');

        self::assertSame(
            [['id' => Warehouse::MAIN_ID, 'code' => 'GLOWNY', 'name' => 'Magazyn główny', 'priority' => 1]],
            $this->connection->fetchAllAssociative('SELECT id, code, name, priority FROM inventory_warehouse'),
        );
        self::assertSame(
            [[$stocked, Warehouse::MAIN_ID, 7]],
            $this->connection->fetchAllNumeric('SELECT variant_id, warehouse_id, physical FROM inventory_warehouse_stock WHERE variant_id IN (?, ?)', [$stocked, $empty]),
        );
        self::assertSame(
            [$movements, 0],
            [
                $this->connection->fetchOne('SELECT count(*) FROM inventory_stock_movement WHERE variant_id IN (?, ?)', [$stocked, $empty]),
                $this->connection->fetchOne('SELECT count(*) FROM inventory_stock_movement WHERE variant_id IN (?, ?) AND warehouse_id IS NOT NULL', [$stocked, $empty]),
            ],
            'the movements stay as they were, with no warehouse',
        );
    }

    public function testTheCopyRunAgainChangesNothing(): void
    {
        $this->runMigration(self::COPY, 'down');
        $stocked = $this->stockBefore(5, 0);
        $this->runMigration(self::COPY, 'up');
        $this->connection->executeStatement('UPDATE inventory_warehouse_stock SET physical = 3 WHERE variant_id = ?', [$stocked]);

        $this->runMigration(self::COPY, 'up');

        self::assertSame(3, $this->connection->fetchOne('SELECT physical FROM inventory_warehouse_stock WHERE variant_id = ?', [$stocked]));
    }

    /**
     * A stock record as the version before the warehouses stored it: the sums and a receipt without a warehouse.
     */
    private function stockBefore(int $physical, int $reserved): string
    {
        $variantId = (string) Uuid::v7();
        $this->connection->executeStatement(
            'INSERT INTO inventory_stock_item (variant_id, physical, reserved, version, updated_at) VALUES (?, ?, ?, 1, now())',
            [$variantId, $physical, $reserved],
        );
        $this->connection->executeStatement(
            "INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reference, source, occurred_at) VALUES (?, ?, 'receipt', ?, 0, ?, 0, ?, 'seed', now())",
            [(string) Uuid::v7(), $variantId, $physical, $physical, 'migration:'.Uuid::v7()->toRfc4122()],
        );

        return $variantId;
    }

    private function runMigration(string $file, string $direction): void
    {
        require_once $file;
        $class = 'DoctrineMigrations\\'.basename($file, '.php');
        self::assertTrue(class_exists($class), $class);
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}

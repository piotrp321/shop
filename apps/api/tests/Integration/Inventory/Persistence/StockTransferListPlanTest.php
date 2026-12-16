<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Persistence;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Infrastructure\Persistence\Doctrine\DbalStockTransferReader;
use App\Tests\Support\PlannerStatistics;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The first page of the list of the transfers on 100 000 transfers between three warehouses, with the plan as the
 * planner chooses it on its own statistics (after ANALYZE): every filter reads an index in the order of the number, so
 * the plan has no Sort node and the table is not scanned whole.
 *
 * The transfers are in a temporary table that takes the place of inventory_stock_transfer for the connection of the test
 * (a copy of its definition with its indexes), so the table of the test database keeps no garbage of the rollback.
 */
final class StockTransferListPlanTest extends KernelTestCase
{
    private const int TRANSFERS = 100_000;

    private Connection $connection;
    private RecordingConnection $recording;
    private DbalStockTransferReader $reader;
    /** @var list<string> */
    private array $warehouses;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->warehouses = [Warehouse::MAIN_ID];
        foreach (['T-WAW', 'T-GDA'] as $priority => $code) {
            $id = Uuid::v7()->toRfc4122();
            $this->connection->executeStatement('INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, ?, 1)', [$id, $code, 'Magazyn '.$code, $priority + 2]);
            $this->warehouses[] = $id;
        }
        $this->connection->executeStatement('CREATE TEMP TABLE inventory_stock_transfer (LIKE public.inventory_stock_transfer INCLUDING ALL)');
        // Each transfer goes from warehouse n % 3 to (n + 1 + n / 3 % 2) % 3, with the statuses in turn.
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO inventory_stock_transfer (id, number, idempotency_key, source_warehouse_id, destination_warehouse_id, status, note, line_count, total_quantity, version, created_at)
                OVERRIDING SYSTEM VALUE
                SELECT gen_random_uuid(), n, 'plan-'||n, (CAST(:warehouses AS uuid[]))[1 + n % 3], (CAST(:warehouses AS uuid[]))[1 + (n + 1 + n / 3 % 2) % 3],
                       (ARRAY['created', 'in_transit', 'received', 'cancelled'])[1 + n % 4], NULL, 1, 1, 1, timestamptz '2026-01-01 00:00:00+00' + n * interval '1 minute'
                FROM generate_series(1, :transfers) AS n
                SQL,
            ['warehouses' => '{'.implode(',', $this->warehouses).'}', 'transfers' => self::TRANSFERS],
        );
        PlannerStatistics::analyze($this->connection, 'inventory_stock_transfer');
        $this->recording = RecordingConnection::like($this->connection);
        $this->reader = new DbalStockTransferReader($this->recording);
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE pg_temp.inventory_stock_transfer');
        parent::tearDown();
    }

    public function testEveryFilterReadsTheFirstPageInTheOrderOfAnIndexWithoutSortingTheTransfers(): void
    {
        $warehouse = $this->warehouses[1];
        $filters = [
            'all' => [null, null, null],
            'a status' => ['in_transit', null, null],
            'a warehouse' => [null, $warehouse, null],
            'a status and a warehouse' => ['received', $warehouse, null],
            'a warehouse after a cursor' => [null, $warehouse, 50_000],
        ];

        foreach ($filters as $label => [$status, $warehouseId, $after]) {
            $page = $this->reader->page($status, $warehouseId, $after, 26);
            $plan = $this->recording->planOfTheLastQuery($this->connection, false);

            self::assertCount(26, $page, $label);
            self::assertSame($this->expected($status, $warehouseId, $after), array_column($page, 0), $label);
            self::assertDoesNotMatchRegularExpression('/(?<![a-z ])Sort\b/', $plan, $label."\n".$plan);
            self::assertDoesNotMatchRegularExpression('/Seq Scan on inventory_stock_transfer/', $plan, $label."\n".$plan);
        }
    }

    /**
     * @return list<int> the numbers of the first page by a plain query
     */
    private function expected(?string $status, ?string $warehouseId, ?int $after): array
    {
        $numbers = $this->connection->fetchFirstColumn(
            'SELECT number FROM inventory_stock_transfer
             WHERE (CAST(:status AS text) IS NULL OR status = :status)
               AND (CAST(:warehouse AS uuid) IS NULL OR :warehouse IN (source_warehouse_id, destination_warehouse_id))
               AND (CAST(:after AS bigint) IS NULL OR number < :after)
             ORDER BY number DESC LIMIT 26',
            ['status' => $status, 'warehouse' => $warehouseId, 'after' => $after],
        );

        return array_map(static fn (mixed $number): int => \is_int($number) ? $number : throw new \LogicException('Not a number.'), $numbers);
    }
}

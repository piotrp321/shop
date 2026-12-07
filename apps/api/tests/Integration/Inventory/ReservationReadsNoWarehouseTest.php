<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory;

use App\Inventory\Application\Command\CommitReservation;
use App\Inventory\Application\Command\ReleaseReservation;
use App\Inventory\Application\Command\ReservationTransitionHandler;
use App\Inventory\Application\Command\ReserveStock;
use App\Inventory\Application\Command\ReserveStockHandler;
use App\Inventory\Application\Command\ReserveStockLine;
use App\Inventory\Infrastructure\Persistence\Doctrine\DoctrineReservationRepository;
use App\Inventory\Infrastructure\Persistence\Doctrine\DoctrineStockItemRepository;
use App\Tests\Support\InMemory\RecordingDomainEventPublisher;
use App\Tests\Support\PickedFromMain;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A reservation and a release change no shelf, so they send no statement to the warehouse tables
 * (docs/features/warehouses/spec.md, S8): the hot path of placing and expiring orders keeps its queries. A commit
 * does read and write them. The handlers on a recording connection to shop_test, rolled back after each test.
 */
final class ReservationReadsNoWarehouseTest extends KernelTestCase
{
    private RecordingConnection $connection;
    private ReserveStockHandler $reserve;
    private ReservationTransitionHandler $transitions;

    protected function setUp(): void
    {
        $database = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $database);
        $this->connection = RecordingConnection::like($database);
        $reservations = new DoctrineReservationRepository($this->connection);
        $stock = new DoctrineStockItemRepository($this->connection, new RecordingDomainEventPublisher());
        $this->reserve = new ReserveStockHandler($reservations, $stock);
        $this->transitions = new ReservationTransitionHandler($reservations, $stock);
    }

    public function testAReservationAndItsReleaseTouchNoWarehouse(): void
    {
        $a = StockFixture::stock($this->connection, 10);
        $b = StockFixture::stock($this->connection, 4);
        $this->forget();

        $this->connection->transactional(fn () => ($this->reserve)(new ReserveStock('order-1', [new ReserveStockLine($a, 2), new ReserveStockLine($b, 1)])));
        $this->connection->transactional(fn () => $this->transitions->release(new ReleaseReservation('order-1')));

        self::assertNotSame([], $this->sql());
        self::assertSame([], array_values(array_filter($this->sql(), static fn (string $sql): bool => str_contains($sql, 'inventory_warehouse'))));
    }

    public function testACommitReadsAndWritesTheWarehouses(): void
    {
        $a = StockFixture::stock($this->connection, 10);
        $this->connection->transactional(fn () => ($this->reserve)(new ReserveStock('order-1', [new ReserveStockLine($a, 2)])));
        $this->forget();

        $this->connection->transactional(fn () => $this->transitions->commit(new CommitReservation('order-1', PickedFromMain::units([$a => 2]))));

        self::assertCount(2, array_filter($this->sql(), static fn (string $sql): bool => str_contains($sql, 'inventory_warehouse_stock')), 'one read, one write of the main warehouse');
    }

    private function forget(): void
    {
        $this->connection->queries = [];
        $this->connection->statements = [];
    }

    /**
     * @return list<string>
     */
    private function sql(): array
    {
        return [...array_map(static fn (array $query): string => $query[0], $this->connection->queries), ...$this->connection->statements];
    }
}

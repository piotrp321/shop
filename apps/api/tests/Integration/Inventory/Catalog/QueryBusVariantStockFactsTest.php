<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Catalog;

use App\Inventory\Application\Query\InvalidStockLevelsQuery;
use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Transfer\StockTransfer;
use App\Inventory\Domain\Transfer\StockTransferRepository;
use App\Inventory\Domain\Transfer\TransferLine;
use App\Inventory\Domain\Transfer\TransferStep;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Infrastructure\Catalog\QueryBusVariantStockFacts;
use App\Tests\Integration\Inventory\StockFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Catalog's facts of stock (port VariantStockFacts) through Inventory's GetStockLevels on the real query bus and
 * shop_test, rolled back after each test.
 */
final class QueryBusVariantStockFactsTest extends KernelTestCase
{
    private Connection $connection;
    private QueryBusVariantStockFacts $facts;
    private StockTransferRepository $transfers;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $queryBus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $queryBus);
        $transfers = self::getContainer()->get(StockTransferRepository::class);
        self::assertInstanceOf(StockTransferRepository::class, $transfers);
        $this->transfers = $transfers;
        $this->facts = new QueryBusVariantStockFacts($queryBus, $transfers);
    }

    public function testVariantsWithPhysicalOrReservedStockAreInUseAndVariantsWithoutStockOrARecordAreNot(): void
    {
        $physical = StockFixture::stock($this->connection, 5);
        $reserved = StockFixture::stock($this->connection, 2, reserved: 2);
        $empty = StockFixture::stock($this->connection, 0);
        $withoutRecord = (string) Uuid::v7();

        $inUse = $this->facts->inUse([$withoutRecord, $empty, $reserved, $physical]);

        self::assertSame([$reserved, $physical], $inUse);
    }

    /**
     * docs/features/stock-transfers/spec.md, T6: units on the way keep the variant, also when no warehouse holds it.
     */
    public function testVariantsInACreatedOrInTransitTransferAreInUseAndOnesOfAClosedTransferAreNot(): void
    {
        $created = StockFixture::stock($this->connection, 0);
        $inTransit = StockFixture::stock($this->connection, 0);
        $received = StockFixture::stock($this->connection, 0);
        $this->transfer($created, null);
        $this->transfer($inTransit, 'dispatch');
        $this->transfer($received, 'receive');

        self::assertEqualsCanonicalizing([$created, $inTransit], $this->facts->inUse([$created, $inTransit, $received]));
    }

    public function testNoVariantsAskNothing(): void
    {
        self::assertSame([], $this->facts->inUse([]));
    }

    public function testAQueryRefusedByInventoryReachesTheCallerUnwrapped(): void
    {
        $this->expectException(InvalidStockLevelsQuery::class);

        $this->facts->inUse(['not-a-uuid']);
    }

    private function transfer(string $variantId, ?string $until): void
    {
        $destination = (string) Uuid::v7();
        $this->connection->executeStatement(
            'INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, 2, 1)',
            [$destination, 'T-'.strtoupper(bin2hex(random_bytes(4))), 'Magazyn testu'],
        );
        $step = new TransferStep(new \DateTimeImmutable(), 'Wanda');
        $transfer = StockTransfer::create((string) Uuid::v7(), (string) Uuid::v7(), WarehouseId::fromString(Warehouse::MAIN_ID), WarehouseId::fromString($destination), [new TransferLine(VariantId::fromString($variantId), 1, 'SKU', (string) Uuid::v7(), 'Produkt', '')], StockNote::none(), $step);
        self::assertNotNull($this->transfers->add($transfer));
        if (null === $until) {
            return;
        }
        $stored = $this->transfers->lock($transfer->id());
        self::assertNotNull($stored);
        $stored->dispatch($step);
        $this->transfers->save($stored);
        if ('receive' === $until) {
            $stored->receive($step);
            $this->transfers->save($stored);
        }
    }
}

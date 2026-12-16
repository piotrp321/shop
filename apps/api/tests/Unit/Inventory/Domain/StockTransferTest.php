<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Domain;

use App\Inventory\Domain\Stock\PhysicalStockLimitExceeded;
use App\Inventory\Domain\Stock\StockChangeOrigin;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockMovementType;
use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Stock\StockShortage;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Transfer\StockTransfer;
use App\Inventory\Domain\Transfer\TransferLine;
use App\Inventory\Domain\Transfer\TransferStateConflict;
use App\Inventory\Domain\Transfer\TransferStatus;
use App\Inventory\Domain\Transfer\TransferStep;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Tests\Unit\Inventory\TestWarehouses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * docs/features/stock-transfers/spec.md, T1–T3: the transitions of a transfer and the stock it takes out of the source
 * and puts into a warehouse.
 */
final class StockTransferTest extends TestCase
{
    private const string A = '0193b000-0000-7000-8000-00000000000a';
    private const string B = '0193b000-0000-7000-8000-00000000000b';

    public function testANewTransferIsCreatedWithItsLinesByVariant(): void
    {
        $transfer = $this->transfer([self::B => 3, self::A => 2]);

        self::assertSame(TransferStatus::Created, $transfer->status());
        self::assertSame(1, $transfer->version());
        self::assertSame([self::A, self::B], array_map(static fn (TransferLine $l): string => $l->variantId->toString(), $transfer->lines()));
        self::assertSame(5, $transfer->totalQuantity());
    }

    /**
     * @return iterable<string, array{string, array<string, int>}>
     */
    public static function invalidTransfers(): iterable
    {
        yield 'the same warehouse' => [TestWarehouses::MAIN, [self::A => 1]];
        yield 'no lines' => [TestWarehouses::SECOND, []];
        yield 'no units' => [TestWarehouses::SECOND, [self::A => 0]];
        yield 'over the limit' => [TestWarehouses::SECOND, [self::A => StockTransfer::MAX_QUANTITY + 1]];
    }

    /**
     * @param array<string, int> $lines
     */
    #[DataProvider('invalidTransfers')]
    public function testAnInvalidTransferIsRefused(string $destination, array $lines): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->transfer($lines, $destination);
    }

    public function testARepeatedVariantIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        StockTransfer::create('t', 'k', TestWarehouses::main(), TestWarehouses::second(), [$this->line(self::A, 1), $this->line(self::A, 2)], StockNote::none(), $this->step());
    }

    public function testATransferIsDispatchedThenReceived(): void
    {
        $transfer = $this->transfer([self::A => 1]);

        $transfer->dispatch($this->step());
        $transfer->receive($this->step());

        self::assertSame(TransferStatus::Received, $transfer->status());
        self::assertSame(3, $transfer->version());
        self::assertNotNull($transfer->step(TransferStatus::InTransit));
        self::assertNotNull($transfer->step(TransferStatus::Received));
    }

    public function testCancellingSaysWhetherTheUnitsWereInTransit(): void
    {
        $created = $this->transfer([self::A => 1]);
        $inTransit = $this->transfer([self::A => 1]);
        $inTransit->dispatch($this->step());

        self::assertFalse($created->cancel($this->step()));
        self::assertTrue($inTransit->cancel($this->step()));
        self::assertSame(TransferStatus::Cancelled, $inTransit->status());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function refusedTransitions(): iterable
    {
        yield 'receive a created transfer' => [[], 'receive'];
        yield 'dispatch twice' => [['dispatch'], 'dispatch'];
        yield 'cancel a received transfer' => [['dispatch', 'receive'], 'cancel'];
        yield 'cancel twice' => [['cancel'], 'cancel'];
        yield 'dispatch a cancelled transfer' => [['cancel'], 'dispatch'];
    }

    /**
     * @param list<string> $before
     */
    #[DataProvider('refusedTransitions')]
    public function testATransitionFromAnotherStatusIsRefusedAndChangesNothing(array $before, string $transition): void
    {
        $transfer = $this->transfer([self::A => 1]);
        foreach ($before as $done) {
            $transfer->{$done}($this->step());
        }
        $version = $transfer->version();

        try {
            $transfer->{$transition}($this->step());
            self::fail('The transition was taken.');
        } catch (TransferStateConflict) {
        }

        self::assertSame($version, $transfer->version());
    }

    public function testTheSameRequestIsRecognisedRegardlessOfTheOrderAndCaseOfItsLines(): void
    {
        $transfer = $this->transfer([self::A => 2, self::B => 3]);

        self::assertTrue($transfer->isRequestOf(TestWarehouses::main(), TestWarehouses::second(), [['variantId' => strtoupper(self::B), 'quantity' => 3], ['variantId' => self::A, 'quantity' => 2]], StockNote::none()));
        self::assertFalse($transfer->isRequestOf(TestWarehouses::main(), TestWarehouses::second(), [['variantId' => self::A, 'quantity' => 2]], StockNote::none()));
        self::assertFalse($transfer->isRequestOf(TestWarehouses::main(), TestWarehouses::second(), [['variantId' => self::A, 'quantity' => 2], ['variantId' => self::B, 'quantity' => 3]], StockNote::fromNullable('Inna')));
    }

    public function testTheReferenceIsTheNumber(): void
    {
        self::assertSame('MM-000123', StockTransfer::referenceOf(123));
    }

    /**
     * The source gives at most its own units and at most the units no reservation holds (T2).
     *
     * @return iterable<string, array{int, int, int}>
     */
    public static function transferable(): iterable
    {
        yield 'the source holds fewer than available' => [2, 0, 2];
        yield 'reservations hold units of the source' => [6, 7, 1];
        yield 'everything is reserved' => [6, 8, 0];
    }

    #[DataProvider('transferable')]
    public function testTheSourceGivesAtMostItsUnitsAndTheAvailableOnes(int $inSource, int $reserved, int $expected): void
    {
        $item = $this->item([[TestWarehouses::MAIN, $inSource], [TestWarehouses::SECOND, 2]], $reserved);

        self::assertSame($expected, $item->transferableFrom(TestWarehouses::main()));
    }

    public function testTransferOutTakesTheUnitsOutOfTheSourceAndThePhysicalStock(): void
    {
        $item = $this->item([[TestWarehouses::MAIN, 6], [TestWarehouses::SECOND, 2]], 1);

        $item->transferOut(TestWarehouses::main(), 4, 'MM-000001', StockChangeOrigin::staff('sub', 'Wanda'));

        self::assertSame([4, 2, 1], [$item->physical(), $item->physicalIn(TestWarehouses::main()), $item->reserved()]);
        $movement = $item->releaseMovements()[0];
        self::assertSame([StockMovementType::TransferOut, -4, 'MM-000001', TestWarehouses::MAIN], [$movement->type(), $movement->physicalDelta(), $movement->reference(), $movement->warehouseId()?->toString()]);
    }

    public function testTransferOutBeyondTheTransferableUnitsChangesNothing(): void
    {
        $item = $this->item([[TestWarehouses::MAIN, 6], [TestWarehouses::SECOND, 2]], 5);

        try {
            $item->transferOut(TestWarehouses::main(), 4, 'MM-000001', StockChangeOrigin::staff('sub', 'Wanda'));
            self::fail('The units were taken.');
        } catch (StockShortage $shortage) {
            self::assertSame(3, $shortage->available());
        }

        self::assertSame([8, 6], [$item->physical(), $item->physicalIn(TestWarehouses::main())]);
        self::assertSame([], $item->releaseMovements());
    }

    public function testTransferInPutsTheUnitsIntoTheWarehouse(): void
    {
        $item = $this->item([[TestWarehouses::MAIN, 6]], 0);

        $item->transferIn(TestWarehouses::second(), 3, 'MM-000001', StockChangeOrigin::staff('sub', 'Wanda'));

        self::assertSame([9, 3], [$item->physical(), $item->physicalIn(TestWarehouses::second())]);
        self::assertSame(StockMovementType::TransferIn, $item->releaseMovements()[0]->type());
    }

    public function testTransferInAboveTheLimitIsRefused(): void
    {
        $item = $this->item([[TestWarehouses::MAIN, StockItem::MAX_PHYSICAL]], 0);

        $this->expectException(PhysicalStockLimitExceeded::class);

        $item->transferIn(TestWarehouses::second(), 1, 'MM-000001', StockChangeOrigin::staff('sub', 'Wanda'));
    }

    /**
     * @param array<string, int> $lines
     */
    private function transfer(array $lines, string $destination = TestWarehouses::SECOND): StockTransfer
    {
        $transferLines = [];
        foreach ($lines as $variant => $quantity) {
            $transferLines[] = $this->line($variant, $quantity);
        }

        return StockTransfer::create('t', 'k', TestWarehouses::main(), WarehouseId::fromString($destination), $transferLines, StockNote::none(), $this->step());
    }

    private function line(string $variant, int $quantity): TransferLine
    {
        return new TransferLine(VariantId::fromString($variant), $quantity, 'SKU', '0193b000-0000-7000-8000-0000000000ff', 'Produkt', '');
    }

    private function step(): TransferStep
    {
        return new TransferStep(new \DateTimeImmutable('2026-12-11 10:00:00+00:00'), 'Wanda');
    }

    /**
     * @param list<array{string, int}> $warehouses
     */
    private function item(array $warehouses, int $reserved): StockItem
    {
        $physical = array_sum(array_column($warehouses, 1));

        return StockItem::reconstitute(
            VariantId::fromString(self::A),
            $physical,
            $reserved,
            1,
            new \DateTimeImmutable('2026-11-01 10:00:00+00:00'),
            array_map(static fn (array $w): WarehouseStock => new WarehouseStock(WarehouseId::fromString($w[0]), $w[1]), $warehouses),
        );
    }
}

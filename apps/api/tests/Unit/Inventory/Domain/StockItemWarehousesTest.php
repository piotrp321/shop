<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Domain;

use App\Inventory\Domain\Reservation\ReservationKey;
use App\Inventory\Domain\Stock\CorrectionBelowReserved;
use App\Inventory\Domain\Stock\CorrectionReason;
use App\Inventory\Domain\Stock\PhysicalStockLimitExceeded;
use App\Inventory\Domain\Stock\PickingPlanChanged;
use App\Inventory\Domain\Stock\ReceiptKey;
use App\Inventory\Domain\Stock\StockChangeOrigin;
use App\Inventory\Domain\Stock\StockInvariantViolation;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockMovement;
use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Tests\Unit\Inventory\TestWarehouses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * docs/features/warehouses/spec.md: the units of each warehouse inside the stock of a variant (S1, S4, R6, S8).
 */
final class StockItemWarehousesTest extends TestCase
{
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';
    private const string THIRD = '0193a000-0000-7000-8000-000000000003';

    public function testWarehousesThatDoNotSumUpToPhysicalAreRefused(): void
    {
        $this->expectException(StockInvariantViolation::class);

        $this->item(physical: 7, reserved: 0, warehouses: [[TestWarehouses::MAIN, 2], [TestWarehouses::SECOND, 4]]);
    }

    public function testANegativeWarehouseIsRefused(): void
    {
        $this->expectException(StockInvariantViolation::class);

        $this->item(physical: 3, reserved: 0, warehouses: [[TestWarehouses::MAIN, 5], [TestWarehouses::SECOND, -2]]);
    }

    public function testReservationAndReleaseNeedNoWarehouses(): void
    {
        $item = StockItem::reconstitute(VariantId::fromString(self::ID), 5, 1, 1, new \DateTimeImmutable());

        $item->reserve(3, ReservationKey::fromString('order-1'));
        $item->release(1, ReservationKey::fromString('order-0'));

        self::assertSame(3, $item->reserved());
        self::assertNull($item->releaseMovements()[0]->warehouseId());
    }

    public function testAnOperationOnTheShelfNeedsTheWarehouses(): void
    {
        $item = StockItem::reconstitute(VariantId::fromString(self::ID), 5, 1, 1, new \DateTimeImmutable());

        $this->expectException(\LogicException::class);

        $item->commit(1, ReservationKey::fromString('order-1'), $this->plan([TestWarehouses::MAIN, 1]));
    }

    public function testCommitTakesExactlyThePlanOneMovementForEachWarehouse(): void
    {
        $item = $this->item(physical: 7, reserved: 4, warehouses: [[TestWarehouses::MAIN, 2], [TestWarehouses::SECOND, 5]]);

        $item->commit(4, ReservationKey::fromString('order-1'), $this->plan([TestWarehouses::MAIN, 2], [TestWarehouses::SECOND, 2]));

        self::assertSame(3, $item->physical());
        self::assertSame(0, $item->reserved());
        self::assertSame(0, $item->physicalIn(TestWarehouses::main()));
        self::assertSame(3, $item->physicalIn(TestWarehouses::second()));
        self::assertSame(
            [[TestWarehouses::MAIN, -2, -2, 5, 2], [TestWarehouses::SECOND, -2, -2, 3, 0]],
            array_map(static fn (StockMovement $m): array => [$m->warehouseId()?->toString(), $m->physicalDelta(), $m->reservedDelta(), $m->physicalAfter(), $m->reservedAfter()], $item->releaseMovements()),
        );
        self::assertSame(2, $item->version());
        self::assertSame([[TestWarehouses::MAIN, 0], [TestWarehouses::SECOND, 3]], $this->pairs($item->releaseWarehouseChanges()));
        self::assertSame([], $item->releaseWarehouseChanges());
    }

    public function testCommitCannotTakeMoreThanIsReserved(): void
    {
        $item = $this->item(physical: 7, reserved: 1, warehouses: [[TestWarehouses::MAIN, 7]]);

        $this->expectException(StockInvariantViolation::class);

        $item->commit(2, ReservationKey::fromString('order-1'), $this->plan([TestWarehouses::MAIN, 2]));
    }

    public function testCommitFollowsThePlanNotTheOrderOfTheWarehouses(): void
    {
        $item = $this->item(physical: 7, reserved: 3, warehouses: [[TestWarehouses::MAIN, 2], [TestWarehouses::SECOND, 5]]);

        $item->commit(3, ReservationKey::fromString('order-1'), $this->plan([TestWarehouses::SECOND, 3]));

        self::assertSame(2, $item->physicalIn(TestWarehouses::main()));
        self::assertSame(2, $item->physicalIn(TestWarehouses::second()));
    }

    /**
     * R6: a plan that takes another number of units than the line, or more than a warehouse holds (also a warehouse
     * the variant has no units in, or the same warehouse twice beyond its units), changes nothing.
     *
     * @param list<array{string, int}> $plan
     */
    #[DataProvider('plansThatChanged')]
    public function testAPlanThatNoLongerFitsIsRefusedAndChangesNothing(array $plan): void
    {
        $item = $this->item(physical: 7, reserved: 4, warehouses: [[TestWarehouses::MAIN, 2], [TestWarehouses::SECOND, 5]]);

        try {
            $item->commit(4, ReservationKey::fromString('order-1'), $this->plan(...$plan));
            self::fail('The plan was taken.');
        } catch (PickingPlanChanged) {
        }

        self::assertSame(7, $item->physical());
        self::assertSame(4, $item->reserved());
        self::assertSame([], $item->releaseMovements());
        self::assertSame([], $item->releaseWarehouseChanges());
    }

    /**
     * @return iterable<string, array{list<array{string, int}>}>
     */
    public static function plansThatChanged(): iterable
    {
        yield 'fewer units than the line' => [[[TestWarehouses::SECOND, 3]]];
        yield 'more units than the line' => [[[TestWarehouses::SECOND, 5]]];
        yield 'no units' => [[]];
        yield 'more than the warehouse holds' => [[[TestWarehouses::MAIN, 3], [TestWarehouses::SECOND, 1]]];
        yield 'a warehouse without units of the variant' => [[[self::THIRD, 4]]];
        yield 'the same warehouse twice beyond its units' => [[[TestWarehouses::MAIN, 2], [TestWarehouses::MAIN, 2]]];
    }

    public function testReceiptIntoANewWarehouseAddsItAfterTheOthers(): void
    {
        $item = $this->item(physical: 2, reserved: 0, warehouses: [[TestWarehouses::MAIN, 2]]);

        $item->receive(WarehouseId::fromString(self::THIRD), 5, ReceiptKey::fromClient('delivery-1'), StockNote::none(), StockChangeOrigin::staff('sub', 'Wanda'));

        self::assertSame(7, $item->physical());
        self::assertSame([[TestWarehouses::MAIN, 2], [self::THIRD, 5]], $this->pairs($item->warehouses()));
        self::assertSame(self::THIRD, $item->releaseMovements()[0]->warehouseId()?->toString());
    }

    public function testCorrectingOneWarehouseToZeroPassesWhenTheOthersHoldTheReserved(): void
    {
        $item = $this->item(physical: 7, reserved: 4, warehouses: [[TestWarehouses::MAIN, 2], [TestWarehouses::SECOND, 5]]);

        self::assertTrue($item->correct(TestWarehouses::main(), 0, CorrectionReason::Loss, StockNote::none(), StockChangeOrigin::staff('sub', 'Wanda')));

        self::assertSame(5, $item->physical());
        $movement = $item->releaseMovements()[0];
        self::assertSame(-2, $movement->physicalDelta());
        self::assertSame(5, $movement->physicalAfter());
    }

    public function testCorrectionBringingAllWarehousesBelowTheReservedIsRefused(): void
    {
        $item = $this->item(physical: 7, reserved: 4, warehouses: [[TestWarehouses::MAIN, 2], [TestWarehouses::SECOND, 5]]);

        try {
            $item->correct(TestWarehouses::second(), 1, CorrectionReason::InventoryCount, StockNote::none(), StockChangeOrigin::staff('sub', 'Wanda'));
            self::fail('The correction was taken.');
        } catch (CorrectionBelowReserved $refused) {
            self::assertSame(4, $refused->reserved);
        }

        self::assertSame(5, $item->physicalIn(TestWarehouses::second()));
        self::assertSame([], $item->releaseMovements());
    }

    public function testCountingWhatTheWarehouseHasChangesNothing(): void
    {
        $item = $this->item(physical: 7, reserved: 0, warehouses: [[TestWarehouses::MAIN, 2], [TestWarehouses::SECOND, 5]]);

        self::assertFalse($item->correct(TestWarehouses::second(), 5, CorrectionReason::InventoryCount, StockNote::none(), StockChangeOrigin::staff('sub', 'Wanda')));
        self::assertFalse($item->correct(WarehouseId::fromString(self::THIRD), 0, CorrectionReason::InventoryCount, StockNote::none(), StockChangeOrigin::staff('sub', 'Wanda')));
        self::assertSame([], $item->releaseMovements());
    }

    public function testCorrectionAboveTheLimitOfAllWarehousesIsRefused(): void
    {
        $item = $this->item(physical: 600_000, reserved: 0, warehouses: [[TestWarehouses::MAIN, 600_000]]);

        $this->expectException(PhysicalStockLimitExceeded::class);

        $item->correct(TestWarehouses::second(), 500_000, CorrectionReason::InventoryCount, StockNote::none(), StockChangeOrigin::staff('sub', 'Wanda'));
    }

    /**
     * @param list<array{string, int}> $warehouses
     */
    private function item(int $physical, int $reserved, array $warehouses): StockItem
    {
        return StockItem::reconstitute(
            VariantId::fromString(self::ID),
            $physical,
            $reserved,
            1,
            new \DateTimeImmutable('2026-11-01 10:00:00+00:00'),
            array_map(static fn (array $w): WarehouseStock => new WarehouseStock(WarehouseId::fromString($w[0]), $w[1]), $warehouses),
        );
    }

    /**
     * @param array{string, int} ...$taken
     *
     * @return list<WarehouseStock>
     */
    private function plan(array ...$taken): array
    {
        return array_map(static fn (array $w): WarehouseStock => new WarehouseStock(WarehouseId::fromString($w[0]), $w[1]), array_values($taken));
    }

    /**
     * @param list<WarehouseStock> $stocks
     *
     * @return list<array{string, int}>
     */
    private function pairs(array $stocks): array
    {
        return array_map(static fn (WarehouseStock $s): array => [$s->warehouseId->toString(), $s->physical], $stocks);
    }
}

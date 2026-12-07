<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Application;

use App\Inventory\Application\Command\CommitReservation;
use App\Inventory\Application\Command\PickedUnits;
use App\Inventory\Application\Command\ReleaseReservation;
use App\Inventory\Application\Command\ReservationLineView;
use App\Inventory\Application\Command\ReservationNotFound;
use App\Inventory\Application\Command\ReservationTransitionHandler;
use App\Inventory\Application\Command\ReservationView;
use App\Inventory\Application\Command\ReserveStock;
use App\Inventory\Application\Command\ReserveStockHandler;
use App\Inventory\Application\Command\ReserveStockLine;
use App\Inventory\Domain\Reservation\InvalidReservation;
use App\Inventory\Domain\Reservation\ReservationStateConflict;
use App\Inventory\Domain\Stock\PickingPlanChanged;
use App\Inventory\Domain\Stock\StockMovement;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Tests\Unit\Inventory\InMemoryReservationRepository;
use App\Tests\Unit\Inventory\InMemoryStockItemRepository;
use App\Tests\Unit\Inventory\InMemoryTransaction;
use App\Tests\Unit\Inventory\TestWarehouses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReservationTransitionHandlerTest extends TestCase
{
    private const string A = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';
    private const string B = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a61';
    private const string C = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a62';

    private InMemoryStockItemRepository $stock;
    private InMemoryReservationRepository $reservations;
    private InMemoryTransaction $transaction;
    private ReservationTransitionHandler $handler;

    protected function setUp(): void
    {
        $this->stock = new InMemoryStockItemRepository();
        $this->reservations = new InMemoryReservationRepository();
        $this->transaction = new InMemoryTransaction($this->stock, $this->reservations);
        $this->handler = new ReservationTransitionHandler($this->reservations, $this->stock);

        $this->stock->store(self::A, 10);
        $this->stock->store(self::B, 4);
        $reserve = new ReserveStockHandler($this->reservations, $this->stock);
        $this->transaction->run(static fn () => $reserve(new ReserveStock('order-1', [new ReserveStockLine(self::B, 3), new ReserveStockLine(self::A, 2)])));
        $this->stock->movements = [];
        $this->stock->locks = [];
    }

    public function testReleaseGivesBackTheReservedUnitsWithOneMovementPerLine(): void
    {
        $view = $this->release('order-1');

        self::assertEquals(new ReservationView('order-1', 'released', [new ReservationLineView(self::A, 2), new ReservationLineView(self::B, 3)]), $view);
        self::assertSame([10, 0, 3], $this->state(self::A));
        self::assertSame([4, 0, 3], $this->state(self::B));
        self::assertSame(
            [[self::A, 'release', 0, -2, 10, 0, 'order-1', 'system'], [self::B, 'release', 0, -3, 4, 0, 'order-1', 'system']],
            array_map($this->movementRow(...), $this->stock->movements),
        );
        self::assertSame([[self::A, self::B]], $this->stock->locks);
        self::assertSame('released', $this->reservations->stored('order-1')?->status()->value);
    }

    public function testCommitTakesTheReservedUnitsOffTheShelfWithOneMovementPerLine(): void
    {
        $view = $this->commit('order-1');

        self::assertEquals(new ReservationView('order-1', 'committed', [new ReservationLineView(self::A, 2), new ReservationLineView(self::B, 3)]), $view);
        self::assertSame([8, 0, 3], $this->state(self::A));
        self::assertSame([1, 0, 3], $this->state(self::B));
        self::assertSame(
            [[self::A, 'commit', -2, -2, 8, 0, 'order-1', 'system'], [self::B, 'commit', -3, -3, 1, 0, 'order-1', 'system']],
            array_map($this->movementRow(...), $this->stock->movements),
        );
        self::assertSame('committed', $this->reservations->stored('order-1')?->status()->value);
    }

    public function testReleaseReadsNoWarehouse(): void
    {
        $this->release('order-1');

        self::assertSame([], $this->stock->warehouseReads);
    }

    public function testCommitTakesTheUnitsOfThePlanAndRecordsEachPart(): void
    {
        $this->stock->store(self::B, 4, 3, version: 2, warehouses: [new WarehouseStock(TestWarehouses::main(), 1), new WarehouseStock(TestWarehouses::second(), 3)]);

        $this->commit('order-1', [new PickedUnits(self::A, TestWarehouses::MAIN, 2), new PickedUnits(strtoupper(self::B), TestWarehouses::SECOND, 3)]);

        self::assertEquals([new WarehouseStock(TestWarehouses::main(), 1), new WarehouseStock(TestWarehouses::second(), 0)], $this->stock->stored(self::B)?->warehouses());
        $ofB = array_values(array_filter($this->stock->movements, static fn (StockMovement $m): bool => self::B === $m->variantId()->toString()));
        self::assertSame(
            [[TestWarehouses::SECOND, -3, -3, 1, 0]],
            array_map(static fn (StockMovement $m): array => [$m->warehouseId()?->toString(), $m->physicalDelta(), $m->reservedDelta(), $m->physicalAfter(), $m->reservedAfter()], $ofB),
        );
        self::assertSame([[self::A, self::B]], $this->stock->warehouseReads);
    }

    /**
     * R6: a plan that does not cover the lines of the reservation exactly changes nothing, the reservation stays active.
     *
     * @param list<array{string, int}> $picking variant and units, all from the main warehouse
     */
    #[DataProvider('plansNotCoveringTheLines')]
    public function testAPlanNotCoveringTheLinesIsRefusedAndChangesNothing(array $picking): void
    {
        try {
            $this->commit('order-1', array_map(static fn (array $p): PickedUnits => new PickedUnits($p[0], TestWarehouses::MAIN, $p[1]), $picking));
            self::fail('Expected PickingPlanChanged.');
        } catch (PickingPlanChanged) {
        }

        self::assertSame([10, 2, 2], $this->state(self::A));
        self::assertSame([4, 3, 2], $this->state(self::B));
        self::assertSame([], $this->stock->movements);
        self::assertSame('active', $this->reservations->stored('order-1')?->status()->value);
    }

    /**
     * @return iterable<string, array{list<array{string, int}>}>
     */
    public static function plansNotCoveringTheLines(): iterable
    {
        yield 'a line left out' => [[[self::A, 2]]];
        yield 'a variant outside the reservation' => [[[self::A, 2], [self::B, 3], [self::C, 1]]];
        yield 'fewer units of a line' => [[[self::A, 2], [self::B, 2]]];
        yield 'no plan' => [[]];
    }

    public function testRepeatedReleaseSucceedsWithoutChanges(): void
    {
        $first = $this->release('order-1');
        $movements = \count($this->stock->movements);
        $writes = $this->stock->writes;

        self::assertEquals($first, $this->release('order-1'));
        self::assertSame([10, 0, 3], $this->state(self::A));
        self::assertCount($movements, $this->stock->movements);
        self::assertSame($writes, $this->stock->writes);
    }

    public function testRepeatedCommitSucceedsWithoutChanges(): void
    {
        $first = $this->commit('order-1');
        $movements = \count($this->stock->movements);
        $writes = $this->stock->writes;

        self::assertEquals($first, $this->commit('order-1'));
        self::assertSame([8, 0, 3], $this->state(self::A));
        self::assertCount($movements, $this->stock->movements);
        self::assertSame($writes, $this->stock->writes);
    }

    public function testCommitOfAReleasedReservationIsAConflictAndChangesNothing(): void
    {
        $this->release('order-1');
        $movements = \count($this->stock->movements);

        try {
            $this->commit('order-1');
            self::fail('Expected ReservationStateConflict.');
        } catch (ReservationStateConflict) {
        }

        self::assertSame([10, 0, 3], $this->state(self::A));
        self::assertSame([4, 0, 3], $this->state(self::B));
        self::assertCount($movements, $this->stock->movements);
        self::assertSame('released', $this->reservations->stored('order-1')?->status()->value);
    }

    public function testReleaseOfACommittedReservationIsAConflictAndChangesNothing(): void
    {
        $this->commit('order-1');
        $movements = \count($this->stock->movements);

        try {
            $this->release('order-1');
            self::fail('Expected ReservationStateConflict.');
        } catch (ReservationStateConflict) {
        }

        self::assertSame([8, 0, 3], $this->state(self::A));
        self::assertCount($movements, $this->stock->movements);
        self::assertSame('committed', $this->reservations->stored('order-1')?->status()->value);
    }

    public function testUnknownKeyIsNotFound(): void
    {
        foreach ([$this->release(...), $this->commit(...)] as $transition) {
            try {
                $transition('order-2');
                self::fail('Expected ReservationNotFound.');
            } catch (ReservationNotFound) {
            }
        }
        self::assertSame([], $this->stock->locks);
    }

    public function testMalformedKeyIsInvalid(): void
    {
        foreach ([$this->release(...), $this->commit(...)] as $transition) {
            try {
                $transition('order 1');
                self::fail('Expected InvalidReservation.');
            } catch (InvalidReservation) {
            }
        }
        self::assertSame([], $this->stock->locks);
        self::assertSame('active', $this->reservations->stored('order-1')?->status()->value);
    }

    private function release(string $key): ReservationView
    {
        return $this->transaction->run(fn (): ReservationView => $this->handler->release(new ReleaseReservation($key)));
    }

    /**
     * @param list<PickedUnits>|null $picking null for all the reserved units from the main warehouse
     */
    private function commit(string $key, ?array $picking = null): ReservationView
    {
        $picking ??= [new PickedUnits(self::A, TestWarehouses::MAIN, 2), new PickedUnits(self::B, TestWarehouses::MAIN, 3)];

        return $this->transaction->run(fn (): ReservationView => $this->handler->commit(new CommitReservation($key, $picking)));
    }

    /**
     * @return array{int, int, int} physical, reserved, version
     */
    private function state(string $variantId): array
    {
        $item = $this->stock->stored($variantId);
        self::assertNotNull($item);

        return [$item->physical(), $item->reserved(), $item->version()];
    }

    /**
     * @return array{string, string, int, int, int, int, ?string, string}
     */
    private function movementRow(StockMovement $m): array
    {
        return [$m->variantId()->toString(), $m->type()->value, $m->physicalDelta(), $m->reservedDelta(), $m->physicalAfter(), $m->reservedAfter(), $m->reference(), $m->origin()->source()->value];
    }
}

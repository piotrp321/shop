<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Application;

use App\Inventory\Application\Command\CorrectStock;
use App\Inventory\Application\Command\CorrectStockHandler;
use App\Inventory\Application\Command\StockView;
use App\Inventory\Domain\Stock\CorrectionBelowReserved;
use App\Inventory\Domain\Stock\InvalidCorrectionReason;
use App\Inventory\Domain\Stock\InvalidStockNote;
use App\Inventory\Domain\Stock\InvalidStockQuantity;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockModifiedConcurrently;
use App\Inventory\Domain\Stock\StockMovementType;
use App\Inventory\Domain\Stock\VariantNotFound;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\UnknownWarehouse;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Unit\Inventory\InMemoryReservationRepository;
use App\Tests\Unit\Inventory\InMemoryStockItemRepository;
use App\Tests\Unit\Inventory\InMemoryTransaction;
use App\Tests\Unit\Inventory\InMemoryVariantCatalog;
use App\Tests\Unit\Inventory\InMemoryWarehouseRepository;
use App\Tests\Unit\Inventory\TestWarehouses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CorrectStockHandlerTest extends TestCase
{
    private const string A = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';

    private InMemoryStockItemRepository $stock;
    private InMemoryVariantCatalog $catalog;
    private InMemoryTransaction $transaction;
    private CorrectStockHandler $handler;

    protected function setUp(): void
    {
        $this->stock = new InMemoryStockItemRepository();
        $this->catalog = new InMemoryVariantCatalog();
        $this->catalog->add(self::A);
        $this->transaction = new InMemoryTransaction($this->stock, new InMemoryReservationRepository());
        $this->handler = new CorrectStockHandler($this->stock, $this->catalog, new InMemoryWarehouseRepository());
    }

    public function testSetsTheCountedPhysicalOfTheVersionSeenAndRecordsTheStaffMember(): void
    {
        $this->stock->store(self::A, 10, 3, version: 4);

        $view = $this->correct(self::A, 7, 4, 'damage', ' Zalane ');

        $this->assertView([self::A, 7, 3, 4, 'low_stock', 5], $view);
        self::assertNotNull($view->updatedAt);
        self::assertSame([7, 3, 5], $this->state(self::A));
        self::assertCount(1, $this->stock->movements);
        $movement = $this->stock->movements[0];
        self::assertSame(StockMovementType::Correction, $movement->type());
        self::assertSame([-3, 7, 'damage', 'Zalane', null], [$movement->physicalDelta(), $movement->physicalAfter(), $movement->reason(), $movement->note(), $movement->reference()]);
        self::assertSame([StockChangeSource::Staff, 'sub-1', 'Wanda Magazyn'], [$movement->origin()->source(), $movement->origin()->actorId(), $movement->origin()->actorName()]);
        self::assertSame([[self::A]], $this->stock->locks);
    }

    public function testTheCurrentPhysicalChangesNeitherTheVersionNorTheHistory(): void
    {
        $this->stock->store(self::A, 10, 3, version: 4);

        $view = $this->correct(self::A, 10, 4, 'inventory_count', null);

        $this->assertView([self::A, 10, 3, 7, 'in_stock', 4], $view);
        self::assertSame([10, 3, 4], $this->state(self::A));
        self::assertSame([], $this->stock->movements);
        self::assertSame(0, $this->stock->writes);
    }

    public function testCountingTheCurrentZeroOfAnEmptyStoredStockKeepsItsVersion(): void
    {
        $this->stock->store(self::A, 0, 0, version: 0); // the record that CreateEmptyStock stores

        $view = $this->correct(self::A, 0, 0, 'inventory_count', null);

        $this->assertView([self::A, 0, 0, 0, 'out_of_stock', 0], $view);
        self::assertNotNull($view->updatedAt);
        self::assertSame([0, 0, 0], $this->state(self::A));
        self::assertSame([], $this->stock->movements);
    }

    public function testTheFirstCorrectionOfAVariantWithoutStockCreatesItAtVersionOne(): void
    {
        $view = $this->correct(self::A, 5, null, 'inventory_count', null);

        $this->assertView([self::A, 5, 0, 5, 'low_stock', 1], $view);
        self::assertSame([5, 0, 1], $this->state(self::A));
        self::assertSame(5, $this->stock->movements[0]->physicalDelta());
    }

    public function testCountingNothingForAVariantWithoutStockStoresNothing(): void
    {
        $view = $this->correct(self::A, 0, null, 'loss', null);

        $this->assertView([self::A, 0, 0, 0, 'out_of_stock', null], $view);
        self::assertNull($view->updatedAt);
        self::assertNull($this->stock->stored(self::A));
        self::assertSame([], $this->stock->movements);
    }

    /**
     * The panel showed the variant without a record (version null), and the consumer of the product events or the
     * backfill stored its empty record (0/0, version 0) since: that equals no stock at all, so it is no conflict.
     */
    public function testTheNullVersionTakesAnEmptyRecordStoredSinceTheView(): void
    {
        $this->stock->store(self::A, 0, 0, version: 0);

        $view = $this->correct(self::A, 5, null, 'inventory_count', null);

        $this->assertView([self::A, 5, 0, 5, 'low_stock', 1], $view);
        self::assertSame([5, 0, 1], $this->state(self::A));
        self::assertSame(5, $this->stock->movements[0]->physicalDelta());
    }

    public function testCountingNothingWithTheNullVersionKeepsAnEmptyRecordStoredSinceTheView(): void
    {
        $this->stock->store(self::A, 0, 0, version: 0);

        $view = $this->correct(self::A, 0, null, 'loss', null);

        $this->assertView([self::A, 0, 0, 0, 'out_of_stock', 0], $view);
        self::assertSame([0, 0, 0], $this->state(self::A));
        self::assertSame([], $this->stock->movements);
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function staleVersions(): iterable
    {
        yield 'null for a stored stock' => [null];
        yield 'an older version' => [3];
        yield 'a newer version' => [5];
    }

    /**
     * A stock corrected down to zero is not the empty record: it has a version and a history.
     */
    public function testTheNullVersionForAStockEmptiedByAChangeIsAConflict(): void
    {
        $this->stock->store(self::A, 0, 0, version: 3);

        try {
            $this->correct(self::A, 5, null, 'inventory_count', null);
            self::fail('Expected StockModifiedConcurrently.');
        } catch (StockModifiedConcurrently) {
        }

        self::assertSame([0, 0, 3], $this->state(self::A));
    }

    #[DataProvider('staleVersions')]
    public function testAVersionOtherThanTheStoredOneIsAConflictAndChangesNothing(?int $version): void
    {
        $this->stock->store(self::A, 10, 0, version: 4);

        try {
            $this->correct(self::A, 8, $version, 'loss', null);
            self::fail('Expected StockModifiedConcurrently.');
        } catch (StockModifiedConcurrently $conflict) {
            self::assertSame('Stan został w międzyczasie zmieniony. Odśwież go i spróbuj ponownie.', $conflict->getMessage());
        }

        self::assertSame([10, 0, 4], $this->state(self::A));
        self::assertSame([], $this->stock->movements);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function countsForAVariantWithoutStock(): iterable
    {
        yield 'a change' => [5];
        yield 'nothing counted' => [0];
    }

    #[DataProvider('countsForAVariantWithoutStock')]
    public function testAVersionForAVariantWithoutStockIsAConflict(int $counted): void
    {
        try {
            $this->correct(self::A, $counted, 1, 'inventory_count', null);
            self::fail('Expected StockModifiedConcurrently.');
        } catch (StockModifiedConcurrently) {
        }

        self::assertNull($this->stock->stored(self::A));
    }

    public function testCountingLessThanIsReservedIsAConflictNamingTheReservedQuantity(): void
    {
        $this->stock->store(self::A, 10, 6, version: 2);

        try {
            $this->correct(self::A, 5, 2, 'loss', null);
            self::fail('Expected CorrectionBelowReserved.');
        } catch (CorrectionBelowReserved $conflict) {
            self::assertSame('Stan fizyczny we wszystkich magazynach nie może być niższy niż zarezerwowany (6 szt.).', $conflict->getMessage());
        }

        self::assertSame([10, 6, 2], $this->state(self::A));
        self::assertSame([], $this->stock->movements);
    }

    public function testAnUnknownVariantIsNotFoundAndNothingIsCreated(): void
    {
        $unknown = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a69';

        try {
            $this->correct($unknown, 5, null, 'inventory_count', null);
            self::fail('Expected VariantNotFound.');
        } catch (VariantNotFound) {
        }

        self::assertNull($this->stock->stored($unknown));
        self::assertSame([], $this->stock->locks);
    }

    /**
     * @return iterable<string, array{int, string, string|null, class-string<\Throwable>}>
     */
    public static function invalidCorrections(): iterable
    {
        yield 'a negative count' => [-1, 'loss', null, InvalidStockQuantity::class];
        yield 'over one million' => [1_000_001, 'loss', null, InvalidStockQuantity::class];
        yield 'an unknown reason' => [5, 'theft', null, InvalidCorrectionReason::class];
        yield 'another reason without a note' => [5, 'other', '  ', InvalidStockNote::class];
        yield 'a note over 500 characters' => [5, 'loss', str_repeat('n', 501), InvalidStockNote::class];
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('invalidCorrections')]
    public function testAnInvalidCorrectionIsRefusedAndChangesNothing(int $counted, string $reason, ?string $note, string $expected): void
    {
        $this->stock->store(self::A, 10, 0, version: 2);

        $this->expectException($expected);

        try {
            $this->correct(self::A, $counted, 2, $reason, $note);
        } finally {
            self::assertSame([10, 0, 2], $this->state(self::A));
            self::assertSame([], $this->stock->movements);
        }
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('invalidCorrections')]
    public function testAnInvalidCorrectionOfAVariantWithoutStockCreatesNothing(int $counted, string $reason, ?string $note, string $expected): void
    {
        $this->expectException($expected);

        try {
            $this->correct(self::A, $counted, null, $reason, $note);
        } finally {
            self::assertNull($this->stock->stored(self::A));
        }
    }

    public function testAnUnknownReasonIsInvalidInputWithoutTheValueInTheMessage(): void
    {
        $this->stock->store(self::A, 10);

        try {
            $this->correct(self::A, 5, 1, '<script>', null);
            self::fail('Expected InvalidCorrectionReason.');
        } catch (InvalidCorrectionReason $invalid) {
            self::assertSame('The reason of a correction must be inventory_count, damage, loss or other.', $invalid->getMessage());
        }
    }

    public function testCountingOneWarehouseToZeroKeepsTheOthersAndTheReservation(): void
    {
        $this->stock->store(self::A, 10, 4, version: 2, warehouses: [new WarehouseStock(TestWarehouses::main(), 6), new WarehouseStock(TestWarehouses::second(), 4)]);

        $view = $this->correct(self::A, 0, 2, 'loss', null, TestWarehouses::MAIN);

        $this->assertView([self::A, 4, 4, 0, 'out_of_stock', 3], $view);
        self::assertEquals(new WarehouseStock(TestWarehouses::main(), 0), $view->warehouse);
        self::assertEquals([new WarehouseStock(TestWarehouses::main(), 0), new WarehouseStock(TestWarehouses::second(), 4)], $this->stock->stored(self::A)?->warehouses());
    }

    public function testCountingAWarehouseBelowWhatTheSumMustKeepForTheReservationIsAConflict(): void
    {
        $this->stock->store(self::A, 10, 5, version: 2, warehouses: [new WarehouseStock(TestWarehouses::main(), 6), new WarehouseStock(TestWarehouses::second(), 4)]);

        $this->expectException(CorrectionBelowReserved::class);

        $this->correct(self::A, 0, 2, 'loss', null, TestWarehouses::MAIN);
    }

    public function testAnUnknownWarehouseIsRefusedBeforeAnyLock(): void
    {
        $this->stock->store(self::A, 10, version: 2);

        try {
            $this->correct(self::A, 5, 2, 'loss', null, '0193a000-0000-7000-8000-0000000000ff');
            self::fail('Expected UnknownWarehouse.');
        } catch (UnknownWarehouse) {
        }

        self::assertSame([10, 0, 2], $this->state(self::A));
        self::assertSame([], $this->stock->locks);
    }

    private function correct(string $variantId, int $counted, ?int $version, string $reason, ?string $note, string $warehouseId = Warehouse::MAIN_ID): StockView
    {
        $command = CorrectStock::byStaff($variantId, $warehouseId, $counted, $version, $reason, $note, 'sub-1', 'Wanda Magazyn');

        return $this->transaction->run(fn (): StockView => ($this->handler)($command));
    }

    /**
     * @param array{string, int, int, int, string, int|null} $expected variantId, physical, reserved, available, level, version
     */
    private function assertView(array $expected, StockView $view): void
    {
        self::assertSame($expected, [$view->variantId, $view->physical, $view->reserved, $view->available, $view->level, $view->version]);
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
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Concurrency;

use App\Inventory\Application\Command\CommitReservation;
use App\Inventory\Application\Command\CorrectStock;
use App\Inventory\Application\Command\InsufficientStock;
use App\Inventory\Application\Command\PickedUnits;
use App\Inventory\Application\Command\ReceiveStock;
use App\Inventory\Application\Command\ReleaseReservation;
use App\Inventory\Application\Command\ReserveStock;
use App\Inventory\Application\Command\ReserveStockLine;
use App\Inventory\Domain\Stock\CorrectionBelowReserved;
use App\Inventory\Domain\Stock\ReceiptKeyReused;
use App\Inventory\Domain\Stock\StockModifiedConcurrently;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Integration\Inventory\CatalogFixture;
use App\Tests\Integration\Inventory\IndependentConnections;
use App\Tests\Integration\Inventory\StockFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Scenarios C4 and C6 of the Inventory specification and C7, C8 of the warehouses specification ("Testy – Współbieżność") on PostgreSQL: every participant is a
 * process of its own dispatching on command.bus (see ConcurrentCommands), all start at once. Each scenario runs 5
 * rounds on fresh Catalog variants; after every round reserved is the sum of the lines of the active reservations,
 * physical is the sum of the physical deltas of the history, and nothing available is negative. The rows commit, so
 * they are deleted after the test. In every round the units of the warehouses of a variant sum up to its physical stock
 * (docs/features/warehouses/spec.md, S1) and none is negative.
 */
final class StockChangeConcurrencyTest extends KernelTestCase
{
    use IndependentConnections;

    private const int ROUNDS = 5;

    private Connection $control;

    protected function setUp(): void
    {
        // Boots the kernel, so its cache is warm before the participants boot theirs.
        $this->control = $this->independentConnection();
    }

    /**
     * Odd rounds receive into a variant without stock (all participants race to create its row), even rounds into a
     * stored stock.
     */
    public function testC4TheSameReceiptTenTimesAtOnceAddsItsQuantityOnce(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->catalogVariant();
            $initial = 0 === $round % 2 ? 7 : 0;
            if ($initial > 0) {
                $this->stock($variant, $initial);
            }
            $key = $this->receiptKey('c4');
            $commands = array_fill(0, 10, ReceiveStock::byStaff($variant, Warehouse::MAIN_ID, 5, $key, 'Dostawa', 'sub-1', 'Wanda Magazyn'));

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'C4 round '.$round;
            self::assertSame([Outcome::SUCCESS => 10], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            self::assertSame([0 => 1, 1 => 9], self::repeats($outcomes), $message.': one receipt, nine repeats');
            foreach ($outcomes as $outcome) {
                $stock = $outcome->result['stock'] ?? null;
                self::assertIsArray($stock, $message);
                self::assertSame([$variant, $initial + 5], [$stock['variantId'], $stock['physical']], $message);
            }
            self::assertSame(['physical' => $initial + 5, 'reserved' => 0, 'version' => $initial > 0 ? 2 : 1], $this->stockRow($variant), $message);
            self::assertSame(1, $this->control->fetchOne("SELECT COUNT(*) FROM inventory_stock_movement WHERE type = 'receipt' AND reference = ?", [$key]), $message);
            $this->assertInvariant([$variant], $message);
        }
    }

    /**
     * The same key sent for two variants at once: one variant gets the receipt, every request of the other is
     * refused as a reused key (by the history once the receipt committed, or by the unique index when both wrote at
     * the same time), never with a database error.
     */
    public function testC4TheSameReceiptKeyForTwoVariantsAtOnceIsReceivedIntoOneOfThem(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $a = $this->catalogVariant();
            $b = $this->catalogVariant();
            $key = $this->receiptKey('c4b');
            $commands = [];
            for ($i = 0; $i < 10; ++$i) {
                $commands[] = ReceiveStock::byStaff(0 === $i % 2 ? $a : $b, Warehouse::MAIN_ID, 5, $key, null, 'sub-1', 'Wanda Magazyn');
            }

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'C4 two variants round '.$round;
            self::assertSame([ReceiptKeyReused::class => 5, Outcome::SUCCESS => 5], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            $winner = $this->control->fetchOne("SELECT variant_id FROM inventory_stock_movement WHERE type = 'receipt' AND reference = ?", [$key]);
            self::assertContains($winner, [$a, $b], $message);
            $loser = $a === $winner ? $b : $a;
            foreach ($commands as $index => $command) {
                self::assertSame($winner === $command->variantId ? Outcome::SUCCESS : ReceiptKeyReused::class, $outcomes[$index]->kind, $message);
            }
            self::assertSame(['physical' => 5, 'reserved' => 0, 'version' => 1], $this->stockRow((string) $winner), $message);
            self::assertFalse($this->control->fetchOne('SELECT 1 FROM inventory_stock_item WHERE variant_id = ?', [$loser]), $message);
            $this->assertInvariant([(string) $winner], $message);
        }
    }

    /**
     * Corrections down, based on the version the staff member saw, at the same time as reservations of the variant:
     * at most one correction is saved, never below what is reserved at that moment, and every state in the history
     * keeps physical ≥ reserved ≥ 0.
     */
    public function testC6CorrectionsDownAtTheSameTimeAsReservationsNeverGoBelowTheReservedStock(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->catalogVariant();
            $this->stock($variant, 10);
            $base = $this->reservationKey('c6-base');
            self::assertSame([Outcome::SUCCESS => 1], self::kinds(ConcurrentCommands::run($this->control, [new ReserveStock($base, [new ReserveStockLine($variant, 4)])])));
            $version = $this->stockRow($variant)['version'];
            $commands = [];
            foreach ([6, 5, 3, 2] as $counted) {
                $commands[] = CorrectStock::byStaff($variant, Warehouse::MAIN_ID, $counted, $version, 'inventory_count', null, 'sub-1', 'Wanda Magazyn');
            }
            for ($i = 0; $i < 6; ++$i) {
                $commands[] = new ReserveStock($this->reservationKey('c6'), [new ReserveStockLine($variant, 1)]);
            }

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'C6 round '.$round;
            $corrections = \array_slice($outcomes, 0, 4);
            $reservations = \array_slice($outcomes, 4);
            foreach ($corrections as $index => $outcome) {
                $allowed = $index < 2
                    ? [Outcome::SUCCESS, StockModifiedConcurrently::class, CorrectionBelowReserved::class]
                    // Counting less than the 4 units reserved before the round is never saved.
                    : [StockModifiedConcurrently::class, CorrectionBelowReserved::class];
                self::assertContains($outcome->kind, $allowed, $message.': '.$outcome->message);
            }
            foreach ($reservations as $outcome) {
                self::assertContains($outcome->kind, [Outcome::SUCCESS, InsufficientStock::class], $message.': '.$outcome->message);
            }
            self::assertLessThanOrEqual(1, self::kinds($corrections)[Outcome::SUCCESS] ?? 0, $message);

            $row = $this->stockRow($variant);
            self::assertSame(4 + (self::kinds($reservations)[Outcome::SUCCESS] ?? 0), $row['reserved'], $message);
            self::assertSame(self::kinds($corrections)[Outcome::SUCCESS] ?? 0, $this->movementCount($variant, 'correction'), $message);
            $this->assertEveryStateInTheHistoryKeepsTheInvariant($variant, $message);
            $this->assertInvariant([$variant], $message);
        }
    }

    /**
     * Corrections of different warehouses of one variant, based on the version the staff member saw, at the same time
     * as reservations of it: at most one correction per version is saved, the sum never goes below what is reserved.
     */
    public function testC7CorrectionsOfDifferentWarehousesAtTheSameTimeAsReservationsSaveAtMostOne(): void
    {
        $other = $this->warehouse(2);
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->catalogVariant();
            StockFixture::stock($this->control, 10, variantId: $variant, warehouses: [Warehouse::MAIN_ID => 6, $other => 4]);
            self::assertSame([Outcome::SUCCESS => 1], self::kinds(ConcurrentCommands::run($this->control, [new ReserveStock($this->reservationKey('c7-base'), [new ReserveStockLine($variant, 4)])])));
            $version = $this->stockRow($variant)['version'];
            $commands = [
                CorrectStock::byStaff($variant, Warehouse::MAIN_ID, 3, $version, 'inventory_count', null, 'sub-1', 'Wanda Magazyn'),
                CorrectStock::byStaff($variant, $other, 1, $version, 'inventory_count', null, 'sub-2', 'Wiesław Magazyn'),
                CorrectStock::byStaff($variant, Warehouse::MAIN_ID, 0, $version, 'damage', null, 'sub-1', 'Wanda Magazyn'),
                CorrectStock::byStaff($variant, $other, 0, $version, 'damage', null, 'sub-2', 'Wiesław Magazyn'),
            ];
            for ($i = 0; $i < 6; ++$i) {
                $commands[] = new ReserveStock($this->reservationKey('c7'), [new ReserveStockLine($variant, 1)]);
            }

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'C7 round '.$round;
            $corrections = \array_slice($outcomes, 0, 4);
            $reservations = \array_slice($outcomes, 4);
            foreach ($corrections as $outcome) {
                self::assertContains($outcome->kind, [Outcome::SUCCESS, StockModifiedConcurrently::class, CorrectionBelowReserved::class], $message.': '.$outcome->message);
            }
            foreach ($reservations as $outcome) {
                self::assertContains($outcome->kind, [Outcome::SUCCESS, InsufficientStock::class], $message.': '.$outcome->message);
            }
            self::assertLessThanOrEqual(1, self::kinds($corrections)[Outcome::SUCCESS] ?? 0, $message);
            self::assertSame(4 + (self::kinds($reservations)[Outcome::SUCCESS] ?? 0), $this->stockRow($variant)['reserved'], $message);
            self::assertSame(self::kinds($corrections)[Outcome::SUCCESS] ?? 0, $this->movementCount($variant, 'correction'), $message);
            $this->assertEveryStateInTheHistoryKeepsTheInvariant($variant, $message);
            $this->assertInvariant([$variant], $message);
        }
    }

    /**
     * Receipts into different warehouses at the same time as commits and releases of reservations of the same
     * variants: no deadlock, every command succeeds, and the warehouses keep the sums.
     */
    public function testC8ReceiptsIntoDifferentWarehousesAtTheSameTimeAsCommitsAndReleasesNeverDeadlock(): void
    {
        $second = $this->warehouse(2);
        $third = $this->warehouse(3);
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $a = $this->catalogVariant();
            $b = $this->catalogVariant();
            StockFixture::stock($this->control, 6, variantId: $a, warehouses: [Warehouse::MAIN_ID => 3, $second => 3]);
            StockFixture::stock($this->control, 6, variantId: $b, warehouses: [$second => 2, $third => 4]);
            $keys = [];
            for ($i = 0; $i < 4; ++$i) {
                $keys[] = $key = $this->reservationKey('c8');
                $lines = 0 === $i % 2 ? [new ReserveStockLine($a, 1), new ReserveStockLine($b, 1)] : [new ReserveStockLine($b, 1), new ReserveStockLine($a, 1)];
                self::assertSame([Outcome::SUCCESS => 1], self::kinds(ConcurrentCommands::run($this->control, [new ReserveStock($key, $lines)])));
            }
            // Each commit takes the unit of a from the main warehouse and the unit of b from the second, as the plan shows.
            $picking = [new PickedUnits($a, Warehouse::MAIN_ID, 1), new PickedUnits($b, $second, 1)];
            $commands = [new CommitReservation($keys[0], $picking), new CommitReservation($keys[1], $picking), new ReleaseReservation($keys[2]), new ReleaseReservation($keys[3])];
            foreach ([[$a, $third], [$a, Warehouse::MAIN_ID], [$b, Warehouse::MAIN_ID], [$b, $second], [$a, $second], [$b, $third]] as [$variant, $warehouse]) {
                $commands[] = ReceiveStock::byStaff($variant, $warehouse, 2, $this->receiptKey('c8'), null, 'sub-1', 'Wanda Magazyn');
            }

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'C8 round '.$round;
            self::assertSame([Outcome::SUCCESS => 10], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            foreach ([$a, $b] as $variant) {
                self::assertSame(['physical' => 6 - 2 + 6, 'reserved' => 0], array_intersect_key($this->stockRow($variant), ['physical' => 0, 'reserved' => 0]), $message);
            }
            $this->assertInvariant([$a, $b], $message);
        }
    }

    /**
     * @param list<string> $variantIds
     */
    private function assertInvariant(array $variantIds, string $message): void
    {
        foreach ($variantIds as $id) {
            $row = $this->stockRow($id);
            $activeLines = $this->control->fetchOne(
                "SELECT COALESCE(SUM(l.quantity), 0) FROM inventory_reservation_line l JOIN inventory_reservation r ON r.reservation_key = l.reservation_key WHERE l.variant_id = ? AND r.status = 'active'",
                [$id],
            );
            $physicalDeltas = $this->control->fetchOne('SELECT COALESCE(SUM(physical_delta), 0) FROM inventory_stock_movement WHERE variant_id = ?', [$id]);

            self::assertSame($activeLines, $row['reserved'], $message.': reserved = the lines of the active reservations');
            self::assertSame($physicalDeltas, $row['physical'], $message.': physical = the physical deltas of the history');
            self::assertGreaterThanOrEqual(0, $row['physical'] - $row['reserved'], $message.': available ≥ 0');
            $warehouses = $this->control->fetchAssociative('SELECT COALESCE(SUM(physical), 0) AS units, COALESCE(MIN(physical), 0) AS least FROM inventory_warehouse_stock WHERE variant_id = ?', [$id]);
            self::assertIsArray($warehouses);
            self::assertSame($row['physical'], $warehouses['units'], $message.': the warehouses sum up to physical (S1)');
            self::assertGreaterThanOrEqual(0, $warehouses['least'], $message.': no warehouse is negative');
        }
    }

    private function assertEveryStateInTheHistoryKeepsTheInvariant(string $variantId, string $message): void
    {
        $broken = $this->control->fetchOne(
            'SELECT COUNT(*) FROM inventory_stock_movement WHERE variant_id = ? AND NOT (reserved_after >= 0 AND physical_after >= reserved_after)',
            [$variantId],
        );

        self::assertSame(0, $broken, $message.': physical ≥ reserved ≥ 0 after every operation');
    }

    /**
     * @param list<Outcome> $outcomes
     *
     * @return array<string, int> outcome kind => count, by kind
     */
    private static function kinds(array $outcomes): array
    {
        $kinds = array_count_values(array_map(static fn (Outcome $o): string => $o->kind, $outcomes));
        ksort($kinds);

        return $kinds;
    }

    /**
     * @param list<Outcome> $outcomes
     *
     * @return array<int, int> repeated (0 or 1) => count
     */
    private static function repeats(array $outcomes): array
    {
        $repeats = array_count_values(array_map(static fn (Outcome $o): int => match ($o->result['repeated'] ?? null) {
            true => 1,
            false => 0,
            default => -1,
        }, $outcomes));
        ksort($repeats);

        return $repeats;
    }

    /**
     * @param list<Outcome> $outcomes
     */
    private static function messages(array $outcomes): string
    {
        return implode(' | ', array_filter(array_map(static fn (Outcome $o): ?string => $o->message, $outcomes)));
    }

    /**
     * @return string the id of the default variant of a new Catalog product (never the id of the product)
     */
    private function catalogVariant(): string
    {
        $catalogProductId = CatalogFixture::product($this->control);
        $this->committedCatalogProductIds[] = $catalogProductId;
        $variantId = CatalogFixture::defaultVariant($this->control, $catalogProductId);
        self::assertNotSame($catalogProductId, $variantId);
        $this->committedVariantIds[] = $variantId;

        return $variantId;
    }

    /**
     * @return string the id of a new warehouse, deleted after the test
     */
    private function warehouse(int $priority): string
    {
        $id = (string) Uuid::v7();
        $this->control->executeStatement(
            'INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, ?, 1)',
            [$id, 'C-'.strtoupper(bin2hex(random_bytes(6))), 'Magazyn testu', $priority],
        );
        $this->committedWarehouseIds[] = $id;

        return $id;
    }

    private function stock(string $variantId, int $physical): void
    {
        StockFixture::stock($this->control, $physical, variantId: $variantId);
    }

    private function receiptKey(string $scenario): string
    {
        return $scenario.':'.Uuid::v7()->toRfc4122();
    }

    private function reservationKey(string $scenario): string
    {
        $key = $scenario.':'.Uuid::v7()->toRfc4122();
        $this->committedReservationKeys[] = $key;

        return $key;
    }

    /**
     * @return array{physical: int, reserved: int, version: int}
     */
    private function stockRow(string $variantId): array
    {
        $row = $this->control->fetchAssociative('SELECT physical, reserved, version FROM inventory_stock_item WHERE variant_id = ?', [$variantId]);
        \assert(\is_array($row) && \is_int($row['physical']) && \is_int($row['reserved']) && \is_int($row['version']));

        return ['physical' => $row['physical'], 'reserved' => $row['reserved'], 'version' => $row['version']];
    }

    private function movementCount(string $variantId, string $type): int
    {
        $count = $this->control->fetchOne('SELECT COUNT(*) FROM inventory_stock_movement WHERE variant_id = ? AND type = ?', [$variantId, $type]);
        \assert(\is_int($count));

        return $count;
    }
}

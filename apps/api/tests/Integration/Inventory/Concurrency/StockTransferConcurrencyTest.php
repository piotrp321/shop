<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Concurrency;

use App\Inventory\Application\Command\ChangeStockTransferStatus;
use App\Inventory\Application\Command\CreateStockTransfer;
use App\Inventory\Application\Command\InsufficientStock;
use App\Inventory\Application\Command\ReserveStock;
use App\Inventory\Application\Command\ReserveStockLine;
use App\Inventory\Domain\Transfer\StockTransferModifiedConcurrently;
use App\Inventory\Domain\Transfer\TransferShortage;
use App\Inventory\Domain\Transfer\TransferStateConflict;
use App\Inventory\Domain\Transfer\TransferTransition;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Integration\Inventory\CatalogFixture;
use App\Tests\Integration\Inventory\IndependentConnections;
use App\Tests\Integration\Inventory\StockFixture;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Scenarios K1–K3 and T4 of docs/features/stock-transfers/spec.md ("Współbieżność") on PostgreSQL: every participant
 * is a process of its own dispatching on command.bus (see ConcurrentCommands), all start at once. Each scenario runs 5
 * rounds on fresh Catalog variants. After every round (K1) reserved is the sum of the active reservations, physical is
 * the sum of the physical deltas of the history, the warehouses sum up to physical, none is negative, nothing available
 * is negative, and the transfer movements match the statuses of the transfers. The rows commit, so they are deleted
 * after the test.
 */
final class StockTransferConcurrencyTest extends KernelTestCase
{
    use IndependentConnections;

    private const int ROUNDS = 5;

    private Connection $control;
    /** @var list<string> */
    private array $transferIds = [];

    protected function setUp(): void
    {
        $this->control = $this->independentConnection();
    }

    protected function tearDown(): void
    {
        // Before the warehouses the transfers name are deleted (IndependentConnections).
        if ([] !== $this->transferIds) {
            $this->control->executeStatement('DELETE FROM inventory_stock_transfer_line WHERE transfer_id IN (?)', [$this->transferIds], [ArrayParameterType::STRING]);
            $this->control->executeStatement('DELETE FROM inventory_stock_transfer WHERE id IN (?)', [$this->transferIds], [ArrayParameterType::STRING]);
            $this->transferIds = [];
        }
        parent::tearDown();
    }

    /**
     * T4: the same creation sent ten times at once makes one transfer; every request answers it.
     */
    public function testT4TheSameCreationTenTimesAtOnceCreatesOneTransfer(): void
    {
        $destination = $this->warehouse();
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->catalogVariant();
            $key = 'k4:'.Uuid::v7();
            $commands = [];
            for ($i = 0; $i < 10; ++$i) {
                $commands[] = $this->creation($key, $destination, [$variant => 2]);
            }

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'T4 round '.$round;
            self::assertSame([Outcome::SUCCESS => 10], self::kinds($outcomes), $message.': '.self::messages($outcomes));
            $ids = array_unique(array_map(static fn (Outcome $o): string => (string) json_encode($o->result['transferId'] ?? null), $outcomes));
            self::assertCount(1, $ids, $message);
            $stored = $this->control->fetchFirstColumn('SELECT id FROM inventory_stock_transfer WHERE idempotency_key = ?', [$key]);
            self::assertSame(array_map(static fn (mixed $id): string => (string) json_encode($id), $stored), array_values($ids), $message);
            array_push($this->transferIds, ...array_map(static fn (CreateStockTransfer $c): string => $c->transferId, $commands));
        }
    }

    /**
     * K2: dispatches of three transfers from the main warehouse at the same time as reservations of the variant: the
     * dispatches never take units that a reservation holds, and no reservation gets units that left the shelf.
     */
    public function testK2DispatchesAtTheSameTimeAsReservationsNeverTakeReservedUnits(): void
    {
        $destination = $this->warehouse();
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->catalogVariant();
            StockFixture::stock($this->control, 8, variantId: $variant, warehouses: [Warehouse::MAIN_ID => 6, $destination => 2]);
            $transfers = [$this->created($destination, [$variant => 3]), $this->created($destination, [$variant => 3]), $this->created($destination, [$variant => 2])];
            $commands = array_map(fn (string $id): ChangeStockTransferStatus => $this->change($id, TransferTransition::Dispatch, 1), $transfers);
            for ($i = 0; $i < 5; ++$i) {
                $commands[] = new ReserveStock($this->reservationKey('k2'), [new ReserveStockLine($variant, 1)]);
            }

            $outcomes = ConcurrentCommands::run($this->control, $commands);

            $message = 'K2 round '.$round;
            $dispatches = \array_slice($outcomes, 0, 3);
            $reservations = \array_slice($outcomes, 3);
            foreach ($dispatches as $outcome) {
                self::assertContains($outcome->kind, [Outcome::SUCCESS, TransferShortage::class], $message.': '.$outcome->message);
            }
            foreach ($reservations as $outcome) {
                self::assertContains($outcome->kind, [Outcome::SUCCESS, InsufficientStock::class], $message.': '.$outcome->message);
            }
            $dispatched = 0;
            foreach ($dispatches as $index => $outcome) {
                $dispatched += Outcome::SUCCESS === $outcome->kind ? [3, 3, 2][$index] : 0;
            }
            $row = $this->stockRow($variant);
            self::assertSame(8 - $dispatched, $row['physical'], $message);
            self::assertSame(self::kinds($reservations)[Outcome::SUCCESS] ?? 0, $row['reserved'], $message);
            self::assertGreaterThan(0, $dispatched + $row['reserved'], $message.': something was taken');
            $this->assertInvariant($variant, $transfers, $message);
        }
    }

    /**
     * K3: a dispatch and a cancellation of the same created transfer, and then a receipt and a cancellation of the
     * same transfer in transit, each pair at once and based on the same version: exactly one of each pair is saved,
     * and the units are where its status says.
     */
    public function testK3TwoTransitionsOfTheSameTransferAtOnceSaveExactlyOne(): void
    {
        $destination = $this->warehouse();
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $variant = $this->catalogVariant();
            StockFixture::stock($this->control, 5, variantId: $variant);
            $created = $this->created($destination, [$variant => 4]);
            $inTransit = $this->created($destination, [$variant => 1]);
            self::assertSame([Outcome::SUCCESS => 1], self::kinds(ConcurrentCommands::run($this->control, [$this->change($inTransit, TransferTransition::Dispatch, 1)])));

            $outcomes = ConcurrentCommands::run($this->control, [
                $this->change($created, TransferTransition::Dispatch, 1),
                $this->change($created, TransferTransition::Cancel, 1),
                $this->change($inTransit, TransferTransition::Receive, 2),
                $this->change($inTransit, TransferTransition::Cancel, 2),
            ]);

            $message = 'K3 round '.$round;
            foreach ([\array_slice($outcomes, 0, 2), \array_slice($outcomes, 2)] as $pair) {
                self::assertSame(1, self::kinds($pair)[Outcome::SUCCESS] ?? 0, $message.': '.self::messages($outcomes));
                foreach ($pair as $outcome) {
                    self::assertContains($outcome->kind, [Outcome::SUCCESS, StockTransferModifiedConcurrently::class, TransferStateConflict::class], $message.': '.$outcome->message);
                }
            }
            self::assertSame(3, $this->control->fetchOne('SELECT version FROM inventory_stock_transfer WHERE id = ?', [$inTransit]), $message);
            $this->assertInvariant($variant, [$created, $inTransit], $message);
        }
    }

    /**
     * K1, and the transfer movements of the variant against the statuses of the transfers.
     *
     * @param list<string> $transferIds
     */
    private function assertInvariant(string $variantId, array $transferIds, string $message): void
    {
        $row = $this->stockRow($variantId);
        $activeLines = $this->control->fetchOne(
            "SELECT COALESCE(SUM(l.quantity), 0) FROM inventory_reservation_line l JOIN inventory_reservation r ON r.reservation_key = l.reservation_key WHERE l.variant_id = ? AND r.status = 'active'",
            [$variantId],
        );
        self::assertSame($activeLines, $row['reserved'], $message.': reserved = the lines of the active reservations');
        self::assertSame($this->control->fetchOne('SELECT COALESCE(SUM(physical_delta), 0) FROM inventory_stock_movement WHERE variant_id = ?', [$variantId]), $row['physical'], $message.': physical = the history');
        self::assertGreaterThanOrEqual(0, $row['physical'] - $row['reserved'], $message.': available ≥ 0');
        $warehouses = $this->control->fetchAssociative('SELECT COALESCE(SUM(physical), 0) AS units, COALESCE(MIN(physical), 0) AS least FROM inventory_warehouse_stock WHERE variant_id = ?', [$variantId]);
        self::assertIsArray($warehouses);
        self::assertSame($row['physical'], $warehouses['units'], $message.': the warehouses sum up to physical');
        self::assertGreaterThanOrEqual(0, $warehouses['least'], $message.': no warehouse is negative');

        foreach ($transferIds as $id) {
            $transfer = $this->control->fetchAssociative('SELECT number, status, dispatched_at FROM inventory_stock_transfer WHERE id = ?', [$id]);
            self::assertIsArray($transfer);
            \assert(\is_int($transfer['number']) && \is_string($transfer['status']));
            $quantity = $this->control->fetchOne('SELECT quantity FROM inventory_stock_transfer_line WHERE transfer_id = ? AND variant_id = ?', [$id, $variantId]);
            \assert(\is_int($quantity));
            $movements = $this->control->fetchAllAssociative(
                'SELECT type, physical_delta FROM inventory_stock_movement WHERE variant_id = ? AND reference = ? ORDER BY id',
                [$variantId, \sprintf('MM-%06d', $transfer['number'])],
            );
            $expected = match ($transfer['status']) {
                'created' => [],
                'in_transit' => [['type' => 'transfer_out', 'physical_delta' => -$quantity]],
                'received', 'cancelled' => null === $transfer['dispatched_at'] ? [] : [['type' => 'transfer_out', 'physical_delta' => -$quantity], ['type' => 'transfer_in', 'physical_delta' => $quantity]],
                default => self::fail('Unknown status.'),
            };
            self::assertSame($expected, $movements, $message.': the movements of '.$transfer['status']);
        }
    }

    /**
     * @param array<string, int> $lines
     */
    private function creation(string $key, string $destination, array $lines): CreateStockTransfer
    {
        return new CreateStockTransfer(
            (string) Uuid::v7(),
            $key,
            Warehouse::MAIN_ID,
            $destination,
            array_map(static fn (string $variant, int $quantity): array => ['variantId' => $variant, 'quantity' => $quantity], array_keys($lines), $lines),
            null,
            'Wanda Magazyn',
        );
    }

    /**
     * @param array<string, int> $lines
     *
     * @return string the id of a created transfer
     */
    private function created(string $destination, array $lines): string
    {
        $command = $this->creation('k:'.Uuid::v7(), $destination, $lines);
        $outcomes = ConcurrentCommands::run($this->control, [$command]);
        self::assertSame([Outcome::SUCCESS => 1], self::kinds($outcomes), self::messages($outcomes));
        $this->transferIds[] = $command->transferId;

        return $command->transferId;
    }

    private function change(string $transferId, TransferTransition $transition, int $version): ChangeStockTransferStatus
    {
        return new ChangeStockTransferStatus($transferId, $transition, $version, 'sub-1', 'Wanda Magazyn');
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
     */
    private static function messages(array $outcomes): string
    {
        return implode(' | ', array_filter(array_map(static fn (Outcome $o): ?string => $o->message, $outcomes)));
    }

    private function catalogVariant(): string
    {
        $productId = CatalogFixture::product($this->control);
        $this->committedCatalogProductIds[] = $productId;
        $variantId = CatalogFixture::defaultVariant($this->control, $productId);
        $this->committedVariantIds[] = $variantId;

        return $variantId;
    }

    private function warehouse(): string
    {
        $id = (string) Uuid::v7();
        $this->control->executeStatement(
            'INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, 2, 1)',
            [$id, 'K-'.strtoupper(bin2hex(random_bytes(6))), 'Magazyn testu'],
        );
        $this->committedWarehouseIds[] = $id;

        return $id;
    }

    private function reservationKey(string $scenario): string
    {
        $key = $scenario.':'.Uuid::v7()->toRfc4122();
        $this->committedReservationKeys[] = $key;

        return $key;
    }

    /**
     * @return array{physical: int, reserved: int}
     */
    private function stockRow(string $variantId): array
    {
        $row = $this->control->fetchAssociative('SELECT physical, reserved FROM inventory_stock_item WHERE variant_id = ?', [$variantId]);
        \assert(\is_array($row) && \is_int($row['physical']) && \is_int($row['reserved']));

        return ['physical' => $row['physical'], 'reserved' => $row['reserved']];
    }
}

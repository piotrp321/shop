<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * Units of variants moved from one warehouse to another (docs/features/stock-transfers/spec.md). The transfer decides
 * its transitions; the stock of its lines is changed by the application handler in the same transaction (see
 * StockItem::transferOut() and transferIn()), as for a reservation.
 *
 * The version counts the saved transitions, so a transition from the panel is checked against the version of its
 * view. The idempotency key of the creation belongs to the transfer forever.
 */
final class StockTransfer
{
    public const int MAX_LINES = 1000;
    public const int MAX_QUANTITY = StockItem::MAX_PHYSICAL;

    /**
     * @param list<TransferLine>               $lines ordered by variant id
     * @param array<string, TransferStep|null> $steps by status value
     */
    private function __construct(
        private readonly string $id,
        private readonly string $idempotencyKey,
        private readonly WarehouseId $source,
        private readonly WarehouseId $destination,
        private readonly array $lines,
        private readonly StockNote $note,
        private TransferStatus $status,
        private int $version,
        private array $steps,
        private readonly ?int $number = null,
    ) {
    }

    /**
     * @param list<TransferLine> $lines in any order
     *
     * @throws \InvalidArgumentException for the same warehouse twice, no lines or more than 1000, a repeated variant
     *                                   or a quantity out of 1 to 1 000 000 (the request validated them already)
     */
    public static function create(string $id, string $idempotencyKey, WarehouseId $source, WarehouseId $destination, array $lines, StockNote $note, TransferStep $step): self
    {
        if ($source->equals($destination)) {
            throw new \InvalidArgumentException('A transfer needs two different warehouses.');
        }
        if ([] === $lines || \count($lines) > self::MAX_LINES) {
            throw new \InvalidArgumentException('A transfer has 1 to 1000 lines.');
        }
        foreach ($lines as $line) {
            if ($line->quantity < 1 || $line->quantity > self::MAX_QUANTITY) {
                throw new \InvalidArgumentException('A transfer line moves 1 to 1 000 000 units.');
            }
        }

        return new self($id, $idempotencyKey, $source, $destination, self::ordered($lines), $note, TransferStatus::Created, 1, [TransferStatus::Created->value => $step]);
    }

    /**
     * @param list<TransferLine>               $lines
     * @param array<string, TransferStep|null> $steps
     */
    public static function reconstitute(string $id, int $number, string $idempotencyKey, WarehouseId $source, WarehouseId $destination, array $lines, StockNote $note, TransferStatus $status, int $version, array $steps): self
    {
        return new self($id, $idempotencyKey, $source, $destination, self::ordered($lines), $note, $status, $version, $steps, $number);
    }

    /**
     * @throws TransferStateConflict unless the transfer is created
     */
    public function dispatch(TransferStep $step): void
    {
        $this->move(TransferTransition::Dispatch, TransferStatus::Created, TransferStatus::InTransit, $step);
    }

    /**
     * @throws TransferStateConflict unless the transfer is in transit
     */
    public function receive(TransferStep $step): void
    {
        $this->move(TransferTransition::Receive, TransferStatus::InTransit, TransferStatus::Received, $step);
    }

    /**
     * @return bool whether the units were in transit, so they come back into the source warehouse
     *
     * @throws TransferStateConflict when the transfer is received or cancelled
     */
    public function cancel(TransferStep $step): bool
    {
        $inTransit = TransferStatus::InTransit === $this->status;
        if (!$inTransit && TransferStatus::Created !== $this->status) {
            throw new TransferStateConflict(TransferTransition::Cancel);
        }
        $this->status = TransferStatus::Cancelled;
        $this->steps[TransferStatus::Cancelled->value] = $step;
        ++$this->version;

        return $inTransit;
    }

    /**
     * Whether a creation sent again with the key asks for this transfer: the same warehouses, lines and note.
     *
     * @param list<array{variantId: string, quantity: int}> $lines
     */
    public function isRequestOf(WarehouseId $source, WarehouseId $destination, array $lines, StockNote $note): bool
    {
        $asked = [];
        foreach ($lines as $line) {
            $asked[strtolower($line['variantId'])] = $line['quantity'];
        }
        ksort($asked, \SORT_STRING);
        $own = [];
        foreach ($this->lines as $line) {
            $own[$line->variantId->toString()] = $line->quantity;
        }

        return $this->source->equals($source) && $this->destination->equals($destination) && $asked === $own && $note->matchesStored($this->note->toNullableString());
    }

    /**
     * The number of a stored transfer as staff reads it (`MM-000123`), also the reference of its stock movements.
     */
    public function reference(): string
    {
        return self::referenceOf($this->number ?? throw new \LogicException('A transfer gets its number when it is stored.'));
    }

    public static function referenceOf(int $number): string
    {
        return \sprintf('MM-%06d', $number);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function idempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function source(): WarehouseId
    {
        return $this->source;
    }

    public function destination(): WarehouseId
    {
        return $this->destination;
    }

    /**
     * @return list<TransferLine> ordered by variant id
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function note(): StockNote
    {
        return $this->note;
    }

    public function status(): TransferStatus
    {
        return $this->status;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function step(TransferStatus $status): ?TransferStep
    {
        return $this->steps[$status->value] ?? null;
    }

    public function totalQuantity(): int
    {
        return array_sum(array_map(static fn (TransferLine $line): int => $line->quantity, $this->lines));
    }

    private function move(TransferTransition $transition, TransferStatus $from, TransferStatus $to, TransferStep $step): void
    {
        if ($from !== $this->status) {
            throw new TransferStateConflict($transition);
        }
        $this->status = $to;
        $this->steps[$to->value] = $step;
        ++$this->version;
    }

    /**
     * @param list<TransferLine> $lines
     *
     * @return list<TransferLine>
     */
    private static function ordered(array $lines): array
    {
        $byVariant = [];
        foreach ($lines as $line) {
            $id = $line->variantId->toString();
            if (isset($byVariant[$id])) {
                throw new \InvalidArgumentException('A transfer has a variant once.');
            }
            $byVariant[$id] = $line;
        }
        ksort($byVariant, \SORT_STRING);

        return array_values($byVariant);
    }
}

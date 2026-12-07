<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseId;

/**
 * One entry of the stock history: what changed (the deltas), the state right after the change, why (the reason of a
 * correction and the note), the key of the receipt or reservation, who and when. History is only ever appended to.
 */
final readonly class StockMovement
{
    public function __construct(
        private VariantId $variantId,
        private StockMovementType $type,
        private int $physicalDelta,
        private int $reservedDelta,
        private int $physicalAfter,
        private int $reservedAfter,
        private ?string $reason,
        private ?string $note,
        private ?string $reference,
        private StockChangeOrigin $origin,
        private \DateTimeImmutable $occurredAt,
        private ?WarehouseId $warehouseId = null,
    ) {
    }

    /**
     * The warehouse whose physical units the movement changed; null for a reservation and a release, which change no
     * shelf, and for the movements stored before there were warehouses.
     */
    public function warehouseId(): ?WarehouseId
    {
        return $this->warehouseId;
    }

    public function variantId(): VariantId
    {
        return $this->variantId;
    }

    public function type(): StockMovementType
    {
        return $this->type;
    }

    public function physicalDelta(): int
    {
        return $this->physicalDelta;
    }

    public function reservedDelta(): int
    {
        return $this->reservedDelta;
    }

    public function physicalAfter(): int
    {
        return $this->physicalAfter;
    }

    public function reservedAfter(): int
    {
        return $this->reservedAfter;
    }

    /**
     * The reason of a correction; null for every other type.
     */
    public function reason(): ?string
    {
        return $this->reason;
    }

    public function note(): ?string
    {
        return $this->note;
    }

    /**
     * The receipt key or the reservation key.
     */
    public function reference(): ?string
    {
        return $this->reference;
    }

    public function origin(): StockChangeOrigin
    {
        return $this->origin;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /**
     * Whether this is the receipt of the quantity with the note into the variant in the warehouse: a receipt sent again with its key
     * is the same receipt only then. The stored note is compared as the rule of texts reads it (see
     * StockNote::matchesStored()), so a receipt stored before the rule is still answered as a repeat. A receipt stored
     * before the warehouses has no warehouse: it went into the one warehouse the migration made the main one.
     */
    public function isReceiptOf(VariantId $variantId, WarehouseId $warehouseId, int $quantity, StockNote $note): bool
    {
        return StockMovementType::Receipt === $this->type
            && $this->variantId->equals($variantId)
            && ($this->warehouseId ?? WarehouseId::fromString(Warehouse::MAIN_ID))->equals($warehouseId)
            && $quantity === $this->physicalDelta
            && $note->matchesStored($this->note);
    }
}

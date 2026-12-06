<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The goods of a returned order a staff member put back on the stock: when, who, an optional note and how many pieces
 * of each line (a line left out took none). It closes the return; the lines of the order stay as they were placed.
 */
final readonly class ReturnRestock
{
    /**
     * @param array<string, int> $quantities by variant id, in the order of the lines
     */
    private function __construct(
        private \DateTimeImmutable $restockedAt,
        private StaffActor $staff,
        private ?string $note,
        private array $quantities,
    ) {
    }

    /**
     * @param array<string, int> $quantities by variant id, in the order of the lines
     */
    public static function of(\DateTimeImmutable $restockedAt, StaffActor $staff, ?string $note, array $quantities): self
    {
        return new self($restockedAt, $staff, $note, $quantities);
    }

    public function restockedAt(): \DateTimeImmutable
    {
        return $this->restockedAt;
    }

    public function staff(): StaffActor
    {
        return $this->staff;
    }

    public function note(): ?string
    {
        return $this->note;
    }

    /**
     * @return array<string, int> the pieces taken by variant id, only of the lines that took any
     */
    public function quantities(): array
    {
        return $this->quantities;
    }

    public function quantityOf(VariantId $variantId): int
    {
        return $this->quantities[$variantId->toString()] ?? 0;
    }
}

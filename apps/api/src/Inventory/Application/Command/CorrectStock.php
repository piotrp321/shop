<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

/**
 * Sets the physical stock of a variant in a warehouse to what a staff member counted, based on the version of the
 * stock of the variant they saw.
 */
final readonly class CorrectStock
{
    /**
     * @param int      $countedPhysical 0 to 1 000 000 units
     * @param int|null $expectedVersion the version the correction is based on; null when the variant had no stock
     * @param string   $reason          inventory_count, damage, loss or other (other needs a note)
     */
    private function __construct(
        public string $variantId,
        public string $warehouseId,
        public int $countedPhysical,
        public ?int $expectedVersion,
        public string $reason,
        public ?string $note,
        public string $actorId,
        public string $actorName,
        public bool $audited = true,
    ) {
    }

    /**
     * @param string $actorId   the `sub` of the backoffice token
     * @param string $actorName the name of the staff member from the token
     * @param bool   $audited   false for a row of an import: the import has its own entry and the stock its movements
     */
    public static function byStaff(string $variantId, string $warehouseId, int $countedPhysical, ?int $expectedVersion, string $reason, ?string $note, string $actorId, string $actorName, bool $audited = true): self
    {
        return new self($variantId, $warehouseId, $countedPhysical, $expectedVersion, $reason, $note, $actorId, $actorName, $audited);
    }
}

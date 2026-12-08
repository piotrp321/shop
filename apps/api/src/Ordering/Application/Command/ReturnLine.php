<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\VariantId;

/**
 * Pieces of one variant of an order a staff member names: the ones received back (ChangeOrderStatus of a return) or
 * the ones put back on the stock (RestockReturn).
 */
final readonly class ReturnLine
{
    /**
     * @param string $variantId a UUID
     */
    public function __construct(
        public string $variantId,
        public int $quantity,
    ) {
    }

    /**
     * @param list<self>|null $lines
     *
     * @return ($lines is null ? null : list<ReturnedQuantity>)
     */
    public static function quantities(?array $lines): ?array
    {
        return null === $lines ? null : array_map(static fn (self $line): ReturnedQuantity => new ReturnedQuantity(VariantId::fromString($line->variantId), $line->quantity), $lines);
    }
}

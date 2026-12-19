<?php

declare(strict_types=1);

namespace App\Cart\Application\Port;

use App\Cart\Domain\VariantId;

/**
 * The authoritative available units and their level (Inventory, read in the process). They limit additions and
 * increases; they are not a reservation.
 */
interface StockAvailability
{
    /** The most variants of one of(). */
    public const int MAX_STOCKED_VARIANTS = 4800;

    /**
     * One read for all the variants; every variant has an answer (none stored: no unit, out of stock).
     *
     * @param list<VariantId> $ids 0 to MAX_STOCKED_VARIANTS distinct ids (the lines of a cart, or the variants of a page of the list)
     *
     * @return list<VariantAvailability>
     */
    public function of(array $ids): array;
}

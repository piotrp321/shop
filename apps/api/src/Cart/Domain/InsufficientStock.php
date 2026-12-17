<?php

declare(strict_types=1);

namespace App\Cart\Domain;

use App\Shared\Domain\Exception\Conflict;

/**
 * The quantity would exceed the available units. The message tells the limit: the available units (at least one, as no
 * unit at all is ProductNotPurchasable), so the customer knows what quantity can be bought.
 */
final class InsufficientStock extends \DomainException implements Conflict
{
    public function __construct(int $available)
    {
        parent::__construct(\sprintf('Możesz kupić najwyżej %d szt. tego produktu.', $available));
    }
}

<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Command\ReturnLine;

/**
 * The refund a return of the given pieces of an order would make, before a staff member registers it (F8 of
 * docs/features/invoicing/spec.md).
 */
final readonly class QuoteReturn
{
    /**
     * @param string                $orderId a UUID; anything else is an unknown order
     * @param list<ReturnLine>|null $lines   the returned pieces, null for the whole order
     */
    public function __construct(
        public string $orderId,
        public ?array $lines,
    ) {
    }
}

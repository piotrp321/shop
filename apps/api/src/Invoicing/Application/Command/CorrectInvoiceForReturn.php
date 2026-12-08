<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * Correct the current invoice of a returned order by its return (F9, D7), unless the order has a correction of its
 * return already; a returned order without documents gets its invoice first.
 */
final readonly class CorrectInvoiceForReturn
{
    public function __construct(public string $orderId)
    {
    }
}

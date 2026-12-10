<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\InvoiceLine;

/**
 * A return of an order: its number among the returns of the order (from 1, in the order they were registered), the
 * returned pieces as lines (their part of the refund as the gross, the rest of their units as the discount), with the
 * delivery lines when it came back with this return, and its refund.
 */
final readonly class InvoicedReturn
{
    /**
     * @param list<InvoiceLine> $lines
     */
    public function __construct(public int $sequence, public array $lines, public int $refundGross)
    {
    }
}

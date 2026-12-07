<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

/**
 * The locks of the documents (docs/features/invoicing/spec.md, "Blokady"), held until the transaction ends: first the
 * order, then the series it numbers in, in alphabetical order, so two transactions never wait for each other in a
 * cycle.
 */
interface InvoiceLocks
{
    public function lockOrder(string $orderId): void;

    /**
     * @param list<string> $series
     */
    public function lockSeries(array $series): void;
}

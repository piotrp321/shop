<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

/**
 * The id of an order by its number, for the search of the invoice list of the panel (docs/features/invoicing/spec.md,
 * "Indeksy": the list finds the documents of an order by its id).
 */
interface OrderIds
{
    /**
     * @param string $number an order number as the customer sees it, e.g. R-100001
     *
     * @return string|null null for an unknown number
     */
    public function idOf(string $number): ?string;
}

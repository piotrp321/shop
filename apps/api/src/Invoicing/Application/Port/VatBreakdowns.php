<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\RateSummary;

/**
 * Net and VAT of gross sums by rate, by the formula of Pricing (D6).
 */
interface VatBreakdowns
{
    /**
     * @param array<int, int> $grossByRate gross in grosze by rate in basis points
     *
     * @return list<RateSummary> one per rate, in the order given
     */
    public function summarize(array $grossByRate): array;
}

<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * Net and VAT of gross sums in PLN, each at its rate, by the one formula of Pricing (PriceBreakdown::ofSummaryGross):
 * the summary of an invoice by rate (docs/features/invoicing/spec.md, D6). The answer is a list of GrossBreakdown in
 * the order of the sums.
 */
final readonly class BreakDownGross
{
    /**
     * @param list<GrossAtRate> $sums
     */
    public function __construct(public array $sums)
    {
    }
}

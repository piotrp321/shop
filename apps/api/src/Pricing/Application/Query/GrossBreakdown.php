<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * A gross sum at a rate split into net and VAT (net + vat = gross).
 */
final readonly class GrossBreakdown
{
    public function __construct(public int $rateBp, public int $gross, public int $net, public int $vat)
    {
    }
}

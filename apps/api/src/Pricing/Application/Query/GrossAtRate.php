<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * A gross sum in grosze (0 to 10 billion złoty) at a VAT rate in basis points (0 to 10000).
 */
final readonly class GrossAtRate
{
    public function __construct(public int $rateBp, public int $gross)
    {
    }
}

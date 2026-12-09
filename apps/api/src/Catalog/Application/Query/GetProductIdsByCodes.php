<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The products of up to 1000 codes, e.g. of the units of a CSV import of products. A code is given as stored: after the
 * rule of CodeText. The result maps a code to the id of its product; a code no product has is left out.
 */
final readonly class GetProductIdsByCodes
{
    public const int MAX_CODES = 1000;

    /**
     * @param list<string> $codes
     */
    public function __construct(public array $codes)
    {
    }
}

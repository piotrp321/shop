<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The variants of up to 1000 SKUs, of drafts too, e.g. for the rows of a CSV import of prices or stock. A SKU is given
 * as stored: after the rule of CodeText.
 */
final readonly class GetVariantIdsBySku
{
    public const int MAX_SKUS = 1000;

    /**
     * @param list<string> $skus
     */
    public function __construct(public array $skus)
    {
    }
}

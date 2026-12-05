<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * GetVariant for many variants with one read: the product and the tax class of every variant that exists, by its id
 * in lowercase. A batch of events asks it once instead of once per event.
 */
final readonly class GetVariants
{
    public const int MAX_VARIANTS = 1000;

    /**
     * @param list<string> $variantIds UUIDs, case-insensitive, at most MAX_VARIANTS; repeated ids are read once
     */
    public function __construct(public array $variantIds)
    {
    }
}

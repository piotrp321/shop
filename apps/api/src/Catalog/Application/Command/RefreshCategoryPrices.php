<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * Starts a price refresh of the products of a category subtree: the prices of a category promotion started or stopped
 * being in force (docs/features/promotions/spec.md, R9). Sent by Pricing; each start is a new run, so a repeated
 * event refreshes once more (harmless).
 */
final readonly class RefreshCategoryPrices
{
    public function __construct(public string $categoryId)
    {
    }
}

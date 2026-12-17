<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Pricing\Application\Command\PromotionTerms;

/**
 * The terms of a catalog promotion by a percent of a list of variants, with the default combinations.
 */
final class CatalogPromotionTerms
{
    /**
     * @param list<string> $variantIds
     */
    public static function percentOfVariants(int $percentOff, array $variantIds): PromotionTerms
    {
        return new PromotionTerms('catalog', 'percent', $percentOff, $variantIds, null, null, false, true, true, true);
    }
}

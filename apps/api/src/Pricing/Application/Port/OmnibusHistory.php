<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\LowestPriorPrice;
use App\Pricing\Domain\Promotion\PriorPrice;
use App\Pricing\Domain\Promotion\PriorPromotion;

/**
 * The stored history the Omnibus price reads (decision R7), since a moment ({@see LowestPriorPrice::horizon()}).
 */
interface OmnibusHistory
{
    /**
     * @param list<VariantId> $variantIds
     *
     * @return array<string, list<PriorPrice>> by variant id: the entries changed since the moment and the last one
     *                                         before it, at any VAT rate, oldest first (of one moment, the later change
     *                                         last); a variant without one is absent
     */
    public function prices(array $variantIds, \DateTimeImmutable $since): array;

    /**
     * @param list<VariantId> $variantIds
     *
     * @return array{array<string, list<PriorPromotion>>, list<PriorPromotion>} the catalog promotions listing each
     *                                                                          variant (by variant id) and those of a
     *                                                                          category, all whose period ends after the moment
     */
    public function promotions(array $variantIds, \DateTimeImmutable $since): array;
}

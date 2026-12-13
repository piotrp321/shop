<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\PromotionPeriod;

/**
 * A catalog promotion that applies to a variant at a moment: by its list of variants or by its category.
 */
final readonly class ActivePromotion
{
    public function __construct(
        public CatalogPromotion $promotion,
        public string $name,
        public PromotionPeriod $period,
    ) {
    }
}

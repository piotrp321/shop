<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The catalog promotion that gives the current price of a variant. `discountShown` tells whether the price may be
 * presented as lowered (decision R8): only with the Omnibus price read, when there is one and the current price is
 * below it; never presented otherwise, in any place.
 */
final readonly class PricePromotion
{
    /**
     * @param string   $benefitKind  `percent` or `amount`
     * @param int|null $benefitValue the percent or the amount in grosze
     */
    public function __construct(
        public string $promotionId,
        public string $name,
        public string $benefitKind,
        public ?int $benefitValue,
        public \DateTimeImmutable $endsAt,
        public ?int $lowestPriorGross,
        public bool $discountShown,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The catalog promotion that prices a line: `benefitKind` `percent` or `amount` with its value (percent or grosze).
 */
final readonly class QuotedLinePromotion
{
    public function __construct(
        public string $promotionId,
        public string $name,
        public string $benefitKind,
        public int $benefitValue,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

use App\Pricing\Domain\Promotion\PromotionStatus;

/**
 * The filters of the promotion list of the panel and of its export, all optional: the status at a moment, the type
 * (`catalog` or `cart`) and a part of the name (any position, without regard to case).
 */
final readonly class PromotionFilter
{
    public function __construct(
        public ?PromotionStatus $status = null,
        public ?string $type = null,
        public ?string $name = null,
    ) {
    }
}

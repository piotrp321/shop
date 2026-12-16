<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * The copy of the promotion that gave the unit price of a line: its name, its percent or amount off (one of them) and
 * the catalog unit gross. The store shows neither the percent nor the amount (R8); the panel does.
 */
final readonly class OrderLinePromotionView
{
    public function __construct(
        public string $name,
        public ?int $percentOff,
        public int $regularUnitGross,
        public ?int $amountOff = null,
    ) {
    }
}

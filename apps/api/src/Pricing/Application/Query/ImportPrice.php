<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

/**
 * The catalog price of the variant of a SKU, for a CSV import of prices: the gross and the version (null without a
 * price), whether it is at the current rate of its class, and whether the variant is in a promotion active now.
 */
final readonly class ImportPrice
{
    public function __construct(
        public string $variantId,
        public ?int $gross,
        public ?int $version,
        public bool $current,
        public bool $inPromotion,
    ) {
    }

    /** Whether setting the gross changes nothing (SetVariantPrice keeps the same gross at the current rate). */
    public function unchangedBy(int $gross): bool
    {
        return $this->gross === $gross && $this->current;
    }
}

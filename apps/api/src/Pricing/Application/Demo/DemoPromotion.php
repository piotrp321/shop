<?php

declare(strict_types=1);

namespace App\Pricing\Application\Demo;

/**
 * One demo promotion: its benefit (a percent, an amount in grosze or the free delivery) and length in days (it starts
 * when the seed plans it) and its scope: the patterns of the variant keys it covers, or, for a cart promotion, the
 * minimum value of the order.
 */
final readonly class DemoPromotion
{
    /**
     * @param string                  $benefitKind `percent`, `amount` or `free_delivery`
     * @param list<VariantKeyPattern> $patterns    of a promotion of variants, empty for a cart promotion
     */
    public function __construct(
        public string $name,
        public string $benefitKind,
        public ?int $benefitValue,
        public int $days,
        public array $patterns,
        public ?int $minimumOrderGross = null,
        public ?string $category = null,
        public int $startsInDays = 0,
    ) {
    }

    public function isCart(): bool
    {
        return null !== $this->minimumOrderGross;
    }

    public function isCategory(): bool
    {
        return null !== $this->category;
    }

    public function matches(string $key): bool
    {
        foreach ($this->patterns as $pattern) {
            if ($pattern->matches($key)) {
                return true;
            }
        }

        return false;
    }
}

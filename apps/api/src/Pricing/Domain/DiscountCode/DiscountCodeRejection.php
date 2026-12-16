<?php

declare(strict_types=1);

namespace App\Pricing\Domain\DiscountCode;

/**
 * A code that gives no discount, and why (D6). The one place of the problem types and the Polish texts of the
 * rejections: the preview of the cart and the 409 of the order take them from here, so both say the same.
 */
final readonly class DiscountCodeRejection
{
    public const string TYPE_INVALID = 'tag:piotrp321.github.io,2026:shop/problems/discount-code-invalid';
    public const string TYPE_USED_UP = 'tag:piotrp321.github.io,2026:shop/problems/discount-code-used-up';
    public const string TYPE_BELOW_MINIMUM = 'tag:piotrp321.github.io,2026:shop/problems/discount-code-below-minimum';
    public const string TYPE_NOT_COMBINABLE = 'tag:piotrp321.github.io,2026:shop/problems/discount-code-not-combinable';
    public const string TYPE_NO_ELIGIBLE_ITEMS = 'tag:piotrp321.github.io,2026:shop/problems/discount-code-no-eligible-items';

    /**
     * @param int|null $minimumOrderGross the effective minimum (Q7), only for below_minimum
     */
    private function __construct(
        public DiscountCodeRejectionReason $reason,
        public ?int $minimumOrderGross,
    ) {
    }

    /**
     * Also an unknown code.
     */
    public static function invalid(): self
    {
        return new self(DiscountCodeRejectionReason::Invalid, null);
    }

    public static function usedUp(): self
    {
        return new self(DiscountCodeRejectionReason::UsedUp, null);
    }

    public static function belowMinimum(int $minimumOrderGross): self
    {
        return new self(DiscountCodeRejectionReason::BelowMinimum, $minimumOrderGross);
    }

    public static function notCombinable(): self
    {
        return new self(DiscountCodeRejectionReason::NotCombinable, null);
    }

    public static function noEligibleItems(): self
    {
        return new self(DiscountCodeRejectionReason::NoEligibleItems, null);
    }

    /**
     * Whether the code itself is refused (invalid, used up, below its minimum), so placing an order with it fails; a
     * valid code that only does not apply to this basket (R10) does not stop an order.
     */
    public function refusesOrder(): bool
    {
        return match ($this->reason) {
            DiscountCodeRejectionReason::Invalid, DiscountCodeRejectionReason::UsedUp, DiscountCodeRejectionReason::BelowMinimum => true,
            DiscountCodeRejectionReason::NotCombinable, DiscountCodeRejectionReason::NoEligibleItems => false,
        };
    }

    public function problemType(): string
    {
        return match ($this->reason) {
            DiscountCodeRejectionReason::Invalid => self::TYPE_INVALID,
            DiscountCodeRejectionReason::UsedUp => self::TYPE_USED_UP,
            DiscountCodeRejectionReason::BelowMinimum => self::TYPE_BELOW_MINIMUM,
            DiscountCodeRejectionReason::NotCombinable => self::TYPE_NOT_COMBINABLE,
            DiscountCodeRejectionReason::NoEligibleItems => self::TYPE_NO_ELIGIBLE_ITEMS,
        };
    }

    public function detail(): string
    {
        return match ($this->reason) {
            DiscountCodeRejectionReason::Invalid => 'Ten kod jest nieprawidłowy albo nieaktywny.',
            DiscountCodeRejectionReason::UsedUp => 'Ten kod został już wykorzystany.',
            DiscountCodeRejectionReason::BelowMinimum => 'Ten kod działa przy zamówieniu od '.self::zloty($this->minimumOrderGross ?? 0).'.',
            DiscountCodeRejectionReason::NotCombinable => 'Ten kod nie łączy się z promocjami, które dają niższą cenę, więc go nie zastosowaliśmy.',
            DiscountCodeRejectionReason::NoEligibleItems => 'Ten kod nie łączy się z promocjami produktów w koszyku, więc go nie zastosowaliśmy.',
        };
    }

    /**
     * Grosze as Polish złoty: a space between thousands, a comma before the grosze ("1 000,00 zł").
     */
    private static function zloty(int $grosze): string
    {
        return \sprintf('%s,%02d zł', number_format(intdiv($grosze, 100), 0, '', ' '), $grosze % 100);
    }
}

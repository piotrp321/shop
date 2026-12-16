<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Combination;

/**
 * With which other kinds of discount a promotion or a code of its own kind may be used (decision R5). The flag of its
 * own kind is always false: two catalog promotions on a variant, two cart discounts or two codes never add up. Two
 * discounts combine only when each allows the kind of the other.
 */
final readonly class Combinations
{
    private function __construct(
        private DiscountType $own,
        public bool $catalog,
        public bool $cart,
        public bool $code,
        public bool $freeDelivery,
    ) {
    }

    public static function of(DiscountType $own, bool $catalog, bool $cart, bool $code, bool $freeDelivery): self
    {
        return new self(
            $own,
            $catalog && DiscountType::Catalog !== $own,
            $cart && DiscountType::Cart !== $own,
            $code && DiscountType::Code !== $own,
            $freeDelivery && DiscountType::FreeDelivery !== $own,
        );
    }

    /**
     * The defaults of R5: catalog + cart yes, catalog + code yes, cart + code no, free delivery with every kind yes.
     * The promotions and codes stored before the flags existed keep their behaviour through them.
     */
    public static function defaultsFor(DiscountType $own): self
    {
        return self::of($own, true, DiscountType::Code !== $own, DiscountType::Cart !== $own, true);
    }

    public function own(): DiscountType
    {
        return $this->own;
    }

    public function allows(DiscountType $other): bool
    {
        return match ($other) {
            DiscountType::Catalog => $this->catalog,
            DiscountType::Cart => $this->cart,
            DiscountType::Code => $this->code,
            DiscountType::FreeDelivery => $this->freeDelivery,
        };
    }

    /**
     * Both allow the kind of the other.
     */
    public function combinesWith(self $other): bool
    {
        return $this->allows($other->own) && $other->allows($this->own);
    }

    /**
     * How many kinds it allows: of two catalog promotions with the same price on a variant, the one that combines
     * with more wins (EffectivePrice), so a tie never takes a discount from the customer needlessly.
     */
    public function count(): int
    {
        return (int) $this->catalog + (int) $this->cart + (int) $this->code + (int) $this->freeDelivery;
    }

    public function withOwn(DiscountType $own): self
    {
        return self::of($own, $this->catalog, $this->cart, $this->code, $this->freeDelivery);
    }

    public function equals(self $other): bool
    {
        return $this->own === $other->own && $this->catalog === $other->catalog && $this->cart === $other->cart
            && $this->code === $other->code && $this->freeDelivery === $other->freeDelivery;
    }
}

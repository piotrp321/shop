<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

/**
 * What a promotion gives: a whole percent from 1 to 90, an amount of 0,01 to 10 000 zł (in grosze), or the free
 * delivery (only a cart promotion, decision R4).
 */
final readonly class PromotionBenefit
{
    public const int MIN_AMOUNT = 1;
    public const int MAX_AMOUNT = 1_000_000;

    private function __construct(private BenefitKind $kind, private ?int $value)
    {
    }

    /**
     * @throws InvalidPromotion
     */
    public static function of(BenefitKind $kind, ?int $value): self
    {
        return match ($kind) {
            BenefitKind::Percent => self::percent(PercentOff::of($value ?? 0)),
            BenefitKind::Amount => null === $value || $value < self::MIN_AMOUNT || $value > self::MAX_AMOUNT
                ? throw InvalidPromotion::amountOff()
                : new self($kind, $value),
            BenefitKind::FreeDelivery => null === $value ? new self($kind, null) : throw InvalidPromotion::benefitValueForFreeDelivery(),
        };
    }

    public static function percent(PercentOff $percentOff): self
    {
        return new self(BenefitKind::Percent, $percentOff->value());
    }

    public function kind(): BenefitKind
    {
        return $this->kind;
    }

    /**
     * The percent, the amount in grosze, or null for the free delivery.
     */
    public function value(): ?int
    {
        return $this->value;
    }

    public function percentOff(): ?PercentOff
    {
        return BenefitKind::Percent === $this->kind && null !== $this->value ? PercentOff::of($this->value) : null;
    }

    public function amountOff(): ?int
    {
        return BenefitKind::Amount === $this->kind ? $this->value : null;
    }

    /**
     * The discount of a value: floor(value × p / 100) for a percent, the amount for an amount (never more than the
     * value; whether it applies at all is the rule of the caller), 0 for the free delivery.
     */
    public function discountOf(int $value): int
    {
        return match ($this->kind) {
            // A value is at most 50 × 99 × GrossPrice::MAX, so value × 90 stays far below the int range.
            BenefitKind::Percent => intdiv($value * ($this->value ?? 0), 100),
            BenefitKind::Amount => min($this->value ?? 0, $value),
            BenefitKind::FreeDelivery => 0,
        };
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind && $this->value === $other->value;
    }
}

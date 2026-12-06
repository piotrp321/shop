<?php

declare(strict_types=1);

namespace App\Cart\Domain;

/**
 * A non-negative amount in grosze (the minor unit) and its currency; never a float.
 */
final readonly class Money
{
    private function __construct(
        private int $amount,
        private Currency $currency,
    ) {
    }

    public static function of(int $amount, Currency $currency): self
    {
        if ($amount < 0) {
            throw new \InvalidArgumentException('An amount of a cart is never negative.');
        }

        return new self($amount, $currency);
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function currency(): Currency
    {
        return $this->currency;
    }
}

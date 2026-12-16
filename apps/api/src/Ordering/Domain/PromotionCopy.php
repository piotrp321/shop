<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The promotion that gave the unit price of a line when the order was placed: a copy of its id, name and percent or
 * amount off, and the catalog unit gross it was taken off. The order keeps the copy, never a reference.
 */
final readonly class PromotionCopy
{
    public const int MAX_NAME_LENGTH = 100;

    private function __construct(
        private string $promotionId,
        private string $name,
        private ?int $percentOff,
        private ?int $amountOff,
        private Money $regularUnitGross,
    ) {
    }

    /**
     * A promotion of an amount off: below the catalog unit gross (R2).
     *
     * @throws \InvalidArgumentException
     */
    public static function amount(string $promotionId, string $name, int $amountOff, int $regularUnitGross): self
    {
        $percent = self::of($promotionId, $name, 1, $regularUnitGross);
        if ($amountOff < 1 || $amountOff >= $regularUnitGross) {
            throw new \InvalidArgumentException('A promotion takes off an amount below the catalog price.');
        }

        return new self($percent->promotionId, $name, null, $amountOff, $percent->regularUnitGross);
    }

    /**
     * A promotion of a percent off.
     *
     * @throws \InvalidArgumentException
     */
    public static function of(string $promotionId, string $name, int $percentOff, int $regularUnitGross): self
    {
        $length = mb_strlen($name);
        if ($length < 1 || $length > self::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('A promotion name has 1 to %d characters.', self::MAX_NAME_LENGTH));
        }
        if ($percentOff < 1 || $percentOff > 99) {
            throw new \InvalidArgumentException('A promotion takes 1 to 99 percent off.');
        }
        if ($regularUnitGross < 1) {
            throw new \InvalidArgumentException('A catalog price is at least one grosz.');
        }

        return new self(UuidFormat::normalise($promotionId, 'A promotion id'), $name, $percentOff, null, Money::of($regularUnitGross, Currency::PLN));
    }

    public function promotionId(): string
    {
        return $this->promotionId;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * Null for a promotion of an amount off.
     */
    public function percentOff(): ?int
    {
        return $this->percentOff;
    }

    /**
     * The amount off the catalog unit gross in grosze; null for a promotion of a percent off.
     */
    public function amountOff(): ?int
    {
        return $this->amountOff;
    }

    public function regularUnitGross(): Money
    {
        return $this->regularUnitGross;
    }
}

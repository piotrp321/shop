<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * A copy of the cart promotion an order was placed with (R14): its id, name and kind, and for a `percent` or `amount`
 * discount its value and the amount it took off the goods (shared over the lines with the code); a `free_delivery`
 * promotion has neither (the delivery of the order costs 0). The order keeps the copy, never a reference.
 */
final readonly class CartPromotionCopy
{
    public const array KINDS = ['percent', 'amount', 'free_delivery'];

    private function __construct(
        private string $promotionId,
        private string $name,
        private string $kind,
        private ?int $value,
        private ?Money $amount,
    ) {
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function of(string $promotionId, string $name, string $kind, ?int $value, ?Money $amount): self
    {
        $length = mb_strlen($name);
        if ($length < 1 || $length > PromotionCopy::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('A promotion name has 1 to %d characters.', PromotionCopy::MAX_NAME_LENGTH));
        }
        if (!\in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('A cart promotion is a percent, an amount or a free delivery.');
        }
        $discount = 'free_delivery' !== $kind;
        if ($discount !== (null !== $value && $value >= 1) || $discount !== (null !== $amount && $amount->amount() >= 1)) {
            throw new \InvalidArgumentException('A cart discount has a value and takes at least one grosz off; a free delivery has neither.');
        }

        return new self(UuidFormat::normalise($promotionId, 'A promotion id'), $name, $kind, $value, $amount);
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
     * `percent`, `amount` or `free_delivery`.
     */
    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * The percent or the amount in grosze; null for a free delivery.
     */
    public function value(): ?int
    {
        return $this->value;
    }

    /**
     * The discount on the goods; null for a free delivery.
     */
    public function amount(): ?Money
    {
        return $this->amount;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cart;

use App\Cart\Application\Port\CartDeliveryOption;
use App\Cart\Application\Port\CartQuote;
use App\Cart\Application\Port\CartQuoteLine;
use App\Cart\Application\Port\CartQuoteResult;
use App\Cart\Application\Port\QuotedCartDelivery;
use App\Cart\Application\Port\QuotedCartLine;
use App\Cart\Application\View\AppliedCartDiscount;
use App\Cart\Application\View\CartPromotionView;
use App\Cart\Application\View\RejectedCartDiscount;
use App\Cart\Domain\Currency;
use App\Cart\Domain\Money;
use App\Cart\Domain\VariantId;

/**
 * Pricing's quote as Cart's port sees it: unit prices of its own (so a test sees whether a value comes from the quote
 * or from CartPrices), a fixed discount, and the calls it got.
 */
final class FakeCartQuote implements CartQuote
{
    /** @var array<string, int> unit gross by variant id */
    private array $units = [];
    private int $discountGross = 0;
    private AppliedCartDiscount|RejectedCartDiscount|null $discount = null;
    /** @var list<array{list<array{string, int}>, ?string}> the lines (variant id, units) and the code of every call */
    public array $calls = [];
    /** @var list<list<string>> the variants priced only of every call */
    public array $pricedOnlyCalls = [];
    /** @var list<list<string>> the method ids of every call */
    public array $methodCalls = [];
    private ?CartPromotionView $cartPromotion = null;
    private ?CartPromotionView $freeDelivery = null;
    /** @var array<string, array{int, int|null, int}> */
    private array $deliveries = [];

    public function price(string $variantId, int $unitGross): self
    {
        $this->units[$variantId] = $unitGross;

        return $this;
    }

    public function discount(AppliedCartDiscount|RejectedCartDiscount $discount, int $amount = 0): self
    {
        $this->discount = $discount;
        $this->discountGross = $amount;

        return $this;
    }

    /**
     * @param array<string, array{int, int|null, int}> $deliveries the cost, the amount missing to free delivery and the total by method id
     */
    public function promotions(?CartPromotionView $cartPromotion, ?CartPromotionView $freeDelivery = null, array $deliveries = []): self
    {
        $this->cartPromotion = $cartPromotion;
        $this->freeDelivery = $freeDelivery;
        $this->deliveries = $deliveries;

        return $this;
    }

    public function quote(array $lines, ?string $discountCode, array $methods = [], array $pricedOnly = []): CartQuoteResult
    {
        $this->methodCalls[] = array_map(static fn (CartDeliveryOption $method): string => $method->methodId, $methods);
        $this->calls[] = [array_map(static fn (CartQuoteLine $line): array => [$line->variantId->toString(), $line->quantity], $lines), $discountCode];
        $this->pricedOnlyCalls[] = array_map(static fn (VariantId $id): string => $id->toString(), $pricedOnly);
        $units = [];
        foreach ($pricedOnly as $id) {
            $unit = $this->units[$id->toString()] ?? null;
            if (null !== $unit) {
                $units[$id->toString()] = Money::of($unit, Currency::PLN);
            }
        }
        $quoted = [];
        $subtotal = 0;
        foreach ($lines as $line) {
            $unit = $this->units[$line->variantId->toString()] ?? null;
            if (null !== $unit) {
                $quoted[$line->variantId->toString()] = new QuotedCartLine(Money::of($unit, Currency::PLN), Money::of($unit * $line->quantity, Currency::PLN));
                $subtotal += $unit * $line->quantity;
            }
        }

        return new CartQuoteResult(
            $quoted,
            Money::of($subtotal, Currency::PLN),
            Money::of($this->discountGross, Currency::PLN),
            Money::of($subtotal - $this->discountGross, Currency::PLN),
            $this->discount,
            $this->cartPromotion,
            $this->freeDelivery,
            array_map(fn (array $delivery): QuotedCartDelivery => new QuotedCartDelivery($delivery[0], $delivery[1], $delivery[2], $this->cartPromotion, $this->discount instanceof AppliedCartDiscount ? $this->discount->amountGross : null, $this->freeDelivery), $this->deliveries),
            $units,
        );
    }
}

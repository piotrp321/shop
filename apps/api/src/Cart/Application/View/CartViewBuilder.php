<?php

declare(strict_types=1);

namespace App\Cart\Application\View;

use App\Cart\Application\Port\CartDelivery;
use App\Cart\Application\Port\CartDeliveryOption;
use App\Cart\Application\Port\CartQuote;
use App\Cart\Application\Port\CartQuoteLine;
use App\Cart\Application\Port\CartQuoteResult;
use App\Cart\Application\Port\QuotedCartDelivery;
use App\Cart\Application\ProductData;
use App\Cart\Domain\CartId;
use App\Cart\Domain\CartLine;
use App\Cart\Domain\Currency;
use App\Cart\Domain\ProductOffer;
use App\Cart\Domain\Purchasability;

/**
 * The one place of the mapping of the line states and of the values of a cart. The rule of buying (price, then stock)
 * is only in ProductOffer::purchasability(), with the prices of CartPrices; a variant unknown to Catalog is the only
 * state decided here. The unit prices, line values and totals of the purchasable lines come only from Pricing's quote
 * of those lines (decision D9), with the code when one is given; a cart without a purchasable line is not quoted.
 * The delivery is asked about the total of that quote (the goods after the code) and has no verdict for such a cart.
 */
final readonly class CartViewBuilder
{
    public function __construct(private CartQuote $quote, private CartDelivery $delivery)
    {
    }

    /**
     * @param list<CartLine> $lines        in the order they were added
     * @param string|null    $discountCode the code of the preview, as typed
     */
    public function build(?CartId $id, array $lines, ProductData $data, ?string $discountCode = null): CartView
    {
        $purchasable = [];
        foreach (self::states($lines, $data) as $index => $state) {
            if (CartLineState::Purchasable === $state) {
                $purchasable[] = new CartQuoteLine($lines[$index]->variantId(), $lines[$index]->quantity()->value());
            }
        }
        $methods = [] === $purchasable ? [] : $this->delivery->methods();
        $quote = [] === $purchasable ? null : $this->quote->quote($purchasable, $discountCode, $methods);

        return $this->view($id, $lines, $data, $quote, $methods);
    }

    /**
     * The view of a cart that is only read, with one question to Pricing: the lines of known variants with enough
     * available units (purchasable once they have a price, by ProductOffer) are quoted, the other lines are priced only.
     * A quoted line without an effective price is left out of the quote and has no price, so the states and the
     * totals are those of build() with the prices of the same read.
     *
     * @param list<CartLine> $lines        in the order they were added
     * @param ProductData    $data         without prices (ProductDataLoader::loadWithoutPrices())
     * @param string|null    $discountCode the code of the preview, as typed
     */
    public function read(?CartId $id, array $lines, ProductData $data, ?string $discountCode = null): CartView
    {
        if ([] === $lines) {
            return $this->view($id, $lines, $data, null, []);
        }
        $quoted = [];
        $pricedOnly = [];
        foreach ($lines as $line) {
            $variantId = $line->variantId();
            $quantity = $line->quantity()->value();
            if (null !== $data->summary($variantId) && Purchasability::Purchasable === new ProductOffer(true, $data->available($variantId))->purchasability($quantity)) {
                $quoted[] = new CartQuoteLine($variantId, $quantity);
            } else {
                $pricedOnly[] = $variantId;
            }
        }
        $methods = [] === $quoted ? [] : $this->delivery->methods();
        $quote = $this->quote->quote($quoted, [] === $quoted ? null : $discountCode, $methods, $pricedOnly);
        $prices = $quote->pricedOnly;
        foreach ($quote->lines as $variantId => $line) {
            $prices[$variantId] = $line->unitGross;
        }

        return $this->view($id, $lines, $data->withPrices($prices), [] === $quoted ? null : $quote, $methods);
    }

    /**
     * @param list<CartLine> $lines
     *
     * @return list<CartLineState>
     */
    private static function states(array $lines, ProductData $data): array
    {
        return array_map(static fn (CartLine $line): CartLineState => null === $data->summary($line->variantId())
            ? CartLineState::UnavailableProduct
            : match ($data->offerFor($line->variantId())->purchasability($line->quantity()->value())) {
                Purchasability::NoPrice => CartLineState::NoPrice,
                Purchasability::OutOfStock => CartLineState::OutOfStock,
                Purchasability::InsufficientStock => CartLineState::InsufficientStock,
                Purchasability::Purchasable => CartLineState::Purchasable,
            }, $lines);
    }

    /**
     * @param list<CartLine>           $lines
     * @param list<CartDeliveryOption> $methods
     */
    private function view(?CartId $id, array $lines, ProductData $data, ?CartQuoteResult $quote, array $methods): CartView
    {
        $states = self::states($lines, $data);
        $itemCount = array_sum(array_map(static fn (CartLine $line): int => $line->quantity()->value(), $lines));

        $views = [];
        $excluded = false;
        $quotedLines = 0;
        foreach ($lines as $index => $line) {
            $variantId = $line->variantId();
            $summary = $data->summary($variantId);
            $price = $data->price($variantId);
            $state = $states[$index];
            $lineTotal = null;
            if (CartLineState::Purchasable === $state) {
                $quoted = $quote?->lines[$variantId->toString()] ?? null;
                // Purchasable by CartPrices but without an effective price in the quote, read a moment later.
                if (null === $quoted) {
                    $state = CartLineState::NoPrice;
                    $price = null;
                } else {
                    $price = $quoted->unitGross;
                    $lineTotal = $quoted->grossBeforeDiscount;
                    ++$quotedLines;
                }
            }
            $excluded = $excluded || CartLineState::Purchasable !== $state;

            $views[] = new CartLineView(
                $variantId->toString(),
                null === $summary ? null : new CartLineProduct($summary->productId->toString(), $summary->name, $summary->label, $summary->image),
                $line->quantity()->value(),
                null === $price ? null : GrossAmount::of($price),
                null === $lineTotal ? null : GrossAmount::of($lineTotal),
                $state->value,
            );
        }

        // A quote that left out every purchasable line priced nothing: no totals and no verdict on the code.
        if (0 === $quotedLines) {
            $quote = null;
        }

        $delivery = null === $quote ? null : self::deliveryOf($methods, $quote);

        return new CartView(
            $id?->toString(),
            $views,
            new CartTotals(
                $quote?->subtotalGross->amount() ?? 0,
                $quote?->discountGross->amount() ?? 0,
                $quote?->gross->amount() ?? 0,
                Currency::PLN->value,
                $itemCount,
            ),
            $excluded,
            $quote?->discount,
            $delivery,
            $quote?->cartPromotion,
            $quote?->freeDelivery,
        );
    }

    public function empty(?CartId $id): CartView
    {
        return $this->build($id, [], new ProductData([], [], []));
    }

    /**
     * Every method with its cost from the quote (the threshold against the goods before the cart discount and the
     * code, a free delivery promotion, R11-R13) and the total to pay with it, with the cart discount, the code and the
     * free delivery of the combination that wins with that method (the one the placement of an order with it computes).
     *
     * @param list<CartDeliveryOption> $methods
     */
    private static function deliveryOf(array $methods, CartQuoteResult $quote): CartDeliveryView
    {
        $goodsGross = $quote->gross->amount();
        $options = [];
        foreach ($methods as $method) {
            $quoted = $quote->deliveries[$method->methodId] ?? new QuotedCartDelivery($method->priceGross, null, $goodsGross + $method->priceGross, $quote->cartPromotion, $quote->discount instanceof AppliedCartDiscount ? $quote->discount->amountGross : null, $quote->freeDelivery);
            $options[] = new CartDeliveryOptionView($method->methodId, $method->name, $method->description, $quoted->costGross, $method->freeFromGross, $quoted->missingToFreeGross, $quoted->totalGross, $method->kind, $quoted->cartPromotion, $quoted->codeDiscountGross, $quoted->freeDelivery);
        }
        if ([] === $options) {
            return new CartDeliveryView(null, null, []);
        }
        $from = min(array_map(static fn (CartDeliveryOptionView $option): int => $option->costGross, $options));
        $missing = array_values(array_filter(array_map(static fn (CartDeliveryOptionView $option): ?int => $option->missingToFreeGross, $options), static fn (?int $amount): bool => null !== $amount));

        return new CartDeliveryView($from, 0 === $from || [] === $missing ? null : min($missing), $options);
    }
}

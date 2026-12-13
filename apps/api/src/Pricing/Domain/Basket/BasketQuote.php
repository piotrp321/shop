<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Basket;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\DiscountCode\DiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountCodeRejection;
use App\Pricing\Domain\DiscountCode\DiscountValue;
use App\Pricing\Domain\Money\Currency;
use App\Pricing\Domain\Money\Money;
use App\Pricing\Domain\Price\PriceBreakdown;

/**
 * The one pricing of a basket (decisions D2, D8, D9, Q2, Q7, R4, R5, R10–R13): the cart view and the placement of an
 * order take their line values, discounts, totals and the cost of the delivery from it.
 *
 * A line is worth its effective unit gross × units (g_i); the subtotal S is their sum. S decides every threshold: the
 * minimum of a cart promotion, of a code (DiscountCode::rejectionFor) and the free delivery threshold of a method.
 * The candidates are the active cart discounts and free deliveries whose minimum S reaches and the valid code; every
 * combination of at most one cart discount, one free delivery and the code whose members combine with each other
 * (both ways) is priced, and the one with the lowest goods plus delivery wins; a tie goes to the one without the code,
 * then to the smaller ids (none before any).
 *
 * A line priced by a catalog promotion that does not combine with the cart discount (or the code) is outside its base.
 * The cart discount D_c comes first: a percent is floor(base × p / 100), an amount min(amount, base). The code then
 * takes off the rest of its own base, after D_c: the same rule. A discount of 0 does not apply. Each discount is
 * allocated over the lines of its base by the largest remainders (allocate): d_i = floor(g_i × D / S'), and the
 * D − Σ d_i grosze left go one each to the lines of the largest remainder, the earlier line first on a tie; so
 * Σ d_i = D and d_i ≤ g_i. The products exceed 64 bits for a large basket, so they are computed with ext-gmp. Net
 * and VAT of each line come from its gross after both discounts at the rate of its price (PriceBreakdown::ofLineGross);
 * the totals are the sums of the lines.
 *
 * A delivery method costs 0 from its threshold, and with a free delivery promotion when it has a threshold (R11); a
 * free delivery that does not combine with a catalog promotion pricing a line is no candidate. Without methods the
 * delivery counts 0. The quote (lines, discounts) is the combination that wins with the cheapest method, before a
 * method is chosen (R13); each method is priced with the combination that wins with that method alone, so its total
 * is what the placement of an order with it computes.
 */
final readonly class BasketQuote
{
    public const int MAX_LINES = 50;

    /**
     * @param list<QuotedLine>     $lines
     * @param list<QuotedDelivery> $deliveries
     */
    private function __construct(
        private array $lines,
        private Money $subtotalGross,
        private Money $discountGross,
        private Money $net,
        private Money $vat,
        private Money $gross,
        private ?AppliedCartPromotion $cartDiscount,
        private ?AppliedDiscount $discount,
        private ?CartPromotion $freeDelivery,
        private ?DiscountCodeRejection $rejection,
        private array $deliveries,
    ) {
    }

    /**
     * A line without a price is left out of the quote (the cart marks it as not purchasable).
     *
     * @param list<BasketLine>           $lines          1 to 50 lines of distinct variants, in the order of the basket
     * @param array<string, BasketPrice> $prices         the effective prices by variant id
     * @param list<CartPromotion>        $cartPromotions the cart promotions active now
     * @param int                        $activeUses     the active usages of the code (any number for a code without a limit)
     * @param list<BasketDeliveryOption> $options        the delivery methods to price
     *
     * @throws \InvalidArgumentException when the basket has no line, more than 50 or a variant twice
     */
    public static function of(array $lines, array $prices, array $cartPromotions, ?DiscountCode $code, int $activeUses, array $options, \DateTimeImmutable $now): self
    {
        $priced = self::priced($lines, $prices);
        $subtotal = array_sum(array_map(static fn (array $line): int => $line['gross'], $priced));
        $rejection = $code?->rejectionFor($subtotal, $activeUses, $now);

        return self::best($priced, $subtotal, $cartPromotions, null === $rejection ? $code : null, $rejection, $options);
    }

    /**
     * The quote of a code nobody has (or a text that is no code): invalid, priced without it.
     *
     * @param list<BasketLine>           $lines
     * @param array<string, BasketPrice> $prices
     * @param list<CartPromotion>        $cartPromotions
     * @param list<BasketDeliveryOption> $options
     *
     * @throws \InvalidArgumentException when the basket has no line, more than 50 or a variant twice
     */
    public static function withUnknownCode(array $lines, array $prices, array $cartPromotions, array $options): self
    {
        $priced = self::priced($lines, $prices);
        $subtotal = array_sum(array_map(static fn (array $line): int => $line['gross'], $priced));

        return self::best($priced, $subtotal, $cartPromotions, null, DiscountCodeRejection::invalid(), $options);
    }

    /**
     * D of a code on a base: floor(base × p / 100) for a percent code, min(amount, base) for an amount code.
     */
    public static function discountOf(DiscountValue $value, int $base): int
    {
        $percentOff = $value->percentOff();

        return null === $percentOff
            ? min($value->amountOff()?->amount() ?? throw new \LogicException('A discount is a percent or an amount.'), $base)
            // The base × 90 stays far below the int range (it is at most 50 × 99 × GrossPrice::MAX).
            : intdiv($base * $percentOff->value(), 100);
    }

    /**
     * @return list<QuotedLine> the priced lines in the order of the basket
     */
    public function lines(): array
    {
        return $this->lines;
    }

    /**
     * S: the gross of the lines before the cart discount and the code.
     */
    public function subtotalGross(): Money
    {
        return $this->subtotalGross;
    }

    /**
     * The cart discount plus the discount of the code, 0 without them.
     */
    public function discountGross(): Money
    {
        return $this->discountGross;
    }

    public function net(): Money
    {
        return $this->net;
    }

    public function vat(): Money
    {
        return $this->vat;
    }

    /**
     * The gross of the goods to pay: S less both discounts (without the delivery).
     */
    public function gross(): Money
    {
        return $this->gross;
    }

    public function cartDiscount(): ?AppliedCartPromotion
    {
        return $this->cartDiscount;
    }

    /**
     * The applied code.
     */
    public function discount(): ?AppliedDiscount
    {
        return $this->discount;
    }

    /**
     * The free delivery promotion that made a method free; null when none did.
     */
    public function freeDelivery(): ?CartPromotion
    {
        return $this->freeDelivery;
    }

    public function rejection(): ?DiscountCodeRejection
    {
        return $this->rejection;
    }

    /**
     * @return list<QuotedDelivery> the methods priced, in the order given
     */
    public function deliveries(): array
    {
        return $this->deliveries;
    }

    /**
     * @param list<BasketLine>           $lines
     * @param array<string, BasketPrice> $prices
     *
     * @return list<array{line: BasketLine, price: BasketPrice, gross: int}>
     */
    private static function priced(array $lines, array $prices): array
    {
        if ([] === $lines || \count($lines) > self::MAX_LINES) {
            throw new \InvalidArgumentException('A basket has 1 to 50 lines.');
        }
        $seen = [];
        $priced = [];
        foreach ($lines as $line) {
            $key = $line->variantId()->toString();
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('A basket has a variant in one line only.');
            }
            $seen[$key] = true;
            $price = $prices[$key] ?? null;
            if (null !== $price) {
                $priced[] = ['line' => $line, 'price' => $price, 'gross' => $price->price()->breakdown()->gross()->amount() * $line->quantity()];
            }
        }

        return $priced;
    }

    /**
     * @param list<array{line: BasketLine, price: BasketPrice, gross: int}> $priced
     * @param list<CartPromotion>                                           $cartPromotions
     * @param DiscountCode|null                                             $code           a valid code
     * @param list<BasketDeliveryOption>                                    $options
     */
    private static function best(array $priced, int $subtotal, array $cartPromotions, ?DiscountCode $code, ?DiscountCodeRejection $rejection, array $options): self
    {
        $discounts = [null];
        $freeDeliveries = [null];
        foreach ($cartPromotions as $promotion) {
            if ($subtotal < $promotion->minimumGross) {
                continue;
            }
            if (!$promotion->isFreeDelivery()) {
                $discounts[] = $promotion;
            } elseif (self::linesAllow($priced, $promotion->combinations)) {
                $freeDeliveries[] = $promotion;
            }
        }

        $best = null;
        $perMethod = [];
        $codeGaveDiscount = false;
        foreach ($discounts as $discount) {
            foreach ($freeDeliveries as $freeDelivery) {
                foreach (null === $code ? [null] : [null, $code] as $withCode) {
                    if (!self::combine($discount?->combinations, $freeDelivery?->combinations, $withCode?->combinations())) {
                        continue;
                    }
                    $candidate = self::price($priced, $subtotal, $discount, $freeDelivery, $withCode, $options);
                    if (null === $candidate) {
                        continue;
                    }
                    $codeGaveDiscount = $codeGaveDiscount || null !== $withCode;
                    if (null === $best || $candidate['key'] < $best['key']) {
                        $best = $candidate;
                    }
                    foreach ($candidate['deliveries'] as $index => $delivery) {
                        $key = [$candidate['goods'] + $delivery->costGross, ...\array_slice($candidate['key'], 1)];
                        if (!isset($perMethod[$index]) || $key < $perMethod[$index][0]) {
                            $perMethod[$index] = [$key, $candidate, $delivery];
                        }
                    }
                }
            }
        }
        \assert(null !== $best);

        if (null !== $code && null === $best['code']) {
            $rejection = $codeGaveDiscount ? DiscountCodeRejection::notCombinable() : DiscountCodeRejection::noEligibleItems();
        }

        $best['deliveries'] = array_values(array_map(
            static fn (array $method): QuotedDelivery => new QuotedDelivery(
                $method[2]->methodId,
                $method[2]->costGross,
                $method[2]->missingToFreeGross,
                $method[1]['goods'] + $method[2]->costGross,
                null === $method[1]['discount'] ? null : new AppliedCartPromotion($method[1]['discount'], Money::of($method[1]['discountAmount'], Currency::PLN)),
                null === $method[1]['code'] ? null : $method[1]['codeAmount'],
                $method[1]['freeDelivery'],
            ),
            $perMethod,
        ));

        return self::quote($priced, $subtotal, $best, $rejection);
    }

    /**
     * Whether the members of a combination combine with each other, both ways.
     */
    private static function combine(?Combinations $discount, ?Combinations $freeDelivery, ?Combinations $code): bool
    {
        return (null === $discount || null === $freeDelivery || $discount->combinesWith($freeDelivery))
            && (null === $discount || null === $code || $discount->combinesWith($code))
            && (null === $freeDelivery || null === $code || $freeDelivery->combinesWith($code));
    }

    /**
     * Whether every line priced by a catalog promotion may take a discount of these combinations.
     *
     * @param list<array{line: BasketLine, price: BasketPrice, gross: int}> $priced
     */
    private static function linesAllow(array $priced, Combinations $combinations): bool
    {
        foreach ($priced as ['price' => $price]) {
            if (!self::lineTakes($price, $combinations)) {
                return false;
            }
        }

        return true;
    }

    private static function lineTakes(BasketPrice $price, Combinations $combinations): bool
    {
        $promotion = $price->promotion()?->promotion();

        return null === $promotion || $promotion->combinations->combinesWith($combinations);
    }

    /**
     * One combination priced; null when its cart discount or code takes off nothing (the combination without it is
     * the same price). A free delivery that saves nothing ties with the combination without it, which wins the tie.
     *
     * @param list<array{line: BasketLine, price: BasketPrice, gross: int}> $priced
     * @param list<BasketDeliveryOption>                                    $options
     *
     * @return array{goods: int, key: array{int, int, string, string}, discount: ?CartPromotion, discountAmount: int, code: ?DiscountCode, codeAmount: int, shares: list<int>, freeDelivery: ?CartPromotion, deliveries: list<QuotedDelivery>}|null
     */
    private static function price(array $priced, int $subtotal, ?CartPromotion $discount, ?CartPromotion $freeDelivery, ?DiscountCode $code, array $options): ?array
    {
        $values = array_map(static fn (array $line): int => $line['gross'], $priced);
        $shares = array_fill(0, \count($values), 0);

        $discountAmount = 0;
        if (null !== $discount) {
            [$discountAmount, $taken] = self::apply($priced, $values, $discount->combinations, static fn (int $base): int => $discount->benefit->discountOf($base));
            if (0 === $discountAmount) {
                return null;
            }
            foreach ($taken as $index => $share) {
                $shares[$index] += $share;
                $values[$index] -= $share;
            }
        }

        $codeAmount = 0;
        if (null !== $code) {
            [$codeAmount, $taken] = self::apply($priced, array_values($values), $code->combinations(), static fn (int $base): int => self::discountOf($code->value(), $base));
            if (0 === $codeAmount) {
                return null;
            }
            foreach ($taken as $index => $share) {
                $shares[$index] += $share;
            }
        }

        $deliveries = [];
        $cheapest = null;
        foreach ($options as $option) {
            $free = null !== $option->freeFromGross && (null !== $freeDelivery || $subtotal >= $option->freeFromGross);
            $cost = $free ? 0 : $option->priceGross;
            $deliveries[] = new QuotedDelivery($option->methodId, $cost, 0 === $cost || null === $option->freeFromGross ? null : $option->freeFromGross - $subtotal, $subtotal - $discountAmount - $codeAmount + $cost);
            $cheapest = null === $cheapest ? $cost : min($cheapest, $cost);
        }

        return [
            'goods' => $subtotal - $discountAmount - $codeAmount,
            'key' => [$subtotal - $discountAmount - $codeAmount + ($cheapest ?? 0), null === $code ? 0 : 1, $discount?->id->toString() ?? '', $freeDelivery?->id->toString() ?? ''],
            'discount' => $discount,
            'discountAmount' => $discountAmount,
            'code' => $code,
            'codeAmount' => $codeAmount,
            'shares' => array_values($shares),
            'freeDelivery' => $freeDelivery,
            'deliveries' => $deliveries,
        ];
    }

    /**
     * A discount over the lines that take it: its amount on their value and its shares by line index.
     *
     * @param list<array{line: BasketLine, price: BasketPrice, gross: int}> $priced
     * @param list<int>                                                     $values   the values of the lines before this discount
     * @param callable(int): int                                            $amountOf
     *
     * @return array{int, array<int, int>}
     */
    private static function apply(array $priced, array $values, Combinations $combinations, callable $amountOf): array
    {
        $eligible = [];
        foreach ($priced as $index => ['price' => $price]) {
            if ($values[$index] > 0 && self::lineTakes($price, $combinations)) {
                $eligible[$index] = $values[$index];
            }
        }
        $base = array_sum($eligible);
        if (0 === $base) {
            return [0, []];
        }
        $amount = $amountOf($base);

        return [$amount, array_combine(array_keys($eligible), self::allocate(array_values($eligible), $base, $amount))];
    }

    /**
     * @param list<array{line: BasketLine, price: BasketPrice, gross: int}>                                                                                                                                                                   $priced
     * @param array{goods: int, key: array{int, int, string, string}, discount: ?CartPromotion, discountAmount: int, code: ?DiscountCode, codeAmount: int, shares: list<int>, freeDelivery: ?CartPromotion, deliveries: list<QuotedDelivery>} $best
     */
    private static function quote(array $priced, int $subtotal, array $best, ?DiscountCodeRejection $rejection): self
    {
        $lines = [];
        $net = 0;
        $vat = 0;
        $gross = 0;
        foreach ($priced as $index => ['line' => $line, 'price' => $price, 'gross' => $before]) {
            $share = $best['shares'][$index];
            $amounts = PriceBreakdown::ofLineGross(Money::of($before - $share, Currency::PLN), $price->price()->breakdown()->rate());
            $lines[] = new QuotedLine($line, $price, Money::of($before, Currency::PLN), Money::of($share, Currency::PLN), $amounts);
            $net += $amounts->net()->amount();
            $vat += $amounts->vat()->amount();
            $gross += $amounts->gross()->amount();
        }
        $applied = $best['code'];

        return new self(
            $lines,
            Money::of($subtotal, Currency::PLN),
            Money::of($best['discountAmount'] + $best['codeAmount'], Currency::PLN),
            Money::of($net, Currency::PLN),
            Money::of($vat, Currency::PLN),
            Money::of($gross, Currency::PLN),
            null === $best['discount'] ? null : new AppliedCartPromotion($best['discount'], Money::of($best['discountAmount'], Currency::PLN)),
            null === $applied ? null : new AppliedDiscount($applied->id(), $applied->code(), $applied->value(), Money::of($best['codeAmount'], Currency::PLN)),
            $best['freeDelivery'],
            null === $applied ? $rejection : null,
            $best['deliveries'],
        );
    }

    /**
     * The largest-remainder allocation of an amount D over values g_i of sum S (see the class): Σ d_i = D, the earlier
     * value first on a tie of remainders; with D < S (a discount) also d_i ≤ g_i. Correct for any D ≥ 0 at S > 0, also
     * D ≥ S: the split of the cost of a delivery (DeliveryCostSplit), which may exceed the goods, uses it too. Public
     * also for the demo data generator, which splits the discount of a generated order by this rule
     * (docs/features/demo-data/spec.md, P1a).
     *
     * @param list<int> $values   g_i, each ≥ 0
     * @param int       $subtotal S > 0, their sum
     * @param int       $discount D ≥ 0 (0: nothing to allocate)
     *
     * @return list<int> d_i, in the order of the values
     */
    public static function allocate(array $values, int $subtotal, int $discount): array
    {
        if (0 === $discount) {
            return array_fill(0, \count($values), 0);
        }

        $shares = [];
        $remainders = [];
        foreach ($values as $value) {
            [$quotient, $remainder] = gmp_div_qr(gmp_mul($value, $discount), $subtotal);
            \assert($quotient instanceof \GMP && $remainder instanceof \GMP);
            // The quotient is at most D and the remainder below S, so both are ints.
            $shares[] = gmp_intval($quotient);
            $remainders[] = gmp_intval($remainder);
        }

        $order = array_keys($values);
        usort($order, static fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        $extra = array_fill_keys(\array_slice($order, 0, $discount - array_sum($shares)), 1);

        return array_map(static fn (int $share, int $index): int => $share + ($extra[$index] ?? 0), $shares, array_keys($shares));
    }
}

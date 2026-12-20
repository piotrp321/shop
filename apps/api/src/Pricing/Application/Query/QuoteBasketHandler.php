<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\ActivePromotions;
use App\Pricing\Application\Port\Clock;
use App\Pricing\Domain\Basket\AppliedCartPromotion;
use App\Pricing\Domain\Basket\BasketDeliveryOption;
use App\Pricing\Domain\Basket\BasketLine;
use App\Pricing\Domain\Basket\BasketPrice;
use App\Pricing\Domain\Basket\BasketPromotion;
use App\Pricing\Domain\Basket\BasketQuote;
use App\Pricing\Domain\Basket\CartPromotion;
use App\Pricing\Domain\Basket\QuotedDelivery;
use App\Pricing\Domain\Basket\QuotedLine;
use App\Pricing\Domain\DiscountCode\DiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountCodeRepository;
use App\Pricing\Domain\DiscountCode\DiscountCodeUsageRepository;
use App\Pricing\Domain\DiscountCode\DiscountCodeValue;
use App\Pricing\Domain\DiscountCode\InvalidDiscountCode;
use App\Pricing\Domain\Money\Currency;
use App\Pricing\Domain\Price\VariantId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class QuoteBasketHandler
{
    public function __construct(
        private CurrentEffectivePrices $effectivePrices,
        private ActivePromotions $promotions,
        private DiscountCodeRepository $codes,
        private DiscountCodeUsageRepository $usages,
        private Clock $clock,
    ) {
    }

    /**
     * Checks the query before any read, then one read of the effective prices at now (the prices and the active
     * promotions) of the lines and the variants priced only, the code by its normalised text and, only for a code with
     * a limit, the count of its active usages (along the partial index). BasketQuote does the rest. Without lines (only
     * variants priced only) nothing is quoted: no cart promotion and no code is read, the totals are 0.
     *
     * @throws InvalidBasketQuery
     */
    public function __invoke(QuoteBasket $query): QuotedBasket
    {
        $lines = self::lines($query->lines);
        $pricedOnly = self::pricedOnly($query->pricedOnly, $lines);
        if ([] === $lines && [] === $pricedOnly) {
            throw InvalidBasketQuery::lines();
        }
        $text = self::codeText($query->discountCode);

        $now = $this->clock->now();
        $effective = $this->effectivePrices->at([...array_values(array_map(static fn (BasketLine $line): VariantId => $line->variantId(), $lines)), ...$pricedOnly], $now);
        $prices = [];
        $unitsOnly = [];
        foreach ($effective as $key => $price) {
            if (isset($lines[$key])) {
                $prices[$key] = new BasketPrice(
                    $price->effective,
                    $price->catalog->taxClass(),
                    null === $price->promotion ? null : new BasketPromotion($price->promotion->promotion, $price->promotion->name),
                );
            } else {
                $unitsOnly[$key] = $price->effective->breakdown()->gross()->amount();
            }
        }
        if ([] === $lines) {
            return new QuotedBasket([], 0, 0, 0, 0, 0, Currency::PLN->value, null, null, pricedOnly: $unitsOnly);
        }
        $lines = array_values($lines);
        $cartPromotions = $this->promotions->cartAt($now);
        $options = self::options($query->deliveryOptions);

        if (null === $text) {
            return self::view(BasketQuote::of($lines, $prices, $cartPromotions, null, 0, $options, $now), null, $unitsOnly);
        }
        $code = $this->code($text);
        if (null === $code) {
            return self::view(BasketQuote::withUnknownCode($lines, $prices, $cartPromotions, $options), $text, $unitsOnly);
        }
        $activeUses = null === $code->usageLimit() ? 0 : $this->usages->activeUsesOf($code->id());

        return self::view(BasketQuote::of($lines, $prices, $cartPromotions, $code, $activeUses, $options, $now), $text, $unitsOnly);
    }

    /**
     * @param list<QuoteDeliveryOption> $requested
     *
     * @return list<BasketDeliveryOption>
     */
    private static function options(array $requested): array
    {
        $options = [];
        foreach ($requested as $option) {
            if ($option->priceGross < 0 || (null !== $option->freeFromGross && $option->freeFromGross < 1)) {
                throw new \InvalidArgumentException('A delivery option has a price of at least 0 and a threshold of at least 1 grosz.');
            }
            $options[] = new BasketDeliveryOption($option->methodId, $option->priceGross, $option->freeFromGross);
        }

        return $options;
    }

    /**
     * @param list<QuoteBasketLine> $requested
     *
     * @return array<string, BasketLine> by variant id, in the order of the basket
     *
     * @throws InvalidBasketQuery
     */
    private static function lines(array $requested): array
    {
        if (\count($requested) > QuoteBasket::MAX_LINES) {
            throw InvalidBasketQuery::lines();
        }
        $lines = [];
        foreach ($requested as $line) {
            try {
                $basketLine = BasketLine::of(VariantId::fromString($line->variantId), $line->quantity);
            } catch (\InvalidArgumentException) {
                throw InvalidBasketQuery::lines();
            }
            $key = $basketLine->variantId()->toString();
            if (isset($lines[$key])) {
                throw InvalidBasketQuery::lines();
            }
            $lines[$key] = $basketLine;
        }

        return $lines;
    }

    /**
     * @param list<string>              $requested
     * @param array<string, BasketLine> $lines
     *
     * @return list<VariantId>
     *
     * @throws InvalidBasketQuery
     */
    private static function pricedOnly(array $requested, array $lines): array
    {
        if (\count($lines) + \count($requested) > QuoteBasket::MAX_LINES) {
            throw InvalidBasketQuery::lines();
        }
        $ids = [];
        foreach ($requested as $id) {
            try {
                $variantId = VariantId::fromString($id);
            } catch (\InvalidArgumentException) {
                throw InvalidBasketQuery::lines();
            }
            $key = $variantId->toString();
            if (isset($lines[$key]) || isset($ids[$key])) {
                throw InvalidBasketQuery::lines();
            }
            $ids[$key] = $variantId;
        }

        return array_values($ids);
    }

    /**
     * The text of the code as it is looked up and named: valid UTF-8 (bad bytes replaced), trimmed of Unicode spaces,
     * ASCII letters in upper case; null for no code or a blank one.
     *
     * @throws InvalidBasketQuery
     */
    private static function codeText(?string $code): ?string
    {
        if (null === $code) {
            return null;
        }
        $valid = mb_scrub($code, 'UTF-8');
        if (mb_strlen($valid, 'UTF-8') > QuoteBasket::MAX_CODE_LENGTH) {
            throw InvalidBasketQuery::codeTooLong();
        }
        $text = strtoupper(DiscountCodeValue::trimmed($valid));

        return '' === $text ? null : $text;
    }

    /**
     * The code with the text, or null when no code has it (also a text that cannot be a code).
     */
    private function code(string $text): ?DiscountCode
    {
        try {
            return $this->codes->findByCode(DiscountCodeValue::of($text));
        } catch (InvalidDiscountCode) {
            return null;
        }
    }

    /**
     * @param array<string, int> $pricedOnly
     */
    private static function view(BasketQuote $quote, ?string $text, array $pricedOnly): QuotedBasket
    {
        $discount = $quote->discount();
        $rejection = $quote->rejection();
        $cartDiscount = $quote->cartDiscount();
        $freeDelivery = $quote->freeDelivery();

        return new QuotedBasket(
            array_map(static function (QuotedLine $line): QuotedBasketLine {
                $unit = $line->unit();
                $promotion = $line->promotion();

                return new QuotedBasketLine(
                    $line->variantId()->toString(),
                    $line->quantity(),
                    new QuotedUnitPrice($unit->net()->amount(), $unit->vat()->amount(), $unit->gross()->amount(), $unit->rate()->basisPoints(), $line->taxClass()->toString()),
                    $line->regularUnitGross()->amount(),
                    null === $promotion ? null : new QuotedLinePromotion($promotion->id()->toString(), $promotion->name(), $promotion->benefit()->kind()->value, $promotion->benefit()->value() ?? 0),
                    $line->grossBeforeDiscount()->amount(),
                    $line->discount()->amount(),
                    $line->amounts()->net()->amount(),
                    $line->amounts()->vat()->amount(),
                    $line->amounts()->gross()->amount(),
                );
            }, $quote->lines()),
            $quote->subtotalGross()->amount(),
            $quote->discountGross()->amount(),
            $quote->net()->amount(),
            $quote->vat()->amount(),
            $quote->gross()->amount(),
            $quote->gross()->currency()->value,
            null === $discount ? null : new QuotedDiscount(
                $discount->codeId()->toString(),
                $discount->code()->toString(),
                $discount->value()->kind()->value,
                $discount->value()->value(),
                $discount->amount()->amount(),
            ),
            null === $rejection ? null : new QuotedRejection(
                $text ?? throw new \LogicException('A rejection is of a code.'),
                $rejection->reason->value,
                $rejection->problemType(),
                $rejection->detail(),
                $rejection->minimumOrderGross,
                $rejection->refusesOrder(),
            ),
            self::cartDiscount($cartDiscount),
            self::freeDelivery($freeDelivery),
            array_map(static fn (QuotedDelivery $delivery): QuotedDeliveryOption => new QuotedDeliveryOption(
                $delivery->methodId,
                $delivery->costGross,
                $delivery->missingToFreeGross,
                $delivery->totalGross,
                self::cartDiscount($delivery->cartDiscount),
                $delivery->codeAmountGross,
                self::freeDelivery($delivery->freeDelivery),
            ), $quote->deliveries()),
            $pricedOnly,
        );
    }

    private static function cartDiscount(?AppliedCartPromotion $cartDiscount): ?QuotedCartPromotion
    {
        return null === $cartDiscount ? null : new QuotedCartPromotion(
            $cartDiscount->promotion->id->toString(),
            $cartDiscount->promotion->name,
            $cartDiscount->promotion->benefit->kind()->value,
            $cartDiscount->promotion->benefit->value(),
            $cartDiscount->amount->amount(),
        );
    }

    private static function freeDelivery(?CartPromotion $freeDelivery): ?QuotedCartPromotion
    {
        return null === $freeDelivery ? null : new QuotedCartPromotion($freeDelivery->id->toString(), $freeDelivery->name, $freeDelivery->benefit->kind()->value, null, null);
    }
}

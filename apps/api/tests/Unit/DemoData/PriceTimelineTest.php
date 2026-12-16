<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\DemoData\Identity\DemoUuid;
use App\DemoData\Pricing\PriceEntry;
use App\DemoData\Pricing\PriceTimeline;
use App\DemoData\Pricing\PromotionSpec;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionPeriod;
use App\Pricing\Domain\Promotion\PromotionType;
use PHPUnit\Framework\TestCase;

/**
 * The effective price of a variant at an instant: the last history entry at or before it (the rule of the Omnibus
 * price of Pricing), lowered by the promotion running then, [start, end).
 */
final class PriceTimelineTest extends TestCase
{
    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    private static function entry(string $time, int $gross, string $source = 'seed'): PriceEntry
    {
        return new PriceEntry(
            'id-'.$time,
            self::at($time),
            $gross,
            intdiv($gross * 100, 123),
            $gross - intdiv($gross * 100, 123),
            2300,
            'standard',
            $source,
            'staff' === $source ? 'actor' : null,
            'staff' === $source ? 'Name' : null,
        );
    }

    private static function promotion(string $start, string $end, int $percent): PromotionSpec
    {
        return self::spec($start, $end, PromotionBenefit::percent(PercentOff::of($percent)));
    }

    private static function spec(string $start, string $end, PromotionBenefit $benefit, ?Combinations $combinations = null, ?string $id = null): PromotionSpec
    {
        return new PromotionSpec(
            $id ?? self::idOf($start),
            'Promocja',
            PromotionType::Catalog,
            $benefit,
            PromotionPeriod::of(self::at($start), self::at($end)),
            self::at($start)->modify('-3 days'),
            ['variant'],
            $combinations ?? Combinations::defaultsFor(DiscountType::Catalog),
        );
    }

    private static function idOf(string $name): string
    {
        return DemoUuid::v5('8d3b6f1e-5a27-4c90-b1e4-7f02a96c35d8', 'promotion:'.$name);
    }

    private static function timeline(): PriceTimeline
    {
        return new PriceTimeline(
            [self::entry('2026-01-01 10:00:00', 10_000), self::entry('2026-03-01 10:00:00', 12_000, 'staff')],
            [self::promotion('2026-02-01 00:00:00', '2026-02-11 00:00:00', 20), self::promotion('2026-03-05 00:00:00', '2026-03-06 00:00:00', 50)],
        );
    }

    public function testThereIsNoPriceBeforeTheFirstEntry(): void
    {
        self::assertNull(self::timeline()->effectiveAt(self::at('2026-01-01 09:59:59')));
    }

    public function testTheFirstEntryIsInForceFromItsInstant(): void
    {
        $price = self::timeline()->effectiveAt(self::at('2026-01-01 10:00:00'));

        self::assertNotNull($price);
        self::assertSame(10_000, $price->regular->amount());
        self::assertSame(10_000, $price->effective->amount());
        self::assertNull($price->promotion);
        self::assertSame(2300, $price->rate->basisPoints());
    }

    public function testTheLaterEntryReplacesTheEarlierOneFromItsInstant(): void
    {
        $before = self::timeline()->effectiveAt(self::at('2026-03-01 09:59:59'));
        $at = self::timeline()->effectiveAt(self::at('2026-03-01 10:00:00'));

        self::assertNotNull($before);
        self::assertNotNull($at);
        self::assertSame(10_000, $before->effective->amount());
        self::assertSame(12_000, $at->effective->amount());
    }

    public function testThePromotionLowersThePriceFromItsStartAndNotBeforeIt(): void
    {
        $before = self::timeline()->effectiveAt(self::at('2026-01-31 23:59:59'));
        $start = self::timeline()->effectiveAt(self::at('2026-02-01 00:00:00'));

        self::assertNotNull($before);
        self::assertNotNull($start);
        self::assertSame(10_000, $before->effective->amount());
        self::assertNull($before->promotion);
        self::assertSame(10_000, $start->regular->amount());
        self::assertSame(8_000, $start->effective->amount());
        self::assertNotNull($start->promotion);
        self::assertSame(self::idOf('2026-02-01 00:00:00'), $start->promotion->id);
    }

    public function testThePromotionEndsBeforeItsEndInstant(): void
    {
        $last = self::timeline()->effectiveAt(self::at('2026-02-10 23:59:59'));
        $end = self::timeline()->effectiveAt(self::at('2026-02-11 00:00:00'));

        self::assertNotNull($last);
        self::assertNotNull($end);
        self::assertSame(8_000, $last->effective->amount());
        self::assertSame(10_000, $end->effective->amount());
        self::assertNull($end->promotion);
    }

    public function testThePromotionLowersTheCatalogPriceInForceThen(): void
    {
        $price = self::timeline()->effectiveAt(self::at('2026-03-05 12:00:00'));

        self::assertNotNull($price);
        self::assertSame(12_000, $price->regular->amount());
        self::assertSame(6_000, $price->effective->amount());
    }

    public function testThePromotionalPriceIsRoundedDownByThePricingRule(): void
    {
        $timeline = new PriceTimeline([self::entry('2026-01-01 00:00:00', 9_999)], [self::promotion('2026-02-01 00:00:00', '2026-02-02 00:00:00', 15)]);

        $price = $timeline->effectiveAt(self::at('2026-02-01 00:00:01'));

        // The discount is intdiv(9999 * 15, 100) = 1499, the rule of PromotionalPrice.
        self::assertNotNull($price);
        self::assertSame(8_500, $price->effective->amount());
    }

    public function testTheLaterEntryOfTheSameInstantWins(): void
    {
        $timeline = new PriceTimeline([self::entry('2026-01-01 10:00:00', 10_000), self::entry('2026-01-01 10:00:00', 11_000, 'staff')], []);

        $price = $timeline->effectiveAt(self::at('2026-01-01 10:00:00'));

        self::assertNotNull($price);
        self::assertSame(11_000, $price->regular->amount());
    }

    public function testOfOverlappingPromotionsTheLowestPriceWinsWithoutSummingThem(): void
    {
        $timeline = new PriceTimeline([self::entry('2026-01-01 00:00:00', 10_000)], [
            self::promotion('2026-02-01 00:00:00', '2026-02-11 00:00:00', 20),
            self::spec('2026-02-05 00:00:00', '2026-02-20 00:00:00', PromotionBenefit::of(BenefitKind::Amount, 3_000)),
            self::promotion('2026-02-06 00:00:00', '2026-02-07 00:00:00', 10),
        ]);

        $percent = $timeline->effectiveAt(self::at('2026-02-02 00:00:00'));
        $both = $timeline->effectiveAt(self::at('2026-02-05 12:00:00'));
        $three = $timeline->effectiveAt(self::at('2026-02-06 12:00:00'));
        $amount = $timeline->effectiveAt(self::at('2026-02-15 00:00:00'));

        self::assertNotNull($percent);
        self::assertNotNull($both);
        self::assertNotNull($three);
        self::assertNotNull($amount);
        self::assertSame(8_000, $percent->effective->amount());
        self::assertSame(7_000, $both->effective->amount(), 'The amount is lower than the percent.');
        self::assertNotNull($both->promotion);
        self::assertSame(BenefitKind::Amount, $both->promotion->benefit->kind());
        self::assertSame(7_000, $three->effective->amount());
        self::assertSame(7_000, $amount->effective->amount());
        self::assertSame(10_000, $both->regular->amount());
    }

    public function testAnAmountAtOrAboveThePriceIsPassedOver(): void
    {
        $timeline = new PriceTimeline(
            [self::entry('2026-01-01 00:00:00', 2_000), self::entry('2026-02-15 00:00:00', 2_001, 'staff')],
            [self::spec('2026-02-01 00:00:00', '2026-03-01 00:00:00', PromotionBenefit::of(BenefitKind::Amount, 2_000))],
        );

        $equal = $timeline->effectiveAt(self::at('2026-02-02 00:00:00'));
        $above = $timeline->effectiveAt(self::at('2026-02-16 00:00:00'));

        self::assertNotNull($equal);
        self::assertNotNull($above);
        self::assertSame(2_000, $equal->effective->amount());
        self::assertNull($equal->promotion, 'A price at the amount is no promotion: the copy on the line is empty.');
        self::assertSame(1, $above->effective->amount());
        self::assertNotNull($above->promotion);
    }

    public function testATieGoesToThePromotionThatCombinesWithMoreKindsThenToTheLowerId(): void
    {
        $narrow = self::spec('2026-02-01 00:00:00', '2026-03-01 00:00:00', PromotionBenefit::percent(PercentOff::of(20)), Combinations::of(DiscountType::Catalog, false, false, false, true), 'ffffffff-0000-5000-8000-000000000001');
        $wide = self::spec('2026-02-01 00:00:00', '2026-03-01 00:00:00', PromotionBenefit::of(BenefitKind::Amount, 2_000), Combinations::of(DiscountType::Catalog, false, true, true, true), 'ffffffff-0000-5000-8000-000000000002');
        $same = self::spec('2026-02-01 00:00:00', '2026-03-01 00:00:00', PromotionBenefit::of(BenefitKind::Amount, 2_000), Combinations::of(DiscountType::Catalog, false, true, true, true), '00000000-0000-5000-8000-000000000003');

        $timeline = new PriceTimeline([self::entry('2026-01-01 00:00:00', 10_000)], [$narrow, $wide, $same]);

        self::assertSame($same->id, $timeline->effectiveAt(self::at('2026-02-02 00:00:00'))?->promotion?->id);
    }

    public function testACartPromotionNeverLowersAPrice(): void
    {
        $cart = new PromotionSpec(self::idOf('cart'), 'Koszyk', PromotionType::Cart, PromotionBenefit::percent(PercentOff::of(50)), PromotionPeriod::of(self::at('2026-02-01 00:00:00'), self::at('2026-03-01 00:00:00')), self::at('2026-01-20 00:00:00'), [], Combinations::defaultsFor(DiscountType::Cart), null, 10_000);

        $price = new PriceTimeline([self::entry('2026-01-01 00:00:00', 10_000)], [$cart])->effectiveAt(self::at('2026-02-02 00:00:00'));

        self::assertNotNull($price);
        self::assertSame(10_000, $price->effective->amount());
        self::assertNull($price->promotion);
    }
}

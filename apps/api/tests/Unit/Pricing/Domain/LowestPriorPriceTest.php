<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Domain;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\CategoryMembership;
use App\Pricing\Domain\Promotion\EffectivePrice;
use App\Pricing\Domain\Promotion\LowestPriorPrice;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\PriorPrice;
use App\Pricing\Domain\Promotion\PriorPromotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionPeriod;
use PHPUnit\Framework\TestCase;

/**
 * The Omnibus price: the lowest effective price in the 30 days before the start of a promotion. The start is
 * 2026-11-30 12:00 UTC, so the window is [2026-10-31 12:00, 2026-11-30 12:00).
 */
final class LowestPriorPriceTest extends TestCase
{
    private const string START = '2026-11-30T12:00:00Z';
    private const string PRODUCT = 'p0000000-0000-4000-8000-000000000001';
    private const string CATEGORY = 'c0000000-0000-4000-8000-000000000001';
    private const string OTHER_CATEGORY = 'c0000000-0000-4000-8000-000000000002';
    private const string WINDOW_START = '2026-10-31T12:00:00Z';

    public function testTheHorizonIsOneHundredTwentyDaysOfTwentyFourHoursBeforeNowInUtc(): void
    {
        self::assertEquals(new \DateTimeImmutable('2026-08-02T12:00:00Z'), LowestPriorPrice::horizon(new \DateTimeImmutable(self::START)));
        // Also across a change of the clocks in Warsaw (2026-10-25): the days are those of UTC.
        self::assertEquals(new \DateTimeImmutable('2026-06-23T10:00:00Z'), LowestPriorPrice::horizon(new \DateTimeImmutable('2026-10-21T12:00:00+02:00')));
    }

    public function testWithoutAChangeInTheWindowItIsThePriceBeforeIt(): void
    {
        self::assertSame(10_000, $this->lowest([$this->price('2026-10-01T10:00:00Z', 10_000)], []));
    }

    public function testARaiseBeforeThePromotionDoesNotRaiseIt(): void
    {
        self::assertSame(10_000, $this->lowest([
            $this->price('2026-10-01T10:00:00Z', 10_000),
            $this->price('2026-11-28T12:00:00Z', 15_000),
        ], []));
    }

    public function testAnEarlierPromotionInTheWindowCountsWithItsPromotionalPrice(): void
    {
        self::assertSame(8_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [$this->promotion('2026-11-10T12:00:00Z', '2026-11-20T12:00:00Z', 20)],
        ));
    }

    public function testAPromotionThatStartedBeforeTheWindowCountsForItsPartInTheWindow(): void
    {
        self::assertSame(7_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [$this->promotion('2026-10-21T12:00:00Z', '2026-11-05T12:00:00Z', 30)],
        ));
    }

    public function testAPromotionThatEndedBeforeTheWindowOrAtItsStartDoesNotCount(): void
    {
        self::assertSame(10_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [
                $this->promotion('2026-10-01T12:00:00Z', '2026-10-30T12:00:00Z', 50),
                $this->promotion('2026-10-30T12:00:00Z', self::WINDOW_START, 40),
            ],
        ));
    }

    public function testAPromotionEndingAtTheStartCounts(): void
    {
        self::assertSame(9_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [$this->promotion('2026-11-25T12:00:00Z', self::START, 10)],
        ));
    }

    public function testACatalogChangeInTheWindowCounts(): void
    {
        self::assertSame(9_000, $this->lowest([
            $this->price('2026-10-01T10:00:00Z', 10_000),
            $this->price('2026-11-10T12:00:00Z', 9_000),
            $this->price('2026-11-20T12:00:00Z', 11_000),
        ], []));
    }

    public function testACatalogChangeDuringAnEarlierPromotionLowersItsPromotionalPrice(): void
    {
        self::assertSame(7_200, $this->lowest(
            [
                $this->price('2026-10-01T10:00:00Z', 10_000),
                $this->price('2026-11-15T12:00:00Z', 9_000),
            ],
            [$this->promotion('2026-11-10T12:00:00Z', '2026-11-20T12:00:00Z', 20)],
        ));
    }

    public function testWithTheFirstPriceInsideTheWindowOnlyThePricedPartCounts(): void
    {
        // The earlier promotion ran while the variant had no price, so it lowered nothing.
        self::assertSame(9_000, $this->lowest(
            [
                $this->price('2026-11-15T12:00:00Z', 9_000),
                $this->price('2026-11-25T12:00:00Z', 9_500),
            ],
            [$this->promotion('2026-11-01T12:00:00Z', '2026-11-10T12:00:00Z', 50)],
        ));
    }

    public function testWithoutAPriceBeforeTheStartThereIsNone(): void
    {
        self::assertNull($this->lowest([], []));
        self::assertNull($this->lowest([], [$this->promotion('2026-11-10T12:00:00Z', '2026-11-20T12:00:00Z', 20)]));
        // A price set at the start or after it is no price before the promotion.
        self::assertNull($this->lowest([$this->price(self::START, 10_000), $this->price('2026-12-01T12:00:00Z', 9_000)], []));
    }

    public function testAnEntryExactlyAtTheStartOfTheWindowCountsAndReplacesTheOneBefore(): void
    {
        self::assertSame(12_000, $this->lowest([
            $this->price('2026-10-31T11:59:59Z', 10_000),
            $this->price(self::WINDOW_START, 12_000),
        ], []));
        self::assertSame(12_000, $this->lowest([$this->price(self::WINDOW_START, 12_000)], []));
    }

    /**
     * A promotion „od teraz” planned at 11:59:59.6 starts at 12:00:00 (startOfNow); a price saved in that second has
     * changed_at 11:59:59 (cut to the second), so it was the price for the last second before the promotion.
     */
    public function testAnEntryInTheSecondOfAPromotionStartingNowCountsAndOneAtTheStartDoesNot(): void
    {
        self::assertSame(8_000, $this->lowest([
            $this->price('2026-10-01T10:00:00Z', 10_000),
            $this->price('2026-11-30T11:59:59Z', 8_000),
            $this->price(self::START, 5_000),
        ], []));
    }

    public function testOfTwoEntriesOfTheSameMomentTheLaterOneIsThePrice(): void
    {
        self::assertSame(11_000, $this->lowest([
            $this->price('2026-11-10T12:00:00Z', 9_000),
            $this->price('2026-11-10T12:00:00Z', 11_000),
        ], []));
    }

    public function testTheHistoryNeedNotBeInOrder(): void
    {
        self::assertSame(12_000, $this->lowest([
            $this->price(self::WINDOW_START, 12_000),
            $this->price('2026-10-01T10:00:00Z', 10_000),
        ], []));
    }

    public function testAPromotionOfACategoryCountsOnlyWhileTheProductIsInIt(): void
    {
        // The product joined the category on 11-15 and left it on 11-20; the promotion of the category ran 11-10..11-25.
        $membership = new CategoryMembership(
            [self::PRODUCT => [self::OTHER_CATEGORY]],
            [
                ['productId' => self::PRODUCT, 'before' => [self::OTHER_CATEGORY], 'at' => new \DateTimeImmutable('2026-11-15T12:00:00Z')],
                ['productId' => self::PRODUCT, 'before' => [self::CATEGORY], 'at' => new \DateTimeImmutable('2026-11-20T12:00:00Z')],
            ],
            [],
            [],
        );

        self::assertSame(8_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [$this->promotion('2026-11-10T12:00:00Z', '2026-11-25T12:00:00Z', 20, self::CATEGORY)],
            $membership,
        ));
        // Without the stay in the category the promotion never covered the product.
        self::assertSame(10_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [$this->promotion('2026-11-10T12:00:00Z', '2026-11-25T12:00:00Z', 20, self::CATEGORY)],
            new CategoryMembership([self::PRODUCT => [self::OTHER_CATEGORY]], [], [], []),
        ));
    }

    public function testAPromotionOfACategoryCoversTheProductOnlyForTheTimeItWasInItsSubtree(): void
    {
        // The product is in the child now. The child was under the promoted category only before 11-12.
        $membership = new CategoryMembership(
            [self::PRODUCT => [self::OTHER_CATEGORY]],
            [],
            [self::OTHER_CATEGORY => null],
            [['categoryId' => self::OTHER_CATEGORY, 'before' => self::CATEGORY, 'at' => new \DateTimeImmutable('2026-11-12T12:00:00Z')]],
        );

        // 11-10..11-12 is covered (20% of 10000), 11-12..11-25 is not: the lowest of the window is 8000.
        self::assertSame(8_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [$this->promotion('2026-11-10T12:00:00Z', '2026-11-25T12:00:00Z', 20, self::CATEGORY)],
            $membership,
        ));
        // A promotion that started after the move never covered it.
        self::assertSame(10_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [$this->promotion('2026-11-13T12:00:00Z', '2026-11-25T12:00:00Z', 20, self::CATEGORY)],
            $membership,
        ));
    }

    public function testOverlappingPromotionsGiveTheirLowestPriceAtEveryMoment(): void
    {
        self::assertSame(6_000, $this->lowest(
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [
                $this->promotion('2026-11-10T12:00:00Z', '2026-11-20T12:00:00Z', 20),
                $this->promotion('2026-11-15T12:00:00Z', '2026-11-25T12:00:00Z', 40),
            ],
        ));
    }

    public function testAnAmountPromotionIsReadAsAnAmountAndAnAmountAtThePriceLowersNothing(): void
    {
        $amount = static fn (int $grosze): CatalogPromotion => new CatalogPromotion(PromotionId::fromString(self::id(1)), PromotionBenefit::of(BenefitKind::Amount, $grosze), Combinations::defaultsFor(DiscountType::Catalog));
        $period = PromotionPeriod::of(new \DateTimeImmutable('2026-11-10T12:00:00Z'), new \DateTimeImmutable('2026-11-20T12:00:00Z'));

        self::assertSame(7_500, $this->lowest([$this->price('2026-10-01T10:00:00Z', 10_000)], [new PriorPromotion($period, $amount(2_500))]));
        self::assertSame(10_000, $this->lowest([$this->price('2026-10-01T10:00:00Z', 10_000)], [new PriorPromotion($period, $amount(10_000))]));
    }

    public function testOverlappingPromotionsHoldingThePriceForMoreThanNinetyDaysLookBeforeTheFirstOne(): void
    {
        // 20% of 10000 = 8000 without a gap from 07-01 (two promotions of 90 days): one reduction since 07-01, so the
        // window is [06-01, 07-01), when the price was 10000.
        $history = [$this->price('2026-05-01T10:00:00Z', 10_000)];
        $promotions = [
            $this->promotion('2026-07-01T12:00:00Z', '2026-09-29T12:00:00Z', 20),
            $this->promotion('2026-09-15T12:00:00Z', '2026-12-14T12:00:00Z', 20),
        ];

        self::assertSame(10_000, $this->lowestFor(GrossPrice::pln(8_000), $history, $promotions, new \DateTimeImmutable('@0')));
    }

    public function testAStretchOrWindowBeforeTheHorizonOfTheInputAsksForAnEarlierOne(): void
    {
        $promotions = [
            $this->promotion('2026-07-01T12:00:00Z', '2026-09-29T12:00:00Z', 20),
            $this->promotion('2026-09-15T12:00:00Z', '2026-12-14T12:00:00Z', 20),
        ];

        // The horizon is 08-02: the stretch reaches it, and the variant had a price before it.
        self::assertFalse($this->lowestFor(GrossPrice::pln(8_000), [$this->price('2026-05-01T10:00:00Z', 10_000)], $promotions));
        $now = new \DateTimeImmutable(self::START);
        self::assertEquals(new \DateTimeImmutable('2026-04-04T12:00:00Z'), LowestPriorPrice::earlier(LowestPriorPrice::horizon($now), $now));
        // Each next read reaches twice as far before now: 480 days.
        self::assertEquals(new \DateTimeImmutable('2025-08-07T12:00:00Z'), LowestPriorPrice::earlier(new \DateTimeImmutable('2026-04-04T12:00:00Z'), $now));
        // Without a price before the horizon nothing earlier can count: the first price starts the stretch.
        self::assertNull($this->lowestFor(GrossPrice::pln(8_000), [$this->price('2026-08-10T10:00:00Z', 10_000)], $promotions));
    }

    public function testABreakInTheReductionStartsANewStretchWhoseWindowHoldsTheEarlierReduction(): void
    {
        // 8000 until 09-01, 10000 for nine days, 8000 again from 09-10 by a new promotion: the window is [08-11, 09-10).
        self::assertSame(8_000, $this->lowestFor(
            GrossPrice::pln(8_000),
            [$this->price('2026-05-01T10:00:00Z', 10_000)],
            [
                $this->promotion('2026-07-01T12:00:00Z', '2026-09-01T12:00:00Z', 20),
                $this->promotion('2026-09-10T12:00:00Z', '2026-12-08T12:00:00Z', 20),
            ],
            new \DateTimeImmutable('@0'),
        ));
        // A break of a second is a break too.
        self::assertSame(8_000, $this->lowestFor(
            GrossPrice::pln(8_000),
            [$this->price('2026-05-01T10:00:00Z', 10_000)],
            [
                $this->promotion('2026-07-01T12:00:00Z', '2026-09-10T12:00:00Z', 20),
                $this->promotion('2026-09-10T12:00:01Z', '2026-12-08T12:00:00Z', 20),
            ],
            new \DateTimeImmutable('@0'),
        ));
    }

    public function testAChangeOfTheEffectivePriceDuringALongReductionStartsTheStretchAtTheChange(): void
    {
        // 20% from 07-01 to 12-20; the catalog price rises to 12000 on 10-01, so 9600 is in force since then and the
        // window [09-01, 10-01) holds 8000.
        self::assertSame(8_000, $this->lowestFor(
            GrossPrice::pln(9_600),
            [$this->price('2026-05-01T10:00:00Z', 10_000), $this->price('2026-10-01T12:00:00Z', 12_000)],
            [$this->promotion('2026-07-01T12:00:00Z', '2026-09-29T12:00:00Z', 20), $this->promotion('2026-09-20T12:00:00Z', '2026-12-18T12:00:00Z', 20)],
            new \DateTimeImmutable('@0'),
        ));
    }

    public function testACurrentPriceThatEqualsAnEarlierOneInAnUnbrokenStretchLooksBeforeTheStretch(): void
    {
        // 20% of 10000 = 8000 on 11-10..11-20 and, with no gap, 20% again by another promotion 11-20..now.
        self::assertSame(10_000, $this->lowestFor(
            GrossPrice::pln(8_000),
            [$this->price('2026-10-01T10:00:00Z', 10_000)],
            [
                $this->promotion('2026-11-10T12:00:00Z', '2026-11-20T12:00:00Z', 20),
                $this->promotion('2026-11-20T12:00:00Z', '2026-12-20T12:00:00Z', 20),
            ],
        ));
    }

    /**
     * The promotion in force at "now" (an hour after the start) is the 90% of the catalog price of that moment, so the
     * current price is a function of the history; the earlier promotions are the test's input.
     *
     * @param list<PriorPrice>     $history
     * @param list<PriorPromotion> $promotions
     */
    private function lowest(array $history, array $promotions, ?CategoryMembership $membership = null): ?int
    {
        $now = new \DateTimeImmutable(self::START)->modify('+1 hour');
        $current = new \DateTimeImmutable(self::START);
        $starting = new PriorPromotion(PromotionPeriod::of($current, $current->modify('+10 days')), self::percent(99, 90));
        $catalog = null;
        usort($history, static fn (PriorPrice $a, PriorPrice $b): int => $a->changedAt <=> $b->changedAt);
        foreach ($history as $entry) {
            if ($entry->changedAt <= $now) {
                $catalog = $entry->gross;
            }
        }
        $price = null === $catalog ? GrossPrice::pln(1) : EffectivePrice::best($catalog, [$starting->promotion])[0];

        $lowest = LowestPriorPrice::of($now, $price, $history, [...$promotions, $starting], $membership, self::PRODUCT);
        self::assertNotFalse($lowest, 'the history of these cases is within the first read');

        return $lowest?->amount();
    }

    /**
     * @param list<PriorPrice>     $history
     * @param list<PriorPromotion> $promotions
     */
    private function lowestFor(GrossPrice $current, array $history, array $promotions, ?\DateTimeImmutable $horizon = null): int|false|null
    {
        $lowest = LowestPriorPrice::of(new \DateTimeImmutable(self::START), $current, $history, $promotions, null, self::PRODUCT, $horizon);

        return false === $lowest ? false : $lowest?->amount();
    }

    private static function id(int $n): string
    {
        return \sprintf('%08d-0000-7000-8000-000000000000', $n);
    }

    private static function percent(int $n, int $percent): CatalogPromotion
    {
        return new CatalogPromotion(PromotionId::fromString(self::id($n)), PromotionBenefit::percent(PercentOff::of($percent)), Combinations::defaultsFor(DiscountType::Catalog));
    }

    private function price(string $changedAt, int $gross): PriorPrice
    {
        return new PriorPrice(new \DateTimeImmutable($changedAt), GrossPrice::pln($gross));
    }

    private function promotion(string $startsAt, string $endsAt, int $percent, ?string $categoryId = null): PriorPromotion
    {
        return new PriorPromotion(PromotionPeriod::of(new \DateTimeImmutable($startsAt), new \DateTimeImmutable($endsAt)), self::percent(random_int(100, 999_999), $percent), $categoryId);
    }
}

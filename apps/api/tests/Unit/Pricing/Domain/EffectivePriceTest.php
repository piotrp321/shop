<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Domain;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\PriceBreakdown;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\EffectivePrice;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Tax\PolishVatRates;
use App\Pricing\Domain\Tax\TaxClass;
use App\Pricing\Domain\Tax\VatRate;
use PHPUnit\Framework\TestCase;

final class EffectivePriceTest extends TestCase
{
    public function testWithoutAnActivePromotionItIsTheCatalogPrice(): void
    {
        $catalog = $this->catalog(12_300, 'standard', 2300);

        $effective = EffectivePrice::of($catalog, new PolishVatRates(), []);

        self::assertNotNull($effective);
        self::assertTrue($effective->breakdown()->equals($catalog->breakdown()));
        self::assertSame(12_300, $effective->regularGross()->amount());
    }

    public function testInAnActivePromotionItIsThePromotionalGrossWithNetAndVatAtTheRateOfTheCatalogPrice(): void
    {
        $catalog = $this->catalog(5_490, 'printed_book', 500);

        $effective = EffectivePrice::of($catalog, new PolishVatRates(), [self::percent('a', 20)]);

        self::assertNotNull($effective);
        // 5490 − floor(5490 × 20 / 100) = 4392; net 4392 / 1.05 = 4182.86 → 4183, VAT 209.
        self::assertTrue($effective->breakdown()->equals(PriceBreakdown::fromGross(GrossPrice::pln(4_392), VatRate::fromBasisPoints(500))));
        self::assertSame([4_183, 209], [$effective->breakdown()->net()->amount(), $effective->breakdown()->vat()->amount()]);
        self::assertSame(5_490, $effective->regularGross()->amount());
    }

    public function testACatalogPriceAtARateThatIsNoLongerTheRateOfItsClassHasNoEffectivePriceAlsoInAPromotion(): void
    {
        // Stored at 8%, while the standard class is at 23% today.
        $outdated = $this->catalog(10_800, 'standard', 800);
        $withoutRate = $this->catalog(10_800, 'unknown_class', 2300);

        self::assertNull(EffectivePrice::of($outdated, new PolishVatRates(), []));
        self::assertNull(EffectivePrice::of($outdated, new PolishVatRates(), [self::percent('a', 20)]));
        self::assertNull(EffectivePrice::of($withoutRate, new PolishVatRates(), [self::percent('a', 20)]));
    }

    public function testAnAmountPromotionTakesTheAmountOffTheGross(): void
    {
        $effective = EffectivePrice::of($this->catalog(12_300, 'standard', 2300), new PolishVatRates(), [self::amount('a', 2_000)]);

        self::assertNotNull($effective);
        self::assertSame([10_300, 12_300], [$effective->breakdown()->gross()->amount(), $effective->regularGross()->amount()]);
    }

    public function testOfOverlappingPromotionsTheLowestPriceWinsNeverASum(): void
    {
        // 20% of 10000 = 8000; an amount of 3000 gives 7000; 10% gives 9000.
        $effective = EffectivePrice::of($this->catalog(10_000, 'standard', 2300), new PolishVatRates(), [self::percent('a', 20), self::amount('b', 3_000), self::percent('c', 10)]);

        self::assertNotNull($effective);
        self::assertSame(7_000, $effective->breakdown()->gross()->amount());
        self::assertSame(self::id('b'), $effective->promotion()?->id->toString());
    }

    public function testAnAmountAtOrAboveThePriceIsPassedOverAndThePriceStaysWithoutAPromotion(): void
    {
        $catalog = $this->catalog(5_000, 'standard', 2300);

        foreach ([5_000, 6_000] as $amount) {
            $effective = EffectivePrice::of($catalog, new PolishVatRates(), [self::amount('a', $amount)]);

            self::assertNotNull($effective);
            self::assertSame(5_000, $effective->breakdown()->gross()->amount());
            self::assertNull($effective->promotion());
        }
        $effective = EffectivePrice::of($catalog, new PolishVatRates(), [self::amount('a', 6_000), self::percent('b', 10)]);
        self::assertSame(4_500, $effective?->breakdown()->gross()->amount(), 'another promotion still applies');
    }

    public function testOfTheSamePriceThePromotionThatCombinesWithMoreKindsWinsThenTheLowerId(): void
    {
        $few = new CatalogPromotion(PromotionId::fromString(self::id('a')), PromotionBenefit::percent(PercentOff::of(10)), Combinations::of(DiscountType::Catalog, false, false, false, false));
        $many = new CatalogPromotion(PromotionId::fromString(self::id('b')), PromotionBenefit::percent(PercentOff::of(10)), Combinations::of(DiscountType::Catalog, true, true, true, true));
        $manyToo = new CatalogPromotion(PromotionId::fromString(self::id('c')), PromotionBenefit::percent(PercentOff::of(10)), Combinations::of(DiscountType::Catalog, true, true, true, true));
        $catalog = $this->catalog(10_000, 'standard', 2300);

        self::assertSame(self::id('b'), EffectivePrice::of($catalog, new PolishVatRates(), [$few, $manyToo, $many])?->promotion()?->id->toString());
        self::assertSame(self::id('b'), EffectivePrice::of($catalog, new PolishVatRates(), [$manyToo, $many, $few])?->promotion()?->id->toString());
    }

    private static function id(string $letter): string
    {
        return str_repeat($letter, 8).'-0000-7000-8000-000000000000';
    }

    private static function percent(string $letter, int $percent): CatalogPromotion
    {
        return new CatalogPromotion(PromotionId::fromString(self::id($letter)), PromotionBenefit::percent(PercentOff::of($percent)), Combinations::defaultsFor(DiscountType::Catalog));
    }

    private static function amount(string $letter, int $amount): CatalogPromotion
    {
        return new CatalogPromotion(PromotionId::fromString(self::id($letter)), PromotionBenefit::of(BenefitKind::Amount, $amount), Combinations::defaultsFor(DiscountType::Catalog));
    }

    private function catalog(int $gross, string $taxClass, int $basisPoints): VariantPrice
    {
        return VariantPrice::reconstitute(
            VariantId::fromString('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60'),
            PriceBreakdown::fromGross(GrossPrice::pln($gross), VatRate::fromBasisPoints($basisPoints)),
            TaxClass::fromString($taxClass),
            1,
            new \DateTimeImmutable(),
        );
    }
}

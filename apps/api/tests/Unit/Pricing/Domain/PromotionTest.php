<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Domain;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\CategoryId;
use App\Pricing\Domain\Promotion\InvalidPromotion;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionActor;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionNotEditable;
use App\Pricing\Domain\Promotion\PromotionPeriod;
use App\Pricing\Domain\Promotion\PromotionStatus;
use App\Pricing\Domain\Promotion\PromotionType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PromotionTest extends TestCase
{
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a00';
    private const string A = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a01';
    private const string B = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a02';
    private const string C = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a03';
    /** The moment of the calls, with a fraction of a second. */
    private const string NOW = '2026-11-10T12:00:00.400000Z';

    public function testStatusFollowsTheTimeAroundThePeriod(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        self::assertSame(PromotionStatus::Planned, $promotion->status(new \DateTimeImmutable('2026-11-10T23:59:59.999999Z')));
        self::assertSame(PromotionStatus::Active, $promotion->status(new \DateTimeImmutable('2026-11-11T00:00:00Z')));
        self::assertSame(PromotionStatus::Active, $promotion->status(new \DateTimeImmutable('2026-11-20T23:59:59.999999Z')));
        self::assertSame(PromotionStatus::Ended, $promotion->status(new \DateTimeImmutable('2026-11-21T00:00:00Z')));
    }

    public function testPlanKeepsAFutureStartAndRecordsTheActor(): void
    {
        $actor = PromotionActor::staff('sub-1', 'Anna Marketing');
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            '  Jesień w górach ',
            PromotionBenefit::percent(PercentOff::of(20)),
            new \DateTimeImmutable('2026-11-11T00:00:00+01:00'),
            new \DateTimeImmutable('2026-11-21T00:00:00+01:00'),
            self::variants(self::A, self::B),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            $actor,
            self::now(),
        );

        self::assertSame(self::ID, $promotion->id()->toString());
        self::assertSame('Jesień w górach', $promotion->name());
        self::assertSame(20, $promotion->benefit()->percentOff()?->value());
        self::assertSame('2026-11-10T23:00:00+00:00', $promotion->period()->startsAt()->format(\DATE_ATOM));
        self::assertSame('2026-11-20T23:00:00+00:00', $promotion->period()->endsAt()->format(\DATE_ATOM));
        self::assertSame([self::A, self::B], self::ids($promotion->variantIds()));
        self::assertSame($actor, $promotion->createdBy());
        self::assertSame($actor, $promotion->updatedBy());
        self::assertEquals(self::now(), $promotion->createdAt());
        self::assertEquals(self::now(), $promotion->updatedAt());
        self::assertSame(1, $promotion->version());
        self::assertSame(PromotionStatus::Planned, $promotion->status(self::now()));
    }

    public function testTheStartOfNowIsTheNextWholeSecond(): void
    {
        self::assertSame('2026-11-10T12:00:01.000000+00:00', Promotion::startOfNow(self::now())->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('2026-11-10T12:00:01.000000+00:00', Promotion::startOfNow(new \DateTimeImmutable('2026-11-10T13:00:00+01:00'))->format('Y-m-d\TH:i:s.uP'));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function startsNowOrBefore(): iterable
    {
        yield 'no start' => [null];
        yield 'now' => [self::NOW];
        yield 'in the second of now, after it' => ['2026-11-10T12:00:00.900000Z'];
        yield 'an hour ago' => ['2026-11-10T11:00:00Z'];
        yield 'a year ago' => ['2025-11-10T11:00:00Z'];
    }

    #[DataProvider('startsNowOrBefore')]
    public function testPlanMovesAStartAtOrBeforeNowToTheStartOfNow(?string $startsAt): void
    {
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Od teraz',
            PromotionBenefit::percent(PercentOff::of(10)),
            null === $startsAt ? null : new \DateTimeImmutable($startsAt),
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );

        self::assertSame('2026-11-10T12:00:01+00:00', $promotion->period()->startsAt()->format(\DATE_ATOM));
        self::assertSame(PromotionStatus::Planned, $promotion->status(self::now()));
        self::assertSame(PromotionStatus::Active, $promotion->status(new \DateTimeImmutable('2026-11-10T12:00:01Z')));
        self::assertNull($promotion->createdBy());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endsNowOrBefore(): iterable
    {
        yield 'now' => [self::NOW];
        yield 'in the second of now' => ['2026-11-10T12:00:00.900000Z'];
        yield 'yesterday' => ['2026-11-09T12:00:00Z'];
    }

    #[DataProvider('endsNowOrBefore')]
    public function testPlanRefusesAnEndAtOrBeforeNow(string $endsAt): void
    {
        $this->expectInvalid(InvalidPromotion::ENDS_AT, static fn () => Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Za późno',
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable($endsAt),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        ));
    }

    public function testPlanRefusesAnEndThatLeavesNoSecondAfterTheStartOfNow(): void
    {
        // The end is in the future, but not after the start of now.
        $this->expectInvalid(InvalidPromotion::ENDS_AT, static fn () => Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Za krótko',
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-11-10T12:00:01Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        ));
    }

    public function testAPromotionLastsAtMost90Days(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2027-02-09T00:00:00Z');
        self::assertSame('2027-02-09T00:00:00+00:00', $promotion->period()->endsAt()->format(\DATE_ATOM));

        $this->expectInvalid(InvalidPromotion::ENDS_AT, fn () => $this->planned('2026-11-11T00:00:00Z', '2027-02-09T00:00:01Z'));
    }

    public function testNinetyDaysCountFromTheStartOfNowForAPromotionFromNow(): void
    {
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Długa',
            PromotionBenefit::percent(PercentOff::of(10)),
            new \DateTimeImmutable('2026-10-01T00:00:00Z'),
            new \DateTimeImmutable('2027-02-08T12:00:01Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );

        self::assertSame('2026-11-10T12:00:01+00:00', $promotion->period()->startsAt()->format(\DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'only spaces' => ['   '];
        yield '101 characters' => [str_repeat('ą', 101)];
        yield 'a new line' => ["Jesień\nw górach"];
        yield 'a tab' => ["Jesień\tw górach"];
        yield 'a NUL inside' => ["Jesień\0w górach"];
        yield 'invalid UTF-8' => ["Jesie\xC5"];
        yield 'only no-break spaces' => ["\u{A0}\u{A0}"];
        yield 'only an em space' => ["\u{2003}"];
        yield 'only an ideographic space' => ["\u{3000}"];
        yield 'only a zero width space' => ["\u{200B}"];
        yield 'a mix of Unicode spaces' => ["\u{A0}\u{3000}\u{200B} \u{2003}"];
        yield 'a line separator inside' => ["a\u{2028}b"];
        yield 'a paragraph separator inside' => ["a\u{2029}b"];
        yield '101 characters between no-break spaces' => ["\u{A0}".str_repeat('ą', 101)."\u{A0}"];
        yield 'only a hangul filler, which is not seen' => ["\u{3164}"];
        yield 'only a joiner and a mark of direction' => ["\u{200D}\u{200E}"];
        yield 'a C1 control character inside' => ["a\u{9F}b"];
        yield 'a next line inside' => ["a\u{85}b"];
        yield 'a line separator at the end, which trimming would drop' => ["Promo\u{2028}"];
        yield 'a paragraph separator at the end, which trimming would drop' => ["Promo\u{2029}"];
        yield 'a NUL at the end, which trimming would drop' => ["Promo\0"];
    }

    #[DataProvider('invalidNames')]
    public function testTheNameHas1To100CharactersWithoutControlCharacters(string $name): void
    {
        $this->expectInvalid(InvalidPromotion::NAME, static fn () => Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            $name,
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        ));
    }

    public function testTheNameIsTrimmedAtBothEndsOfUnicodeSpacesAndInvisibleFormatCharacters(): void
    {
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            "\u{A0}\u{3000}\u{200B} Promo \u{2003}\u{FEFF}\u{A0}",
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );

        self::assertSame('Promo', $promotion->name());
    }

    public function testANameKeepsFormatCharactersAndSpacesInside(): void
    {
        $name = "Rodzina \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{A0}zimą";
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            $name,
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );

        self::assertSame($name, $promotion->name());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesToKeep(): iterable
    {
        yield 'the flag of England at the end' => ["Wyprzedaż \u{1F3F4}\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}\u{E007F}"];
        yield 'an emoji with a joiner at the end' => ["Wyprzedaż \u{1F469}\u{200D}\u{1F4BB}"];
        yield 'a heart with a variation selector at the end' => ["Wyprzedaż \u{2764}\u{FE0F}"];
        yield 'Polish letters' => ['Zażółć gęślą jaźń'];
    }

    #[DataProvider('namesToKeep')]
    public function testANameEndingWithAFormatCharacterOfAVisibleOneIsKeptAsItIs(string $name): void
    {
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            $name,
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );
        self::assertSame($name, $promotion->name());

        $revised = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');
        $revised->revise(PromotionType::Catalog, $name, PromotionBenefit::percent(PercentOff::of(10)), null, new \DateTimeImmutable('2026-11-21T00:00:00Z'), self::variants(self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, self::now());
        self::assertSame($name, $revised->name());
    }

    #[DataProvider('invalidNames')]
    public function testReviseRefusesTheSameInvalidNames(string $name): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        $this->expectInvalid(InvalidPromotion::NAME, static fn () => $promotion->revise(PromotionType::Catalog, $name, PromotionBenefit::percent(PercentOff::of(10)), null, new \DateTimeImmutable('2026-11-21T00:00:00Z'), self::variants(self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, self::now()));
    }

    public function testReviseTrimsTheNameOfUnicodeSpaces(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        $promotion->revise(PromotionType::Catalog, "\u{A0}Nowa\u{3000}", PromotionBenefit::percent(PercentOff::of(10)), null, new \DateTimeImmutable('2026-11-21T00:00:00Z'), self::variants(self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, self::now());

        self::assertSame('Nowa', $promotion->name());
    }

    public function testANameOf100CharactersIsAccepted(): void
    {
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            str_repeat('ą', 100),
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );

        self::assertSame(100, mb_strlen($promotion->name()));
    }

    public function testANameOf100CharactersBetweenUnicodeSpacesIsStoredWithoutThem(): void
    {
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            "\u{A0}".str_repeat('ą', 100)."\u{3000}",
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );

        self::assertSame(str_repeat('ą', 100), $promotion->name());
    }

    public function testAPromotionHas1To1000Variants(): void
    {
        $thousand = array_map(static fn (int $i): string => \sprintf('0192f0c4-7c1a-7c4e-9a6e-%012x', $i), range(1, 1000));
        $promotion = Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Tysiąc',
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(...$thousand),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );
        self::assertCount(1000, $promotion->variantIds());

        $this->expectInvalid(InvalidPromotion::VARIANT_IDS, static fn () => Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Pusta',
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            [],
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        ));
        $this->expectInvalid(InvalidPromotion::VARIANT_IDS, static fn () => Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Za dużo',
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(...[...$thousand, '0192f0c4-7c1a-7c4e-9a6e-ffffffffffff']),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        ));
    }

    public function testAVariantIsInAPromotionOnce(): void
    {
        $this->expectInvalid(InvalidPromotion::VARIANT_IDS, static fn () => Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Powtórka',
            PromotionBenefit::percent(PercentOff::of(10)),
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(self::A, self::B, self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        ));
    }

    public function testReviseOfAPlannedPromotionChangesEverything(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');
        $actor = PromotionActor::staff('sub-2', 'Bartek Admin');
        $later = new \DateTimeImmutable('2026-11-10T13:00:00Z');

        $periodChanged = $promotion->revise(PromotionType::Catalog, 'Zima', PromotionBenefit::percent(PercentOff::of(35)), new \DateTimeImmutable('2026-11-12T00:00:00Z'), new \DateTimeImmutable('2026-11-30T00:00:00Z'), self::variants(self::C, self::B), null, null, Combinations::defaultsFor(DiscountType::Catalog), $actor, $later);

        self::assertTrue($periodChanged);
        self::assertSame('Zima', $promotion->name());
        self::assertSame(35, $promotion->benefit()->percentOff()?->value());
        self::assertSame('2026-11-12T00:00:00+00:00', $promotion->period()->startsAt()->format(\DATE_ATOM));
        self::assertSame('2026-11-30T00:00:00+00:00', $promotion->period()->endsAt()->format(\DATE_ATOM));
        self::assertSame([self::C, self::B], self::ids($promotion->variantIds()));
        self::assertSame($actor, $promotion->updatedBy());
        self::assertNull($promotion->createdBy(), 'the creator stays');
        self::assertEquals($later, $promotion->updatedAt());
        self::assertEquals(self::now(), $promotion->createdAt());
        self::assertSame(2, $promotion->version());
    }

    public function testReviseOfAPlannedPromotionMayStartItNow(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        self::assertTrue($promotion->revise(PromotionType::Catalog, 'Od teraz', PromotionBenefit::percent(PercentOff::of(10)), null, new \DateTimeImmutable('2026-11-21T00:00:00Z'), self::variants(self::A, self::B), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, self::now()));

        self::assertSame('2026-11-10T12:00:01+00:00', $promotion->period()->startsAt()->format(\DATE_ATOM));
    }

    public function testReviseWithTheSamePeriodTellsThePeriodDidNotChange(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        self::assertFalse($promotion->revise(PromotionType::Catalog, 'Nowa nazwa', PromotionBenefit::percent(PercentOff::of(15)), new \DateTimeImmutable('2026-11-11T01:00:00+01:00'), new \DateTimeImmutable('2026-11-21T00:00:00.7Z'), self::variants(self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, self::now()));
        self::assertSame(2, $promotion->version(), 'a revise always moves the version');
    }

    public function testReviseOfAPlannedPromotionRefusesAnEndAtOrBeforeNow(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        $this->expectInvalid(InvalidPromotion::ENDS_AT, static fn () => $promotion->revise(PromotionType::Catalog, 'X', PromotionBenefit::percent(PercentOff::of(10)), null, self::now(), self::variants(self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, self::now()));
    }

    public function testReviseOfAnActivePromotionChangesTheNameAndTheEnd(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');
        $during = new \DateTimeImmutable('2026-11-15T08:00:00Z');
        $actor = PromotionActor::staff('sub-3', 'Celina');

        $periodChanged = $promotion->revise(PromotionType::Catalog, 'Przedłużona', PromotionBenefit::percent(PercentOff::of(20)), new \DateTimeImmutable('2026-11-11T00:00:00Z'), new \DateTimeImmutable('2026-12-01T00:00:00Z'), self::variants(self::B, self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), $actor, $during);

        self::assertTrue($periodChanged);
        self::assertSame('Przedłużona', $promotion->name());
        self::assertSame('2026-11-11T00:00:00+00:00', $promotion->period()->startsAt()->format(\DATE_ATOM));
        self::assertSame('2026-12-01T00:00:00+00:00', $promotion->period()->endsAt()->format(\DATE_ATOM));
        self::assertSame([self::A, self::B], self::ids($promotion->variantIds()), 'the same variants in another order are no change');
        self::assertSame($actor, $promotion->updatedBy());
        self::assertEquals($during, $promotion->updatedAt());
    }

    public function testAnActivePromotionCanEndEarlierInTheFuture(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        self::assertTrue($promotion->revise(PromotionType::Catalog, 'Krótsza', PromotionBenefit::percent(PercentOff::of(20)), new \DateTimeImmutable('2026-11-11T00:00:00Z'), new \DateTimeImmutable('2026-11-16T00:00:00Z'), self::variants(self::A, self::B), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, new \DateTimeImmutable('2026-11-15T08:00:00Z')));

        self::assertSame('2026-11-16T00:00:00+00:00', $promotion->period()->endsAt()->format(\DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endsBeforeOrAtTheMomentOfTheRevise(): iterable
    {
        yield 'now' => ['2026-11-15T08:00:00.250000Z'];
        yield 'in the second of now' => ['2026-11-15T08:00:00.900000Z'];
        yield 'an hour ago' => ['2026-11-15T07:00:00Z'];
        yield 'before the start' => ['2026-11-01T00:00:00Z'];
    }

    #[DataProvider('endsBeforeOrAtTheMomentOfTheRevise')]
    public function testAnEndAtOrBeforeNowEndsAnActivePromotionAtTheStartOfNow(string $endsAt): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');
        $now = new \DateTimeImmutable('2026-11-15T08:00:00.250000Z');

        self::assertTrue($promotion->revise(PromotionType::Catalog, 'Zakończona', PromotionBenefit::percent(PercentOff::of(20)), new \DateTimeImmutable('2026-11-11T00:00:00Z'), new \DateTimeImmutable($endsAt), self::variants(self::A, self::B), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, $now));

        self::assertSame('2026-11-15T08:00:01+00:00', $promotion->period()->endsAt()->format(\DATE_ATOM));
        self::assertSame(PromotionStatus::Active, $promotion->status($now));
        self::assertSame(PromotionStatus::Ended, $promotion->status(new \DateTimeImmutable('2026-11-15T08:00:01Z')));
    }

    public function testTheEndOfAnActivePromotionStays90DaysFromItsStart(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');
        $during = new \DateTimeImmutable('2026-11-15T08:00:00Z');

        $this->expectInvalid(InvalidPromotion::ENDS_AT, static fn () => $promotion->revise(PromotionType::Catalog, 'X', PromotionBenefit::percent(PercentOff::of(20)), new \DateTimeImmutable('2026-11-11T00:00:00Z'), new \DateTimeImmutable('2027-02-09T00:00:01Z'), self::variants(self::A, self::B), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, $during));
    }

    /**
     * @return iterable<string, array{int, string|null, list<string>}>
     */
    public static function changesOfAnActivePromotionOtherThanNameAndEnd(): iterable
    {
        yield 'the percent' => [25, '2026-11-11T00:00:00Z', [self::A, self::B]];
        yield 'the start' => [20, '2026-11-12T00:00:00Z', [self::A, self::B]];
        yield 'the start from now' => [20, null, [self::A, self::B]];
        yield 'a variant added' => [20, '2026-11-11T00:00:00Z', [self::A, self::B, self::C]];
        yield 'a variant removed' => [20, '2026-11-11T00:00:00Z', [self::A]];
        yield 'a variant replaced' => [20, '2026-11-11T00:00:00Z', [self::A, self::C]];
    }

    /**
     * @param list<string> $variants
     */
    #[DataProvider('changesOfAnActivePromotionOtherThanNameAndEnd')]
    public function testAnActivePromotionChangesOnlyItsNameAndEnd(int $percent, ?string $startsAt, array $variants): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        try {
            $promotion->revise(PromotionType::Catalog, 'Inna', PromotionBenefit::percent(PercentOff::of($percent)), null === $startsAt ? null : new \DateTimeImmutable($startsAt), new \DateTimeImmutable('2026-11-25T00:00:00Z'), self::variants(...$variants), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, new \DateTimeImmutable('2026-11-15T08:00:00Z'));
            self::fail('The change must be refused.');
        } catch (PromotionNotEditable $notEditable) {
            self::assertSame(PromotionNotEditable::afterStart()->getMessage(), $notEditable->getMessage());
        }

        self::assertSame('Jesień', $promotion->name());
        self::assertSame('2026-11-21T00:00:00+00:00', $promotion->period()->endsAt()->format(\DATE_ATOM));
        self::assertSame(1, $promotion->version());
    }

    public function testAnEndedPromotionCannotBeRevised(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        $this->expectExceptionObject(PromotionNotEditable::ended());

        $promotion->revise(PromotionType::Catalog, 'Jesień', PromotionBenefit::percent(PercentOff::of(20)), new \DateTimeImmutable('2026-11-11T00:00:00Z'), new \DateTimeImmutable('2026-11-25T00:00:00Z'), self::variants(self::A, self::B), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, new \DateTimeImmutable('2026-11-21T00:00:00Z'));
    }

    public function testOnlyAPlannedPromotionIsDeletable(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        $promotion->assertDeletable(new \DateTimeImmutable('2026-11-10T23:59:59Z'));

        foreach (['2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z'] as $moment) {
            try {
                $promotion->assertDeletable(new \DateTimeImmutable($moment));
                self::fail('Only a planned promotion is deletable.');
            } catch (PromotionNotEditable $notEditable) {
                self::assertSame(PromotionNotEditable::notDeletable()->getMessage(), $notEditable->getMessage());
            }
        }
    }

    public function testNewVariantsAreTheOnesNotInThePromotion(): void
    {
        $promotion = $this->planned('2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z');

        self::assertSame([self::C], self::ids($promotion->newVariantsAmong(self::variants(self::B, self::C, self::A))));
    }

    public function testReconstituteRestoresTheStoredState(): void
    {
        $actor = PromotionActor::staff('sub-1', 'Anna');
        $promotion = Promotion::reconstitute(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Zapisana',
            PromotionBenefit::percent(PercentOff::of(5)),
            PromotionPeriod::of(new \DateTimeImmutable('2026-01-01T00:00:00Z'), new \DateTimeImmutable('2026-01-10T00:00:00Z')),
            self::variants(self::A),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            new \DateTimeImmutable('2025-12-01T00:00:00Z'),
            null,
            new \DateTimeImmutable('2025-12-02T00:00:00Z'),
            $actor,
            7,
        );

        self::assertSame(7, $promotion->version());
        self::assertSame('Zapisana', $promotion->name());
        self::assertNull($promotion->createdBy());
        self::assertSame($actor, $promotion->updatedBy());
        self::assertSame(PromotionStatus::Ended, $promotion->status(self::now()));
    }

    private function planned(string $startsAt, string $endsAt): Promotion
    {
        return Promotion::plan(
            PromotionId::fromString(self::ID),
            PromotionType::Catalog,
            'Jesień',
            PromotionBenefit::percent(PercentOff::of(20)),
            new \DateTimeImmutable($startsAt),
            new \DateTimeImmutable($endsAt),
            self::variants(self::A, self::B),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );
    }

    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01';

    /**
     * @param list<string> $variants
     */
    private function planTerms(PromotionType $type, PromotionBenefit $benefit, array $variants, ?string $category, ?int $minimum, ?Combinations $combinations = null): Promotion
    {
        return Promotion::plan(
            PromotionId::fromString(self::ID),
            $type,
            'Warunki',
            $benefit,
            null,
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            self::variants(...$variants),
            null === $category ? null : CategoryId::fromString($category),
            $minimum,
            $combinations ?? Combinations::defaultsFor(DiscountType::Catalog),
            null,
            self::now(),
        );
    }

    public function testACategoryPromotionHasTheCategoryAndNoVariants(): void
    {
        $promotion = $this->planTerms(PromotionType::Catalog, PromotionBenefit::of(BenefitKind::Amount, 2_000), [], self::CATEGORY, null);

        self::assertSame(self::CATEGORY, $promotion->categoryId()?->toString());
        self::assertSame([], $promotion->variantIds());
        self::assertSame(2_000, $promotion->benefit()->amountOff());
    }

    public function testACartPromotionHasAMinimumAndItsKindOfDiscountFollowsItsBenefit(): void
    {
        $percent = $this->planTerms(PromotionType::Cart, PromotionBenefit::percent(PercentOff::of(10)), [], null, 10_000, Combinations::defaultsFor(DiscountType::Cart));
        $free = $this->planTerms(PromotionType::Cart, PromotionBenefit::of(BenefitKind::FreeDelivery, null), [], null, 20_000, Combinations::of(DiscountType::FreeDelivery, true, true, true, true));

        self::assertSame(10_000, $percent->minimumOrderGross());
        self::assertSame(DiscountType::Cart, $percent->combinations()->own());
        self::assertSame(DiscountType::FreeDelivery, $free->combinations()->own(), 'the flag of the own kind is dropped');
        self::assertFalse($free->combinations()->freeDelivery);
        self::assertTrue($free->combinations()->cart);
    }

    /**
     * @return iterable<string, array{string, PromotionType, PromotionBenefit, list<string>, string|null, int|null}>
     */
    public static function invalidTerms(): iterable
    {
        $percent = PromotionBenefit::percent(PercentOff::of(10));
        $free = PromotionBenefit::of(BenefitKind::FreeDelivery, null);
        yield 'free delivery of a catalog promotion' => [InvalidPromotion::BENEFIT_KIND, PromotionType::Catalog, $free, [self::A], null, null];
        yield 'variants and a category' => [InvalidPromotion::VARIANT_IDS, PromotionType::Catalog, $percent, [self::A], self::CATEGORY, null];
        yield 'a catalog promotion with a minimum' => [InvalidPromotion::MINIMUM_ORDER, PromotionType::Catalog, $percent, [self::A], null, 10_000];
        yield 'a cart promotion with variants' => [InvalidPromotion::VARIANT_IDS, PromotionType::Cart, $percent, [self::A], null, 10_000];
        yield 'a cart promotion with a category' => [InvalidPromotion::VARIANT_IDS, PromotionType::Cart, $percent, [], self::CATEGORY, 10_000];
        yield 'a cart promotion without a minimum' => [InvalidPromotion::MINIMUM_ORDER, PromotionType::Cart, $percent, [], null, null];
        yield 'a cart promotion with a zero minimum' => [InvalidPromotion::MINIMUM_ORDER, PromotionType::Cart, $percent, [], null, 0];
        yield 'a minimum over the limit' => [InvalidPromotion::MINIMUM_ORDER, PromotionType::Cart, $percent, [], null, Promotion::MAX_MINIMUM_ORDER + 1];
        yield 'a minimum at the amount' => [InvalidPromotion::MINIMUM_ORDER, PromotionType::Cart, PromotionBenefit::of(BenefitKind::Amount, 5_000), [], null, 5_000];
    }

    /**
     * @param list<string> $variants
     */
    #[DataProvider('invalidTerms')]
    public function testTheTermsOfAPromotionAreRefusedAtTheirField(string $field, PromotionType $type, PromotionBenefit $benefit, array $variants, ?string $category, ?int $minimum): void
    {
        $this->expectInvalid($field, fn () => $this->planTerms($type, $benefit, $variants, $category, $minimum));
    }

    public function testAMinimumJustAboveTheAmountIsAccepted(): void
    {
        $promotion = $this->planTerms(PromotionType::Cart, PromotionBenefit::of(BenefitKind::Amount, 5_000), [], null, 5_001, Combinations::defaultsFor(DiscountType::Cart));

        self::assertSame(5_001, $promotion->minimumOrderGross());
    }

    public function testTheTypeOfAPromotionCannotChange(): void
    {
        $promotion = $this->planTerms(PromotionType::Catalog, PromotionBenefit::percent(PercentOff::of(10)), [self::A], null, null);

        $this->expectInvalid(InvalidPromotion::TYPE, static fn () => $promotion->revise(PromotionType::Cart, 'Warunki', PromotionBenefit::percent(PercentOff::of(10)), null, new \DateTimeImmutable('2026-12-01T00:00:00Z'), [], null, 10_000, Combinations::defaultsFor(DiscountType::Cart), null, self::now()));
    }

    public function testAPlannedPromotionChangesItsScopeAndCombinationsAnActiveOneOnlyItsNameAndEnd(): void
    {
        $promotion = $this->planTerms(PromotionType::Catalog, PromotionBenefit::percent(PercentOff::of(10)), [self::A], null, null);
        $endsAt = new \DateTimeImmutable('2026-12-01T00:00:00Z');

        $promotion->revise(PromotionType::Catalog, 'Warunki', PromotionBenefit::of(BenefitKind::Amount, 100), null, $endsAt, [], CategoryId::fromString(self::CATEGORY), null, Combinations::of(DiscountType::Catalog, false, false, true, true), null, self::now());
        self::assertSame([self::CATEGORY, []], [$promotion->categoryId()?->toString(), $promotion->variantIds()]);
        self::assertFalse($promotion->combinations()->cart);

        $active = Promotion::reconstitute(PromotionId::fromString(self::ID), PromotionType::Catalog, 'Trwa', PromotionBenefit::percent(PercentOff::of(10)), PromotionPeriod::of(new \DateTimeImmutable('2026-11-01T00:00:00Z'), $endsAt), self::variants(self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), new \DateTimeImmutable('2026-10-01T00:00:00Z'), null, new \DateTimeImmutable('2026-10-01T00:00:00Z'), null, 1);
        foreach ([
            static fn () => $active->revise(PromotionType::Catalog, 'Trwa', PromotionBenefit::of(BenefitKind::Amount, 100), new \DateTimeImmutable('2026-11-01T00:00:00Z'), $endsAt, self::variants(self::A), null, null, Combinations::defaultsFor(DiscountType::Catalog), null, self::now()),
            static fn () => $active->revise(PromotionType::Catalog, 'Trwa', PromotionBenefit::percent(PercentOff::of(10)), new \DateTimeImmutable('2026-11-01T00:00:00Z'), $endsAt, [], CategoryId::fromString(self::CATEGORY), null, Combinations::defaultsFor(DiscountType::Catalog), null, self::now()),
            static fn () => $active->revise(PromotionType::Catalog, 'Trwa', PromotionBenefit::percent(PercentOff::of(10)), new \DateTimeImmutable('2026-11-01T00:00:00Z'), $endsAt, self::variants(self::A), null, null, Combinations::of(DiscountType::Catalog, false, false, true, true), null, self::now()),
        ] as $change) {
            try {
                $change();
                self::fail('A started promotion keeps its terms.');
            } catch (PromotionNotEditable) {
                self::addToAssertionCount(1);
            }
        }
    }

    private function expectInvalid(string $field, \Closure $action): void
    {
        try {
            $action();
            self::fail('The promotion must be refused at '.$field.'.');
        } catch (InvalidPromotion $invalid) {
            self::assertSame($field, $invalid->field);
        }
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }

    /**
     * @return list<VariantId>
     */
    private static function variants(string ...$ids): array
    {
        return array_values(array_map(VariantId::fromString(...), $ids));
    }

    /**
     * @param list<VariantId> $variantIds
     *
     * @return list<string>
     */
    private static function ids(array $variantIds): array
    {
        return array_map(static fn (VariantId $id): string => $id->toString(), $variantIds);
    }
}

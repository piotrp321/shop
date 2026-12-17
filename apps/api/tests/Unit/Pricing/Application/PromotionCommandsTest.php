<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Application;

use App\Pricing\Application\Command\DeletePromotion;
use App\Pricing\Application\Command\DeletePromotionHandler;
use App\Pricing\Application\Command\InvalidPromotionVariants;
use App\Pricing\Application\Command\PlanPromotion;
use App\Pricing\Application\Command\PlanPromotionHandler;
use App\Pricing\Application\Command\PromotionTerms;
use App\Pricing\Application\Command\PromotionVariantRules;
use App\Pricing\Application\Command\RevisePromotion;
use App\Pricing\Application\Command\RevisePromotionHandler;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\PriceBreakdown;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Promotion\InvalidPromotion;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionModifiedConcurrently;
use App\Pricing\Domain\Promotion\PromotionType;
use App\Pricing\Domain\Tax\PolishVatRates;
use App\Pricing\Domain\Tax\TaxClass;
use App\Pricing\Domain\Tax\VatRate;
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Support\CatalogPromotionTerms;
use App\Tests\Unit\Pricing\FixedPricingClock;
use App\Tests\Unit\Pricing\InMemoryCatalogCategories;
use App\Tests\Unit\Pricing\InMemoryPromotionRepository;
use App\Tests\Unit\Pricing\InMemoryVariantPriceRepository;
use App\Tests\Unit\Pricing\InMemoryVariantSummaries;
use App\Tests\Unit\Pricing\PricingJournal;
use App\Tests\Unit\Pricing\RecordingPromotionBoundaries;
use App\Tests\Unit\Pricing\RecordingPromotionWriteLock;
use PHPUnit\Framework\TestCase;

/**
 * PlanPromotion, RevisePromotion and DeletePromotion with in-memory adapters.
 */
final class PromotionCommandsTest extends TestCase
{
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c00';
    private const string OTHER = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c99';
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5e30';
    private const string A = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c01';
    private const string B = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c02';
    private const string C = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c03';
    private const string UNKNOWN = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c04';
    private const string UNPRICED = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c05';
    private const string OUTDATED = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c06';
    private const string NOW = '2026-11-10T12:00:00.400000Z';

    private PricingJournal $journal;
    private InMemoryPromotionRepository $promotions;
    private InMemoryVariantPriceRepository $prices;
    private InMemoryVariantSummaries $catalog;
    private RecordingPromotionBoundaries $boundaries;
    private InMemoryCatalogCategories $categories;
    private FixedPricingClock $clock;
    private PlanPromotionHandler $plan;
    private RecordingAuditTrail $audit;
    private RevisePromotionHandler $revise;
    private DeletePromotionHandler $delete;

    protected function setUp(): void
    {
        $this->audit = new RecordingAuditTrail();
        $this->journal = new PricingJournal();
        $this->promotions = new InMemoryPromotionRepository();
        $this->prices = new InMemoryVariantPriceRepository();
        $this->catalog = new InMemoryVariantSummaries();
        $this->boundaries = new RecordingPromotionBoundaries();
        $this->categories = new InMemoryCatalogCategories();
        $this->clock = new FixedPricingClock(self::NOW, $this->journal);
        $lock = new RecordingPromotionWriteLock($this->journal);
        $rules = new PromotionVariantRules($this->catalog, $this->prices, new PolishVatRates());

        foreach ([self::A, self::B, self::C, self::UNPRICED, self::OUTDATED] as $i => $variant) {
            $this->catalog->add($variant, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d0'.$i, 'Produkt '.$i, 'Etykieta '.$i);
        }
        foreach ([self::A, self::B, self::C] as $variant) {
            $this->price($variant, 2300);
        }
        $this->price(self::OUTDATED, 2200);

        $this->plan = new PlanPromotionHandler($this->promotions, $rules, $lock, $this->clock, $this->boundaries, $this->categories, $this->audit);
        $this->revise = new RevisePromotionHandler($this->promotions, $rules, $lock, $this->clock, $this->boundaries, $this->categories, $this->audit);
        $this->delete = new DeletePromotionHandler($this->promotions, $lock, $this->clock, $this->audit);
    }

    public function testPlanSavesTheNewPromotionOfTheStaffMember(): void
    {
        ($this->plan)(self::planCommand(startsAt: '2026-11-11T00:00:00Z'));

        $promotion = $this->stored(self::ID);
        self::assertSame('Jesień', $promotion->name());
        self::assertSame(20, $promotion->benefit()->percentOff()?->value());
        self::assertSame('2026-11-11T00:00:00+00:00', $promotion->period()->startsAt()->format(\DATE_ATOM));
        self::assertSame([self::A, self::B], self::ids($promotion->variantIds()));
        self::assertSame(['sub-1', 'Anna Marketing'], [$promotion->createdBy()?->id(), $promotion->createdBy()?->name()]);
        self::assertEquals($this->clock->now, $promotion->createdAt());
    }

    public function testPlanTakesTheExclusiveLockBeforeItReadsTheClock(): void
    {
        ($this->plan)(self::planCommand());

        self::assertSame(['lock exclusive', 'clock'], $this->journal->entries);
    }

    public function testAPromotionFromNowStartsAtTheStartOfNow(): void
    {
        ($this->plan)(self::planCommand(startsAt: null));

        self::assertSame('2026-11-10T12:00:01+00:00', $this->stored(self::ID)->period()->startsAt()->format(\DATE_ATOM));
    }

    public function testThePlannedPromotionSchedulesItsBoundaries(): void
    {
        ($this->plan)(self::planCommand());

        self::assertCount(1, $this->boundaries->saved);
        [$id, $period, $previous, $now] = $this->boundaries->saved[0];
        self::assertSame(self::ID, $id);
        self::assertEquals($this->stored(self::ID)->period(), $period);
        self::assertNull($previous);
        self::assertEquals($this->clock->now, $now);
    }

    public function testACategoryPromotionIsSavedWithItsCategoryAndNoVariantChecks(): void
    {
        $this->categories->name(self::CATEGORY, 'Namioty');

        ($this->plan)(PlanPromotion::byStaff(self::ID, 'Kategoria', new PromotionTerms('catalog', 'amount', 2_000, [], self::CATEGORY, null, false, true, true, true), new \DateTimeImmutable('2026-11-11T00:00:00Z'), new \DateTimeImmutable('2026-11-21T00:00:00Z'), 'sub-1', 'Anna Marketing'));

        $promotion = $this->stored(self::ID);
        self::assertSame([self::CATEGORY, 2_000, []], [$promotion->categoryId()?->toString(), $promotion->benefit()->amountOff(), $promotion->variantIds()]);
        self::assertCount(1, $this->boundaries->saved);
    }

    public function testACategoryThatCatalogDoesNotKnowIsRefusedAtItsField(): void
    {
        try {
            ($this->plan)(PlanPromotion::byStaff(self::ID, 'Kategoria', new PromotionTerms('catalog', 'percent', 10, [], self::CATEGORY, null, false, true, true, true), null, new \DateTimeImmutable('2026-11-21T00:00:00Z'), 'sub-1', 'Anna'));
            self::fail('Expected InvalidPromotion.');
        } catch (InvalidPromotion $invalid) {
            self::assertSame([InvalidPromotion::CATEGORY_ID, 'Wybrana kategoria nie istnieje.'], [$invalid->field, $invalid->getMessage()]);
        }
        self::assertNull($this->promotions->find(PromotionId::fromString(self::ID)));
    }

    public function testACartPromotionIsSavedWithItsMinimumAndNeedsNoVariants(): void
    {
        ($this->plan)(PlanPromotion::byStaff(self::ID, 'Koszyk', new PromotionTerms('cart', 'free_delivery', null, [], null, 20_000, true, false, false, true), null, new \DateTimeImmutable('2026-11-21T00:00:00Z'), 'sub-1', 'Anna'));

        $promotion = $this->stored(self::ID);
        self::assertSame([20_000, PromotionType::Cart], [$promotion->minimumOrderGross(), $promotion->type()]);
        self::assertSame(DiscountType::FreeDelivery, $promotion->combinations()->own());
    }

    public function testAnUnknownTypeOrBenefitKindIsRefusedAtItsField(): void
    {
        foreach ([['promo', 'percent', InvalidPromotion::TYPE], ['catalog', 'gift', InvalidPromotion::BENEFIT_KIND]] as [$type, $kind, $field]) {
            try {
                ($this->plan)(PlanPromotion::byStaff(self::ID, 'X', new PromotionTerms($type, $kind, 10, [self::A], null, null, false, true, true, true), null, new \DateTimeImmutable('2026-11-21T00:00:00Z'), 'sub-1', 'Anna'));
                self::fail('Expected InvalidPromotion.');
            } catch (InvalidPromotion $invalid) {
                self::assertSame($field, $invalid->field);
            }
        }
    }

    public function testTheStartIsAnnouncedForTheStaffAndNotForTheSeed(): void
    {
        ($this->plan)(self::planCommand());
        ($this->plan)(PlanPromotion::bySeed(self::OTHER, 'Demo', CatalogPromotionTerms::percentOfVariants(10, [self::C]), new \DateTimeImmutable('2026-12-10T12:00:00Z')));
        ($this->plan)(PlanPromotion::bySeed('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c98', 'Demo planned', CatalogPromotionTerms::percentOfVariants(10, [self::C]), new \DateTimeImmutable('2026-12-20T12:00:00Z'), new \DateTimeImmutable('2026-12-12T12:00:00Z')));
        ($this->revise)(new RevisePromotion(self::ID, 1, 'Jesień', CatalogPromotionTerms::percentOfVariants(20, [self::A, self::B]), new \DateTimeImmutable('2026-11-12T00:00:00Z'), new \DateTimeImmutable('2026-11-21T00:00:00Z'), 'sub-2', 'Bartek'));

        // The seed announces the start only of a promotion planned for later than the seed.
        self::assertSame([true, false, true, true], $this->boundaries->announcedStart);
    }

    public function testAVariantUnknownToCatalogOrWithoutACurrentPriceIsRefused(): void
    {
        try {
            ($this->plan)(self::planCommand(variantIds: [self::A, self::UNKNOWN, self::UNPRICED, self::OUTDATED]));
            self::fail('The variants must be refused.');
        } catch (InvalidPromotionVariants $refused) {
            self::assertSame([self::UNKNOWN], $refused->unknown);
            self::assertSame([self::UNPRICED, self::OUTDATED], $refused->withoutPrice);
            self::assertSame('Wariant produktu nie istnieje.', $refused->getMessage());
        }

        self::assertSame(0, $this->promotions->writes);
        self::assertSame([], $this->boundaries->saved);
    }

    public function testAnInvalidPromotionIsRefusedBeforeCatalogIsAsked(): void
    {
        try {
            ($this->plan)(self::planCommand(endsAt: '2026-11-10T12:00:00Z', variantIds: [self::UNKNOWN]));
            self::fail('The end in the past must be refused.');
        } catch (InvalidPromotion $invalid) {
            self::assertSame(InvalidPromotion::ENDS_AT, $invalid->field);
        }

        self::assertSame([], $this->catalog->asked);
        self::assertSame(0, $this->promotions->writes);
    }

    public function testAPromotionRightAfterAnotherOnTheSameVariantsIsPlanned(): void
    {
        $this->promotions->store($this->promotion(self::OTHER, '2026-11-11T00:00:00Z', '2026-11-20T00:00:00Z', [self::A, self::B]));

        ($this->plan)(self::planCommand(startsAt: '2026-11-20T00:00:00Z', endsAt: '2026-11-30T00:00:00Z'));

        self::assertNotNull($this->promotions->find(PromotionId::fromString(self::ID)));
    }

    public function testReviseOfAnotherVersionIsAConflictBeforeAnyRule(): void
    {
        $this->promotions->store($this->promotion(self::ID, '2026-11-01T00:00:00Z', '2026-11-05T00:00:00Z', [self::A]));

        $this->expectException(PromotionModifiedConcurrently::class);

        ($this->revise)(self::reviseCommand(2));
    }

    public function testReviseOfAPlannedPromotionChangesItAndChecksOnlyTheAddedVariants(): void
    {
        $this->promotions->store($this->promotion(self::ID, '2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z', [self::A, self::B]));
        // A variant of the promotion that has been deleted from the catalog since does not block the change.
        $this->catalog = new InMemoryVariantSummaries();
        $this->catalog->add(self::C, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d03', 'Produkt', '');
        $this->revise = new RevisePromotionHandler($this->promotions, new PromotionVariantRules($this->catalog, $this->prices, new PolishVatRates()), new RecordingPromotionWriteLock($this->journal), $this->clock, $this->boundaries, $this->categories, $this->audit);

        ($this->revise)(self::reviseCommand(1, name: 'Zima', percentOff: 30, startsAt: '2026-11-12T00:00:00Z', endsAt: '2026-11-22T00:00:00Z', variantIds: [self::A, self::B, self::C]));

        $promotion = $this->stored(self::ID);
        self::assertSame(['Zima', 30, 2], [$promotion->name(), $promotion->benefit()->percentOff()?->value(), $promotion->version()]);
        self::assertSame([self::A, self::B, self::C], self::ids($promotion->variantIds()));
        self::assertSame(['sub-2', 'Bartek'], [$promotion->updatedBy()?->id(), $promotion->updatedBy()?->name()]);
        self::assertSame([[self::C]], $this->catalog->asked);
        self::assertSame(['lock exclusive', 'clock'], $this->journal->entries);
    }

    public function testAnAddedVariantWithoutPriceIsRefused(): void
    {
        $this->promotions->store($this->promotion(self::ID, '2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z', [self::A]));

        try {
            ($this->revise)(self::reviseCommand(1, variantIds: [self::A, self::UNPRICED]));
            self::fail('The variant must be refused.');
        } catch (InvalidPromotionVariants $refused) {
            self::assertSame([self::UNPRICED], $refused->withoutPrice);
        }

        self::assertSame(1, $this->stored(self::ID)->version());
    }

    public function testReviseOfAnActivePromotionMovesItsEndWithoutAskingCatalog(): void
    {
        $this->promotions->store($this->promotion(self::ID, '2026-11-01T00:00:00Z', '2026-11-21T00:00:00Z', [self::A, self::B]));

        ($this->revise)(self::reviseCommand(1, name: 'Dłuższa', startsAt: '2026-11-01T00:00:00Z', endsAt: '2026-11-25T00:00:00Z'));

        $promotion = $this->stored(self::ID);
        self::assertSame('2026-11-25T00:00:00+00:00', $promotion->period()->endsAt()->format(\DATE_ATOM));
        self::assertSame([], $this->catalog->asked);
        self::assertCount(1, $this->boundaries->saved);
        [, $period, $previous] = $this->boundaries->saved[0];
        self::assertSame('2026-11-25T00:00:00+00:00', $period->endsAt()->format(\DATE_ATOM));
        self::assertNotNull($previous);
        self::assertSame('2026-11-21T00:00:00+00:00', $previous->endsAt()->format(\DATE_ATOM));
    }

    public function testEndNowOfAnActivePromotionEndsItAtTheStartOfNow(): void
    {
        $this->promotions->store($this->promotion(self::ID, '2026-11-01T00:00:00Z', '2026-11-21T00:00:00Z', [self::A, self::B]));

        ($this->revise)(self::reviseCommand(1, startsAt: '2026-11-01T00:00:00Z', endsAt: '2026-11-10T12:00:00Z'));

        self::assertSame('2026-11-10T12:00:01+00:00', $this->stored(self::ID)->period()->endsAt()->format(\DATE_ATOM));
    }

    public function testDeleteRemovesAPlannedPromotionUnderTheExclusiveLock(): void
    {
        $this->promotions->store($this->promotion(self::ID, '2026-11-11T00:00:00Z', '2026-11-21T00:00:00Z', [self::A]));

        ($this->delete)(new DeletePromotion(self::ID, 1));

        self::assertNull($this->promotions->find(PromotionId::fromString(self::ID)));
        self::assertSame(['lock exclusive', 'clock'], $this->journal->entries);
    }

    public function testPlanReviseAndDeleteLeaveAnEntryWithTheDiscountBeforeAndAfter(): void
    {
        ($this->plan)(PlanPromotion::byStaff(self::ID, 'Jesień', CatalogPromotionTerms::percentOfVariants(90, [self::A]), new \DateTimeImmutable('2026-11-11T00:00:00Z'), new \DateTimeImmutable('2026-11-21T00:00:00Z'), 'sub-1', 'Anna Marketing'));
        ($this->revise)(self::reviseCommand(1, percentOff: 10, variantIds: [self::A]));
        ($this->delete)(new DeletePromotion(self::ID, 2));

        [$created, $updated, $deleted] = $this->audit->changes;
        self::assertSame(['promotion', 'created', 'Jesień', 90], [$created->resource->type, $created->action, $created->resourceLabel, $created->writtenAfter()['benefitValue'] ?? null]);
        self::assertSame(['updated', ['benefitValue' => 90], ['benefitValue' => 10]], [$updated->action, $updated->writtenBefore(), $updated->writtenAfter()]);
        self::assertSame(['deleted', 10], [$deleted->action, $deleted->writtenBefore()['benefitValue'] ?? null]);
    }

    /**
     * @param list<string> $variantIds
     */
    private static function planCommand(?string $startsAt = '2026-11-11T00:00:00Z', string $endsAt = '2026-11-21T00:00:00Z', array $variantIds = [self::A, self::B]): PlanPromotion
    {
        return PlanPromotion::byStaff(self::ID, 'Jesień', CatalogPromotionTerms::percentOfVariants(20, $variantIds), null === $startsAt ? null : new \DateTimeImmutable($startsAt), new \DateTimeImmutable($endsAt), 'sub-1', 'Anna Marketing');
    }

    /**
     * @param list<string> $variantIds
     */
    private static function reviseCommand(int $version, string $name = 'Jesień', int $percentOff = 20, ?string $startsAt = '2026-11-11T00:00:00Z', string $endsAt = '2026-11-21T00:00:00Z', array $variantIds = [self::A, self::B]): RevisePromotion
    {
        return new RevisePromotion(self::ID, $version, $name, CatalogPromotionTerms::percentOfVariants($percentOff, $variantIds), null === $startsAt ? null : new \DateTimeImmutable($startsAt), new \DateTimeImmutable($endsAt), 'sub-2', 'Bartek');
    }

    /**
     * A promotion planned long before now, so any period may be given.
     *
     * @param list<string> $variants
     */
    private function promotion(string $id, string $startsAt, string $endsAt, array $variants): Promotion
    {
        return Promotion::plan(
            PromotionId::fromString($id),
            PromotionType::Catalog,
            'Jesień',
            PromotionBenefit::percent(PercentOff::of(20)),
            new \DateTimeImmutable($startsAt),
            new \DateTimeImmutable($endsAt),
            array_map(VariantId::fromString(...), $variants),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            new \DateTimeImmutable('2026-10-01T00:00:00Z'),
        );
    }

    private function stored(string $id): Promotion
    {
        return $this->promotions->find(PromotionId::fromString($id)) ?? throw new \LogicException('No promotion stored.');
    }

    private function price(string $variant, int $basisPoints): void
    {
        $this->prices->store(VariantPrice::reconstitute(
            VariantId::fromString($variant),
            PriceBreakdown::fromGross(GrossPrice::pln(10000), VatRate::fromBasisPoints($basisPoints)),
            TaxClass::fromString('standard'),
            1,
            new \DateTimeImmutable('2026-10-01T00:00:00Z'),
        ));
    }

    /**
     * @param list<VariantId> $ids
     *
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_map(static fn (VariantId $id): string => $id->toString(), $ids);
    }
}

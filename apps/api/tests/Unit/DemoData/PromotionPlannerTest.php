<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Catalog\CategoryTree;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Catalog\ProductGenerator;
use App\DemoData\Catalog\ProductSpec;
use App\DemoData\Identity\DemoUuid;
use App\DemoData\Pricing\PriceGenerator;
use App\DemoData\Pricing\PromotionIndex;
use App\DemoData\Pricing\PromotionPlanner;
use App\DemoData\Pricing\PromotionSpec;
use App\DemoData\Profile\Profiles;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionType;
use PHPUnit\Framework\TestCase;

final class PromotionPlannerTest extends TestCase
{
    private static ?Dictionaries $dictionaries = null;
    /** @var list<PromotionSpec>|null */
    private static ?array $promotions = null;

    public static function tearDownAfterClass(): void
    {
        self::$promotions = null;
        self::$dictionaries = null;
    }

    private static function dictionaries(): Dictionaries
    {
        return self::$dictionaries ??= new Dictionaries(\dirname(__DIR__, 3).'/fixtures/demo-data');
    }

    private static function profiles(): Profiles
    {
        return Profiles::fromFile(\dirname(__DIR__, 3).'/fixtures/demo-data/profiles.yaml');
    }

    private static function anchor(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-17 00:00:00', new \DateTimeZone('UTC'));
    }

    private static function planner(int $products = 2_000, ?string $namespace = null): PromotionPlanner
    {
        $profiles = self::profiles();
        $namespace ??= $profiles->namespace;

        return new PromotionPlanner(self::dictionaries(), new ProductGenerator(self::dictionaries(), $namespace, self::anchor(), $products, $profiles->partSize), $namespace, self::anchor(), $products, $profiles->partSize);
    }

    /**
     * @return list<PromotionSpec>
     */
    private static function promotions(): array
    {
        return self::$promotions ??= self::planner()->plan();
    }

    /**
     * The promotions of listed variants: the ones of the first generation.
     *
     * @return list<PromotionSpec>
     */
    private static function ofVariants(): array
    {
        return array_values(array_filter(self::promotions(), static fn (PromotionSpec $promotion): bool => [] !== $promotion->variantIds));
    }

    public function testThereAreAFewDozenPromotions(): void
    {
        self::assertGreaterThanOrEqual(30, \count(self::ofVariants()));
        self::assertLessThanOrEqual(PromotionPlanner::COUNT, \count(self::ofVariants()));
        self::assertCount(PromotionPlanner::CATEGORY_COUNT, array_filter(self::promotions(), static fn (PromotionSpec $promotion): bool => null !== $promotion->categoryId));
        self::assertCount(PromotionPlanner::CART_COUNT, array_filter(self::promotions(), static fn (PromotionSpec $promotion): bool => PromotionType::Cart === $promotion->type));
    }

    public function testTheLimitOfVariantsIsThatOfThePromotionAggregate(): void
    {
        self::assertSame(Promotion::MAX_VARIANTS, new \ReflectionClassConstant(PromotionPlanner::class, 'MAX_VARIANTS')->getValue());
    }

    public function testEveryPromotionHasAtMostAThousandDistinctVariantsAndAtLeastOne(): void
    {
        foreach (self::ofVariants() as $promotion) {
            self::assertGreaterThanOrEqual(Promotion::MIN_VARIANTS, \count($promotion->variantIds), $promotion->name);
            self::assertLessThanOrEqual(Promotion::MAX_VARIANTS, \count($promotion->variantIds), $promotion->name);
            self::assertCount(\count($promotion->variantIds), array_unique($promotion->variantIds), $promotion->name);
        }
        $sizes = array_map(static fn (PromotionSpec $promotion): int => \count($promotion->variantIds), self::ofVariants());
        self::assertNotEmpty(array_filter($sizes, static fn (int $size): bool => $size > 100), 'Some promotions are big.');
        self::assertNotEmpty(array_filter($sizes, static fn (int $size): bool => $size < 100), 'Some promotions are small.');
    }

    public function testEveryPromotionHasEndedBeforeTheAnchorAndStartedInTheThreeYearsOfOrders(): void
    {
        foreach (self::promotions() as $promotion) {
            self::assertLessThanOrEqual(self::anchor(), $promotion->period->endsAt(), $promotion->name);
            self::assertGreaterThanOrEqual(self::anchor()->modify('-1095 days'), $promotion->period->startsAt(), $promotion->name);
            self::assertLessThan($promotion->period->startsAt(), $promotion->createdAt, $promotion->name);
        }
    }

    public function testSomePromotionsAreRecent(): void
    {
        $recent = array_filter(self::promotions(), static fn (PromotionSpec $promotion): bool => $promotion->period->endsAt() > self::anchor()->modify('-100 days'));

        self::assertGreaterThanOrEqual(4, \count($recent));
    }

    public function testNoVariantIsInTwoPromotionsOfVariantsWithOverlappingPeriods(): void
    {
        $byVariant = [];
        foreach (self::ofVariants() as $promotion) {
            foreach ($promotion->variantIds as $variantId) {
                foreach ($byVariant[$variantId] ?? [] as $other) {
                    self::assertFalse($promotion->period->overlaps($other->period), $variantId.' is in '.$promotion->name.' and '.$other->name);
                }
                $byVariant[$variantId][] = $promotion;
            }
        }
        self::assertNotEmpty(array_filter($byVariant, static fn (array $promotions): bool => \count($promotions) > 1), 'Some variants are in two promotions, one after the other.');
    }

    public function testThePromotedVariantsBelongToProductsPublishedBeforeThePromotionStarts(): void
    {
        $generator = new ProductGenerator(self::dictionaries(), self::profiles()->namespace, self::anchor(), 2_000, self::profiles()->partSize);
        /** @var array<string, ProductSpec> $owners */
        $owners = [];
        for ($part = 0; $part < 4; ++$part) {
            foreach ($generator->part($part) as $product) {
                foreach ($product->variants as $variant) {
                    $owners[$variant->id] = $product;
                }
            }
        }

        foreach (self::ofVariants() as $promotion) {
            foreach ($promotion->variantIds as $variantId) {
                self::assertArrayHasKey($variantId, $owners);
                $published = $owners[$variantId]->firstPublishedAt;
                self::assertNotNull($published, 'A draft is never promoted.');
                self::assertLessThanOrEqual($promotion->period->startsAt()->modify('-2 days'), $published);
            }
        }
    }

    public function testEveryPromotedVariantHasItsFirstPriceBeforeThePromotionIsCreated(): void
    {
        // The application plans a promotion only for variants that have a current price at that moment.
        $generator = new ProductGenerator(self::dictionaries(), self::profiles()->namespace, self::anchor(), 2_000, self::profiles()->partSize);
        $prices = new PriceGenerator(self::dictionaries(), self::profiles()->namespace, self::anchor(), 20, new PersonDictionaries(\dirname(__DIR__, 3).'/fixtures/demo-data'));
        /** @var array<string, \DateTimeImmutable> $firstPrice */
        $firstPrice = [];
        for ($part = 0; $part < 4; ++$part) {
            foreach ($generator->part($part) as $product) {
                foreach ($prices->forProduct($product) as $position => $timeline) {
                    $firstPrice[$product->variants[$position]->id] = $timeline->entries()[0]->changedAt;
                }
            }
        }

        foreach (self::ofVariants() as $promotion) {
            foreach ($promotion->variantIds as $variantId) {
                self::assertArrayHasKey($variantId, $firstPrice);
                self::assertLessThan($promotion->createdAt, $firstPrice[$variantId], $promotion->name);
            }
        }
    }

    public function testThePromotionsAreTheSameForTheSameInputsAndDifferentForAnotherSeed(): void
    {
        self::assertEquals(self::promotions(), self::planner()->plan());
        self::assertNotEquals(
            array_map(static fn (PromotionSpec $promotion): array => $promotion->variantIds, self::promotions()),
            array_map(static fn (PromotionSpec $promotion): array => $promotion->variantIds, self::planner(2_000, 'b3a7d1f0-3c64-4e8b-9a52-1d7e0c5f6a49')->plan()),
        );
    }

    public function testThePromotionIdIsTheUuidV5OfItsIndexSoItSurvivesSkippedPromotions(): void
    {
        $ids = array_map(static fn (PromotionSpec $promotion): string => $promotion->id, self::promotions());
        $expected = array_map(static fn (int $index): string => DemoUuid::v5(self::profiles()->namespace, 'promotion:'.$index), [
            ...range(0, PromotionPlanner::COUNT - 1),
            ...range(PromotionPlanner::CATEGORY_FIRST_INDEX, PromotionPlanner::CATEGORY_FIRST_INDEX + PromotionPlanner::CATEGORY_COUNT - 1),
            ...range(PromotionPlanner::CART_FIRST_INDEX, PromotionPlanner::CART_FIRST_INDEX + PromotionPlanner::CART_COUNT - 1),
        ]);

        self::assertSame([], array_diff($ids, $expected));
        self::assertCount(\count($ids), array_unique($ids));
    }

    public function testAVerySmallCatalogStillGivesValidPromotions(): void
    {
        $promotions = self::planner(30)->plan();

        self::assertLessThanOrEqual(PromotionPlanner::COUNT + PromotionPlanner::CATEGORY_COUNT + PromotionPlanner::CART_COUNT, \count($promotions));
        foreach ($promotions as $promotion) {
            self::assertTrue([] !== $promotion->variantIds || null !== $promotion->categoryId || PromotionType::Cart === $promotion->type, $promotion->name);
        }
    }

    public function testThePromotionsOfAVariantAreFoundById(): void
    {
        $promotion = self::ofVariants()[3];
        $variantId = $promotion->variantIds[0];

        $byVariant = PromotionPlanner::byVariant(self::promotions());

        self::assertContains($promotion, $byVariant[$variantId]);
        foreach ($byVariant[$variantId] as $item) {
            self::assertContains($variantId, $item->variantIds);
        }
    }

    public function testThePromotionsOfAVariantAreInTheOrderOfTheirStart(): void
    {
        foreach (PromotionPlanner::byVariant(self::promotions()) as $promotions) {
            $starts = array_map(static fn (PromotionSpec $promotion): int => $promotion->period->startsAt()->getTimestamp(), $promotions);
            $sorted = $starts;
            sort($sorted);
            self::assertSame($sorted, $starts);
        }
    }

    public function testThereIsAnExampleOfEveryKindOfPromotion(): void
    {
        $kinds = [];
        foreach (self::promotions() as $promotion) {
            $scope = PromotionType::Cart === $promotion->type ? 'cart' : (null === $promotion->categoryId ? 'variants' : 'category');
            $kinds[$scope.'/'.$promotion->benefit->kind()->value] = true;
        }

        foreach (['variants/percent', 'variants/amount', 'category/percent', 'category/amount', 'cart/percent', 'cart/amount', 'cart/free_delivery'] as $kind) {
            self::assertArrayHasKey($kind, $kinds);
        }
    }

    public function testCartPromotionsHaveAMinimumAndNoScopeAndCatalogPromotionsHaveNoMinimum(): void
    {
        foreach (self::promotions() as $promotion) {
            if (PromotionType::Cart === $promotion->type) {
                self::assertGreaterThan(0, $promotion->minimumOrderGross, $promotion->name);
                self::assertNull($promotion->categoryId);
                self::assertSame([], $promotion->variantIds);
                self::assertSame(BenefitKind::FreeDelivery === $promotion->benefit->kind(), null === $promotion->benefit->value(), $promotion->name);
            } else {
                self::assertNull($promotion->minimumOrderGross, $promotion->name);
            }
        }
    }

    public function testCategoryPromotionsCoverGroupsAndLeavesOfTheGeneratedTree(): void
    {
        $tree = [];
        foreach (CategoryTree::build(self::dictionaries(), self::profiles()->namespace) as $category) {
            $tree[$category->id] = substr_count($category->slugPath, '/');
        }
        $depths = [];
        foreach (self::promotions() as $promotion) {
            if (null !== $promotion->categoryId) {
                self::assertArrayHasKey($promotion->categoryId, $tree, $promotion->name);
                self::assertGreaterThan(0, $tree[$promotion->categoryId], 'A department is no scope of the generator.');
                self::assertSame([], $promotion->variantIds);
                $depths[$tree[$promotion->categoryId]] = true;
            }
        }

        ksort($depths);
        self::assertSame([1, 2], array_keys($depths), 'Both a group and a leaf are promoted.');
    }

    public function testCombinationFlagsVaryAndTheOwnKindIsNeverCombined(): void
    {
        $flags = [];
        foreach (self::promotions() as $promotion) {
            $combinations = $promotion->combinations;
            self::assertSame($promotion->isCatalog() ? DiscountType::Catalog : Promotion::discountTypeOf($promotion->type, $promotion->benefit), $combinations->own());
            self::assertFalse($combinations->allows($combinations->own()));
            $flags[$promotion->type->value.'/'.(int) $combinations->cart.(int) $combinations->code.(int) $combinations->freeDelivery] = true;
        }

        self::assertGreaterThanOrEqual(5, \count($flags));
    }

    public function testThePromotionsOfAProductIncludeThoseOfItsCategoriesAndTheirAncestors(): void
    {
        $generator = new ProductGenerator(self::dictionaries(), self::profiles()->namespace, self::anchor(), 2_000, self::profiles()->partSize);
        $index = PromotionIndex::of(self::promotions(), self::dictionaries(), self::profiles()->namespace);
        $parents = [];
        foreach (CategoryTree::build(self::dictionaries(), self::profiles()->namespace) as $category) {
            $parents[$category->id] = $category->parentId;
        }

        $covered = 0;
        foreach ($generator->part(0) as $product) {
            $categories = [$product->primaryCategoryId, ...$product->additionalCategoryIds];
            $covering = [];
            foreach ($categories as $id) {
                for (; null !== $id; $id = $parents[$id] ?? null) {
                    $covering[$id] = true;
                }
            }
            $expected = array_values(array_map(static fn (PromotionSpec $promotion): string => $promotion->id, array_filter(self::promotions(), static fn (PromotionSpec $promotion): bool => null !== $promotion->categoryId && isset($covering[$promotion->categoryId]))));
            sort($expected);
            foreach ($index->forProduct($product) as $variantPromotions) {
                $ofCategory = array_values(array_map(static fn (PromotionSpec $promotion): string => $promotion->id, array_filter($variantPromotions, static fn (PromotionSpec $promotion): bool => null !== $promotion->categoryId)));
                sort($ofCategory);
                self::assertSame($expected, $ofCategory);
                $covered += \count($ofCategory);
            }
        }
        self::assertGreaterThan(0, $covered, 'Some products of the first part are in a promoted category.');
    }
}

<?php

declare(strict_types=1);

namespace App\DemoData\Pricing;

use App\DemoData\Catalog\CategorySpec;
use App\DemoData\Catalog\CategoryTree;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Catalog\ProductGenerator;
use App\DemoData\Catalog\ProductSpec;
use App\DemoData\Catalog\ProductType;
use App\DemoData\Identity\DemoUuid;
use App\DemoData\Profile\RunContext;
use App\DemoData\Random\Prng;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Promotion\BenefitKind;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionPeriod;
use App\Pricing\Domain\Promotion\PromotionType;

/**
 * The ended promotions of the generated catalog (spec: "Realizm", "Ceny"; P8: none is active, so no boundary message is
 * needed). A promotion of variants is a department's sale of 3 to 30 days at 10 to 50 percent (every fourth takes an
 * amount off), a sample of the variants of that department among the products of a window of one to three parts of the
 * catalog, published at least two days before the start. Every promotion of variants has at most 1000 variants, and a
 * variant never joins a promotion of variants that overlaps one it is in. Every eighth promotion is recent (the last 100
 * days before the anchor); the rest are spread over the three years of orders. Besides them a few promotions of a
 * category (a group or a leaf, with everything below: no variant rows, they overlap the others, decision R2) and the
 * cart promotions (a percent, an amount or the free delivery from a minimum of the order). Combination flags vary, so the
 * demo has examples of every combination.
 *
 * A pure function of the profile, the seed and the anchor: the plan costs the generation of a few dozen parts of the
 * catalog, so every process can compute it. A promotion that finds no variant is skipped; its index stays unused, so the
 * ids (UUID v5 `promotion:<index>`) of the others do not change.
 */
final class PromotionPlanner
{
    public const string STREAM = 'promotion';
    public const int COUNT = 40;
    /** The index of the first promotion of a category and of the first cart promotion (the ids are `promotion:<index>`). */
    public const int CATEGORY_FIRST_INDEX = 100;
    public const int CATEGORY_COUNT = 8;
    public const int CART_FIRST_INDEX = 200;
    public const int CART_COUNT = 9;
    /** The most variants of a promotion; the aggregate of Pricing has the same limit (a test compares them), and an aggregate is not named here. */
    public const int MAX_VARIANTS = 1_000;
    private const int HISTORY_DAYS = 1_095;
    private const int RECENT_DAYS = 100;
    private const int RECENT_EVERY = 8;
    private const int DAY_SECONDS = 86_400;
    /** The products of a promotion are published this long before it starts. */
    private const int PUBLISHED_BEFORE_DAYS = 2;
    /** Created after the first price of every variant it holds: less than PUBLISHED_BEFORE_DAYS (the first price is an hour before publication). */
    private const int CREATED_BEFORE_DAYS = 1;
    private const int WINDOW_PARTS = 3;
    private const array DURATIONS_DAYS = [3, 5, 7, 7, 10, 10, 14, 14, 21, 30];
    private const array PERCENTS = [10, 15, 20, 25, 30, 40, 50];
    private const array PERCENT_WEIGHTS = [3, 4, 5, 3, 3, 2, 1];
    /** The amounts of the promotions that take an amount off, in grosze. */
    private const array AMOUNTS = [500, 1_000, 2_000, 3_000, 5_000];
    /** The cart promotions by the kind, each with the benefit values and the minimums of the order in grosze. */
    private const array CART_PERCENTS = [[5, 20_000], [10, 30_000], [15, 50_000]];
    private const array CART_AMOUNTS = [[2_000, 15_000], [3_000, 25_000], [5_000, 40_000]];
    private const array CART_FREE_DELIVERY_MINIMUMS = [15_000, 25_000, 30_000];
    private const array SIZES = [30, 60, 120, 250, 500, 1_000];
    private const array SIZE_WEIGHTS = [3, 4, 4, 3, 2, 1];

    /** @var array<string, ProductType> */
    private array $types = [];
    /** @var array<string, string> the name of a department by its slug */
    private array $departments = [];
    /** @var list<CategorySpec> the groups and the leaves of the generated tree: the categories a promotion may cover */
    private array $categories = [];

    public function __construct(
        Dictionaries $dictionaries,
        private readonly ProductGenerator $products,
        private readonly string $namespace,
        private readonly \DateTimeImmutable $anchor,
        private readonly int $total,
        private readonly int $partSize,
    ) {
        foreach ($dictionaries->types() as $type) {
            $this->types[$type->key] = $type;
        }
        foreach ($dictionaries->departments() as $department) {
            $this->departments[$department['slug']] = $department['name'];
        }
        foreach (CategoryTree::build($dictionaries, $namespace) as $category) {
            if (null !== $category->parentId) {
                $this->categories[] = $category;
            }
        }
    }

    /**
     * The planner of a run: the promotions over the products of its profile.
     */
    public static function forRun(Dictionaries $dictionaries, RunContext $context): self
    {
        $products = new ProductGenerator($dictionaries, $context->namespace, $context->anchor, $context->profile->products, $context->partSize, withContent: false);

        return new self($dictionaries, $products, $context->namespace, $context->anchor, $context->profile->products, $context->partSize);
    }

    /**
     * @return list<PromotionSpec> in the order of their index
     */
    public function plan(): array
    {
        $promotions = [];
        /** @var array<string, list<PromotionPeriod>> $taken the periods of the promotions a variant is in */
        $taken = [];
        for ($index = 0; $index < self::COUNT; ++$index) {
            $promotion = $this->promotion($index, $taken);
            if (null === $promotion) {
                continue;
            }
            foreach ($promotion->variantIds as $variantId) {
                $taken[$variantId][] = $promotion->period;
            }
            $promotions[] = $promotion;
        }
        for ($index = self::CATEGORY_FIRST_INDEX; $index < self::CATEGORY_FIRST_INDEX + self::CATEGORY_COUNT; ++$index) {
            $promotions[] = $this->categoryPromotion($index);
        }
        for ($index = self::CART_FIRST_INDEX; $index < self::CART_FIRST_INDEX + self::CART_COUNT; ++$index) {
            $promotions[] = $this->cartPromotion($index);
        }

        return $promotions;
    }

    /**
     * The promotions of every promoted variant, by the id of the variant, in the order of their start.
     *
     * @param list<PromotionSpec> $promotions
     *
     * @return array<string, list<PromotionSpec>>
     */
    public static function byVariant(array $promotions): array
    {
        $byVariant = [];
        foreach ($promotions as $promotion) {
            foreach ($promotion->variantIds as $variantId) {
                $byVariant[$variantId][] = $promotion;
            }
        }
        foreach ($byVariant as &$list) {
            usort($list, static fn (PromotionSpec $a, PromotionSpec $b): int => $a->period->startsAt() <=> $b->period->startsAt());
        }

        return $byVariant;
    }

    /**
     * @param array<string, list<PromotionPeriod>> $taken
     */
    private function promotion(int $index, array $taken): ?PromotionSpec
    {
        $prng = Prng::forPart($this->namespace, self::STREAM, $index);

        $period = $this->period($index, $prng);
        $percent = self::PERCENTS[$prng->weighted(self::PERCENT_WEIGHTS)];
        $target = self::SIZES[$prng->weighted(self::SIZE_WEIGHTS)];

        $candidates = $this->candidates($period, $prng);
        if ([] === $candidates) {
            return null;
        }
        $department = $prng->pick(array_keys($candidates));
        $variantIds = $this->variants($candidates[$department], $target, $period, $taken, $prng);
        if ([] === $variantIds) {
            return null;
        }

        // Every fourth takes an amount off; the draws above are the same for every kind.
        $amount = 3 === $index % 4 ? self::AMOUNTS[intdiv($index, 4) % \count(self::AMOUNTS)] : null;
        $label = $this->departments[$department] ?? $department;

        return new PromotionSpec(
            DemoUuid::v5($this->namespace, 'promotion:'.$index),
            $this->name('Promocja', $label, $amount, $percent, $period),
            PromotionType::Catalog,
            null === $amount ? PromotionBenefit::percent(PercentOff::of($percent)) : PromotionBenefit::of(BenefitKind::Amount, $amount),
            $period,
            $period->startsAt()->modify(\sprintf('-%d days', self::CREATED_BEFORE_DAYS)),
            $variantIds,
            // Some promotions do not combine with a cart promotion or with a code.
            Combinations::of(DiscountType::Catalog, false, 0 !== $index % 7, 0 !== $index % 5, true),
        );
    }

    /**
     * A promotion of a group or a leaf of the generated tree with everything below it. No variant is listed: the scope
     * follows the categories of the products (R1). It may overlap any other promotion; of the promotions of a variant the
     * lowest price counts (R2).
     */
    private function categoryPromotion(int $index): PromotionSpec
    {
        $prng = Prng::forPart($this->namespace, self::STREAM, $index);
        $period = $this->period($index, $prng);
        $percent = self::PERCENTS[$prng->weighted(self::PERCENT_WEIGHTS)];
        // Groups have two segments in the slug path, leaves three; the groups are the wider scope, so they go to every other promotion.
        $groups = array_values(array_filter($this->categories, static fn (CategorySpec $category): bool => 1 === substr_count($category->slugPath, '/')));
        $leaves = array_values(array_filter($this->categories, static fn (CategorySpec $category): bool => 2 === substr_count($category->slugPath, '/')));
        $pool = 0 === $index % 2 ? $groups : $leaves;
        if ([] === $pool) {
            throw new \LogicException('The dictionary has no group or leaf category to promote.');
        }
        $category = $prng->pick($pool);
        $amount = 1 === $index % 4 ? self::AMOUNTS[$index % \count(self::AMOUNTS)] : null;

        return new PromotionSpec(
            DemoUuid::v5($this->namespace, 'promotion:'.$index),
            $this->name('Kategoria', $category->name, $amount, $percent, $period),
            PromotionType::Catalog,
            null === $amount ? PromotionBenefit::percent(PercentOff::of($percent)) : PromotionBenefit::of(BenefitKind::Amount, $amount),
            $period,
            $period->startsAt()->modify(\sprintf('-%d days', self::CREATED_BEFORE_DAYS)),
            [],
            Combinations::of(DiscountType::Catalog, false, true, 0 !== $index % 3, true),
            $category->id,
        );
    }

    /**
     * An automatic discount of the cart from a minimum of the products' value: a percent, an amount or the free
     * delivery, in turn. The generated orders do not take part in them (see OrderGenerator).
     */
    private function cartPromotion(int $index): PromotionSpec
    {
        $prng = Prng::forPart($this->namespace, self::STREAM, $index);
        $period = $this->period($index, $prng);
        $number = $index - self::CART_FIRST_INDEX;
        $slot = intdiv($number, 3);
        $minimum = 0;
        switch ($number % 3) {
            case 0:
                [$percent, $minimum] = self::CART_PERCENTS[$slot];
                $benefit = PromotionBenefit::percent(PercentOff::of($percent));
                $name = \sprintf('Rabat koszykowy -%d%% od %d zł', $percent, intdiv($minimum, 100));
                break;
            case 1:
                [$amount, $minimum] = self::CART_AMOUNTS[$slot];
                $benefit = PromotionBenefit::of(BenefitKind::Amount, $amount);
                $name = \sprintf('Rabat koszykowy -%d zł od %d zł', intdiv($amount, 100), intdiv($minimum, 100));
                break;
            default:
                $minimum = self::CART_FREE_DELIVERY_MINIMUMS[$slot];
                $benefit = PromotionBenefit::of(BenefitKind::FreeDelivery, null);
                $name = \sprintf('Darmowa dostawa od %d zł', intdiv($minimum, 100));
        }
        $own = BenefitKind::FreeDelivery === $benefit->kind() ? DiscountType::FreeDelivery : DiscountType::Cart;
        $combinations = Combinations::of($own, 0 !== $number % 4, DiscountType::FreeDelivery === $own, 3 === $number % 4, true);

        return new PromotionSpec(
            DemoUuid::v5($this->namespace, 'promotion:'.$index),
            $name.' ('.$period->startsAt()->format('m.Y').')',
            PromotionType::Cart,
            $benefit,
            $period,
            $period->startsAt()->modify(\sprintf('-%d days', self::CREATED_BEFORE_DAYS)),
            [],
            $combinations,
            null,
            $minimum,
        );
    }

    /**
     * The period of the promotion of the index: 3 to 30 days that end a day before the anchor at the latest.
     */
    private function period(int $index, Prng $prng): PromotionPeriod
    {
        $days = $prng->pick(self::DURATIONS_DAYS);
        $today = intdiv($this->anchor->getTimestamp(), self::DAY_SECONDS) * self::DAY_SECONDS;
        $earliestBefore = $days + 1;
        $latestBefore = 0 === ($index + 1) % self::RECENT_EVERY ? self::RECENT_DAYS : self::HISTORY_DAYS - 5;
        $startsAt = $today - $prng->int($earliestBefore, max($earliestBefore, $latestBefore)) * self::DAY_SECONDS;

        return PromotionPeriod::of(new \DateTimeImmutable('@'.$startsAt), new \DateTimeImmutable('@'.($startsAt + $days * self::DAY_SECONDS)));
    }

    private function name(string $prefix, string $label, ?int $amount, int $percent, PromotionPeriod $period): string
    {
        $value = null === $amount ? \sprintf('-%d%%', $percent) : \sprintf('-%d zł', intdiv($amount, 100));

        return \sprintf('%s %s %s (%s)', $prefix, $label, $value, $period->startsAt()->format('m.Y'));
    }

    /**
     * The variants a promotion of the period may take, by department: those of the published products of a window of
     * parts, published long enough before the start. The window starts at a part that has such products.
     *
     * @return array<string, list<string>> variant ids by the slug of the department, the departments in a fixed order
     */
    private function candidates(PromotionPeriod $period, Prng $prng): array
    {
        $parts = intdiv($this->total + $this->partSize - 1, $this->partSize);
        $published = $this->products->publishedBy($period->startsAt()->modify(\sprintf('-%d days', self::PUBLISHED_BEFORE_DAYS)));
        if ($published < 1 || $parts < 1) {
            return [];
        }
        $first = $prng->int(0, intdiv($published - 1, $this->partSize));
        $last = min($parts, $first + 1 + $prng->int(0, self::WINDOW_PARTS - 1));
        $limit = $period->startsAt()->modify(\sprintf('-%d days', self::PUBLISHED_BEFORE_DAYS));

        $byDepartment = [];
        for ($part = $first; $part < $last; ++$part) {
            foreach ($this->products->part($part) as $product) {
                if (!$this->isPromotable($product, $limit)) {
                    continue;
                }
                foreach ($product->variants as $variant) {
                    $byDepartment[$this->types[$product->typeKey]->department()][] = $variant->id;
                }
            }
        }
        ksort($byDepartment);

        return $byDepartment;
    }

    private function isPromotable(ProductSpec $product, \DateTimeImmutable $limit): bool
    {
        return null !== $product->firstPublishedAt && $product->firstPublishedAt <= $limit;
    }

    /**
     * A sample of about `target` of the candidates, without the variants that are in an overlapping promotion; at least
     * one when any is free, at most the largest promotion.
     *
     * @param list<string>                         $candidates
     * @param array<string, list<PromotionPeriod>> $taken
     *
     * @return list<string>
     */
    private function variants(array $candidates, int $target, PromotionPeriod $period, array $taken, Prng $prng): array
    {
        $free = array_values(array_filter($candidates, static function (string $variantId) use ($taken, $period): bool {
            foreach ($taken[$variantId] ?? [] as $other) {
                if ($period->overlaps($other)) {
                    return false;
                }
            }

            return true;
        }));
        if ([] === $free) {
            return [];
        }

        $share = min(1.0, $target / \count($free));
        $chosen = array_values(array_filter($free, static fn (string $variantId): bool => $prng->chance($share)));
        if ([] === $chosen) {
            $chosen = [$prng->pick($free)];
        }

        return \array_slice($chosen, 0, self::MAX_VARIANTS);
    }
}

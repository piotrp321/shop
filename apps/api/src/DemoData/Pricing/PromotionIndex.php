<?php

declare(strict_types=1);

namespace App\DemoData\Pricing;

use App\DemoData\Catalog\CategoryTree;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Catalog\ProductSpec;

/**
 * The catalog promotions of a product's variants: those listing the variant and those of a category the product is in
 * (its main or an additional category, or any ancestor of one: a promotion of a category covers its subcategories,
 * decision R1). Cart promotions cover no variant. The same rule the application applies at read time, over the
 * generated category tree, so a timeline never differs from what Pricing would compute.
 */
final readonly class PromotionIndex
{
    /**
     * @param array<string, list<PromotionSpec>> $byVariant        the promotions listing the variant, by variant id
     * @param list<PromotionSpec>                $ofCategories     the catalog promotions of a category
     * @param array<string, string|null>         $parentByCategory the parent of every category of the generator
     */
    public function __construct(
        private array $byVariant,
        private array $ofCategories,
        private array $parentByCategory,
    ) {
    }

    /**
     * @param list<PromotionSpec> $promotions
     */
    public static function of(array $promotions, Dictionaries $dictionaries, string $namespace): self
    {
        $parents = [];
        foreach (CategoryTree::build($dictionaries, $namespace) as $category) {
            $parents[$category->id] = $category->parentId;
        }

        return new self(
            PromotionPlanner::byVariant($promotions),
            array_values(array_filter($promotions, static fn (PromotionSpec $promotion): bool => $promotion->isCatalog() && null !== $promotion->categoryId)),
            $parents,
        );
    }

    /**
     * The promotions of every variant of the product, by variant id, in the order of their start.
     *
     * @return array<string, list<PromotionSpec>>
     */
    public function forProduct(ProductSpec $product): array
    {
        $covering = [];
        foreach ([$product->primaryCategoryId, ...$product->additionalCategoryIds] as $categoryId) {
            for ($current = $categoryId, $depth = 0; null !== $current && $depth < 16; $current = $this->parentByCategory[$current] ?? null, ++$depth) {
                $covering[$current] = true;
            }
        }
        $ofProduct = array_values(array_filter($this->ofCategories, static fn (PromotionSpec $promotion): bool => isset($covering[$promotion->categoryId ?? ''])));

        $promotions = [];
        foreach ($product->variants as $variant) {
            $list = [...($this->byVariant[$variant->id] ?? []), ...$ofProduct];
            usort($list, static fn (PromotionSpec $a, PromotionSpec $b): int => [$a->period->startsAt(), $a->id] <=> [$b->period->startsAt(), $b->id]);
            $promotions[$variant->id] = $list;
        }

        return $promotions;
    }
}

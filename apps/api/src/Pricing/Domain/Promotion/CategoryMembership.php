<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

/**
 * Which categories held a product at a past moment, from its current categories and the journal of changes since a
 * moment (decision R7): the categories of a product at t are the set before the first change after t, or the current
 * set; the parent of a category at t likewise. A category covers a product when it is one of its categories or an
 * ancestor of one at that moment (a promotion of a category covers its subcategories, R1). Valid for moments after
 * the start of the journal it was built from.
 */
final readonly class CategoryMembership
{
    /**
     * @param array<string, list<string>>                                                  $productCategories the main and additional categories of each product now
     * @param list<array{productId: string, before: list<string>, at: \DateTimeImmutable}>  $productChanges    oldest first
     * @param array<string, string|null>                                                   $parents           the parent of each known category now
     * @param list<array{categoryId: string, before: string|null, at: \DateTimeImmutable}> $parentChanges     oldest first
     */
    public function __construct(
        private array $productCategories,
        private array $productChanges,
        private array $parents,
        private array $parentChanges,
    ) {
    }

    /**
     * The categories of the product and all their ancestors at the moment.
     *
     * @return array<string, true>
     */
    public function coveringAt(string $productId, \DateTimeImmutable $moment): array
    {
        $covering = [];
        foreach ($this->categoriesAt($productId, $moment) as $categoryId) {
            $seen = 0;
            for ($current = $categoryId; null !== $current && !isset($covering[$current]) && $seen < 64; ++$seen) {
                $covering[$current] = true;
                $current = $this->parentAt($current, $moment);
            }
        }

        return $covering;
    }

    /**
     * The moments after which the categories of the product or the tree changed: the boundaries of the coverage.
     *
     * @return list<\DateTimeImmutable>
     */
    public function changesOf(string $productId): array
    {
        $moments = [];
        foreach ($this->productChanges as $change) {
            if ($change['productId'] === $productId) {
                $moments[] = $change['at'];
            }
        }
        foreach ($this->parentChanges as $change) {
            $moments[] = $change['at'];
        }

        return $moments;
    }

    /**
     * @return list<string>
     */
    private function categoriesAt(string $productId, \DateTimeImmutable $moment): array
    {
        foreach ($this->productChanges as $change) {
            if ($change['productId'] === $productId && $change['at'] > $moment) {
                return $change['before'];
            }
        }

        return $this->productCategories[$productId] ?? [];
    }

    private function parentAt(string $categoryId, \DateTimeImmutable $moment): ?string
    {
        foreach ($this->parentChanges as $change) {
            if ($change['categoryId'] === $categoryId && $change['at'] > $moment) {
                return $change['before'];
            }
        }

        return $this->parents[$categoryId] ?? null;
    }
}

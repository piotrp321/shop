<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing;

use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Domain\Promotion\CategoryMembership;

/**
 * What Catalog tells Pricing about categories: the product and the categories (with ancestors) of a variant, the
 * names of categories, and the membership journal, all as set; the calls each read got.
 */
final class InMemoryCatalogCategories implements CatalogCategories
{
    /** @var array<string, array{productId: string, categoryIds: list<string>}> */
    private array $variants = [];
    /** @var array<string, string> */
    private array $names = [];
    private ?CategoryMembership $membership = null;
    /** @var list<list<string>> the variant ids of every ofVariants() call */
    public array $variantReads = [];
    /** @var list<array<string, string>> the product by variant id given to every ofVariants() call */
    public array $productMaps = [];
    /** @var list<array{list<string>, \DateTimeImmutable}> the product ids and the moment of every membershipSince() call */
    public array $membershipReads = [];

    /**
     * @param list<string> $categoryIds the categories that hold the product now, with all their ancestors
     */
    public function variant(string $variantId, string $productId, array $categoryIds): self
    {
        $this->variants[$variantId] = ['productId' => $productId, 'categoryIds' => $categoryIds];

        return $this;
    }

    public function name(string $categoryId, string $name): self
    {
        $this->names[$categoryId] = $name;

        return $this;
    }

    public function membership(CategoryMembership $membership): self
    {
        $this->membership = $membership;

        return $this;
    }

    public function ofVariants(array $variantIds, array $products = []): array
    {
        $keys = array_map(static fn ($id): string => $id->toString(), $variantIds);
        $this->variantReads[] = $keys;
        $this->productMaps[] = array_map(static fn ($id): string => $id->toString(), $products);

        return array_intersect_key($this->variants, array_flip($keys));
    }

    public function membershipSince(array $productIds, \DateTimeImmutable $since): CategoryMembership
    {
        $this->membershipReads[] = [$productIds, $since];

        return $this->membership ?? new CategoryMembership([], [], [], []);
    }

    public function idsBySlugPath(array $slugPaths): array
    {
        return [];
    }

    public function namesOf(array $categoryIds): array
    {
        $names = [];
        foreach ($categoryIds as $id) {
            if (isset($this->names[$id->toString()])) {
                $names[$id->toString()] = $this->names[$id->toString()];
            }
        }

        return $names;
    }
}

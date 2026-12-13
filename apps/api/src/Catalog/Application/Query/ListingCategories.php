<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Domain\Category\CategoryNotFound;
use App\Catalog\Domain\Category\CategoryRepository;

/**
 * The categories of the category facet of a listing: the children of the filter category, the roots without one, in
 * tree order. The tree is read from the database, so it also decides whether the filter category exists; the search
 * index is only a read model.
 */
final readonly class ListingCategories
{
    public function __construct(private CategoryRepository $categories)
    {
    }

    /**
     * @param string|null $categoryId the canonical (lower case) id
     *
     * @return list<CategoryNode>
     *
     * @throws CategoryNotFound
     */
    public function of(?string $categoryId): array
    {
        $nodes = CategoryTreeBuilder::build($this->categories->all());
        if (null === $categoryId) {
            return $nodes;
        }

        return (self::find($nodes, $categoryId) ?? throw new CategoryNotFound())->children;
    }

    /**
     * The categories with products, in tree order.
     *
     * @param list<CategoryNode> $nodes
     * @param array<string, int> $counts
     *
     * @return list<CategoryFacet>
     */
    public static function counted(array $nodes, array $counts): array
    {
        $facets = [];
        foreach ($nodes as $node) {
            $count = $counts[$node->id] ?? 0;
            if ($count > 0) {
                $facets[] = new CategoryFacet($node->id, $node->name, $node->slug, $node->path, $count);
            }
        }

        return $facets;
    }

    /**
     * @param list<CategoryNode> $nodes
     */
    private static function find(array $nodes, string $id): ?CategoryNode
    {
        foreach ($nodes as $node) {
            if ($node->id === $id) {
                return $node;
            }
            $found = self::find($node->children, $id);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }
}

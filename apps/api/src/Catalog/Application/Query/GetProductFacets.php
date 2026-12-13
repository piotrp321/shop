<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The facets of a store listing (docs/features/search-completeness/spec.md, D1): the filters of {@see ListProducts}
 * without the page and the sort.
 */
final readonly class GetProductFacets
{
    /**
     * @param string|null                     $categoryId filters by the category and all its descendants
     * @param string|null                     $phrase     the trimmed search phrase
     * @param array<int|string, list<string>> $options    wanted values per axis name (one variant has them all)
     * @param int|null                        $priceMin   gross, in grosze
     * @param int|null                        $priceMax   gross, in grosze
     * @param list<string>                    $brands     any of these brands
     * @param array<int|string, list<string>> $parameters wanted values per filterable parameter name
     */
    public function __construct(
        public ?string $categoryId,
        public ?string $phrase = null,
        public array $options = [],
        public ?int $priceMin = null,
        public ?int $priceMax = null,
        public bool $availableOnly = false,
        public array $brands = [],
        public array $parameters = [],
    ) {
    }
}

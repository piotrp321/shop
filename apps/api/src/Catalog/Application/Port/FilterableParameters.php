<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The global list of the names of filterable parameters (docs/features/es-index/spec.md, D3): a parameter of a product
 * whose name is on it gets a token of `attrs` in the search index. Its management in the panel comes with #1213; until
 * then only the seed fills it. A change of the list changes the documents of the products with the parameter, which
 * takes their reindexing.
 */
interface FilterableParameters
{
    /**
     * Adds the names that are not on the list yet; a name on the list without regard to case keeps its written form.
     *
     * @param list<string> $names
     */
    public function add(array $names): void;
}

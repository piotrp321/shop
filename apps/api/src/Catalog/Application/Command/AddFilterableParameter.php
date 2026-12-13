<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * Puts a parameter on the global list of filterable parameters (docs/features/es-index/spec.md, D3) and starts the
 * reindexing of the products with it.
 */
final readonly class AddFilterableParameter
{
    /**
     * The length of the list: every filterable parameter adds tokens to the terms aggregation of the facets of every
     * listing. Above the dictionary of the demo data (343 names, the list measured on 10M products) with room to grow.
     */
    public const int MAX_NAMES = 500;

    /**
     * @param string $name a valid name of a parameter without a colon (validated by the panel endpoint)
     */
    public function __construct(public string $name)
    {
    }
}

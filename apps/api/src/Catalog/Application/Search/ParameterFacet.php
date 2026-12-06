<?php

declare(strict_types=1);

namespace App\Catalog\Application\Search;

/**
 * A parameter name of the products found with its values, each counted as the total after adding it to the filter.
 */
final readonly class ParameterFacet
{
    /**
     * @param list<OptionValue> $values by products descending, then by value
     */
    public function __construct(public string $name, public array $values)
    {
    }
}

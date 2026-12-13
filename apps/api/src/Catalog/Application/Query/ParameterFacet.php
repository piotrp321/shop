<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Search\OptionValue;

/**
 * A filterable parameter of the products found, with its values (docs/features/search-completeness/spec.md).
 */
final readonly class ParameterFacet
{
    /**
     * @param list<OptionValue> $values by count descending, then by value
     */
    public function __construct(public string $name, public array $values)
    {
    }
}

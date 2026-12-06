<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

/**
 * One count of the brand and parameter facets of a listing (spec search, S12, "Marka i parametry: jak liczone"): the
 * brands without the brand condition, the parameters with every condition, or the values of one selected parameter
 * without its own condition. Each is one terms aggregation in a search of its own (in an aggregation of the search of
 * the facets with a phrase), so Elasticsearch counts it by the fast way of a single terms aggregation.
 */
final readonly class AttributeFacet
{
    public const string BRAND = 'brand';
    public const string PARAMETERS = 'parameters';
    public const string PARAMETER = 'parameter';

    /**
     * @param self::BRAND|self::PARAMETERS|self::PARAMETER $kind
     * @param string                                       $name     the selected parameter name (of {@see PARAMETER})
     * @param list<string>                                 $selected the selected brands, or the selected values of the parameter
     */
    public function __construct(public string $kind, public string $name = '', public array $selected = [])
    {
    }

    public function field(): string
    {
        return self::BRAND === $this->kind ? 'brand' : 'parameters';
    }
}

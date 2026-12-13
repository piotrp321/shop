<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The suggestions of the search box while typing (docs/features/search-completeness/spec.md, Z8, D5).
 */
final readonly class GetSearchSuggestions
{
    public const int MAX_PRODUCTS = 8;
    public const int MAX_CATEGORIES = 5;

    /**
     * @param string $phrase the trimmed phrase, at least two characters
     */
    public function __construct(public string $phrase)
    {
    }
}

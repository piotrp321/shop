<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class SearchSuggestions
{
    /**
     * @param list<SuggestedProduct>  $products   best first
     * @param list<SuggestedCategory> $categories in the order of the category tree
     */
    public function __construct(public array $products, public array $categories)
    {
    }
}

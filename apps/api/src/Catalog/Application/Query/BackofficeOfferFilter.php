<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The filters of the product list of the panel on the offer and the brand (docs/features/admin-products/spec.md):
 * the fields of the search index only, so the database fallback of the list cannot answer them
 * ({@see BackofficeOfferFilterUnavailable}).
 */
final readonly class BackofficeOfferFilter
{
    /**
     * @param bool|null    $purchasable true: a variant can be bought now; false: none can; null: either
     * @param int|null     $priceMin    the lowest gross price of a buyable variant, in grosze
     * @param int|null     $priceMax    the highest one, not lower than $priceMin
     * @param list<string> $brands      any of them, compared exactly
     */
    public function __construct(
        public ?bool $purchasable = null,
        public ?int $priceMin = null,
        public ?int $priceMax = null,
        public array $brands = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return null === $this->purchasable && null === $this->priceMin && null === $this->priceMax && [] === $this->brands;
    }
}

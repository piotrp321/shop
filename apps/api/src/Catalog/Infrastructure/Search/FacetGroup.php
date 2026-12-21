<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

/**
 * The facets of a listing that share one set of conditions on a variant (spec search, M2, "Fasety"): one search of
 * size 0 with these conditions in its query. The kind of the conditions decides how the axes and values are counted:
 *
 * - {@see self::TOKENS}: no option and no price, one terms aggregation over the tokens of the products (`facets`,
 *   with availability `buy_facets`) gives the categories, the axes, the values and the availability at once;
 * - {@see self::PAIRS}: one value of one axis without a price, the tokens of `pair_any` (`pair_buy`) that begin with
 *   the option give the other axes and their values on the variants with it;
 * - {@see self::NESTED}: a price, or several values of one axis: the variants that meet the conditions, counted per
 *   product (reverse_nested);
 * - {@see self::PLAIN}: two axes: no other axis can be on the variant, only categories, a count and the price.
 *
 * The conditions on the product (the brand and the filterable parameters, docs/features/search-completeness/spec.md)
 * hold in every group, except the brand in the group that counts the brands of a listing with a brand condition and a
 * parameter in the group that counts the values of that selected parameter.
 */
final readonly class FacetGroup
{
    public const string TOKENS = 'tokens';
    public const string PAIRS = 'pairs';
    public const string NESTED = 'nested';
    public const string PLAIN = 'plain';

    /**
     * @param self::TOKENS|self::PAIRS|self::NESTED|self::PLAIN $kind
     * @param list<array{string, list<string>}>                 $options          axis and its wanted values, every axis, at most two
     * @param bool                                              $buyable          the variant can be bought
     * @param bool                                              $priced           the variant's price is in the range of the criteria
     * @param bool                                              $categories       the category facet is counted here
     * @param bool                                              $freeAxes         the axes without selection and their values are counted here
     * @param list<string>                                      $excluded         the selected axes, left out of the axes without selection
     * @param list<array{string, list<string>}>                 $selected         the selected axes (with their selected values) whose values are counted here
     * @param bool                                              $count            the products of the group are counted (the availability facet)
     * @param bool                                              $price            the price range of the variants is counted here
     * @param bool                                              $availability     the products with a variant that can be bought are counted from the tokens
     * @param bool                                              $total            the products of the group are the total of the listing (its conditions are those of the page)
     * @param bool                                              $withoutBrand     the brand condition of the criteria does not hold in the group
     * @param string|null                                       $withoutParameter the selected parameter whose condition does not hold in the group, and whose values are counted here
     * @param bool                                              $brands           the brands are counted here
     * @param bool                                              $parameters       the values of every filterable parameter are counted here (those of the parameters without selection are read)
     */
    public function __construct(
        public string $kind,
        public array $options,
        public bool $buyable,
        public bool $priced,
        public bool $categories = false,
        public bool $freeAxes = false,
        public array $excluded = [],
        public array $selected = [],
        public bool $count = false,
        public bool $price = false,
        public bool $availability = false,
        public bool $total = false,
        public bool $withoutBrand = false,
        public ?string $withoutParameter = null,
        public bool $brands = false,
        public bool $parameters = false,
    ) {
    }

    /**
     * The group of the same conditions counting what both count.
     */
    public function with(self $other): self
    {
        return new self(
            $this->kind,
            $this->options,
            $this->buyable,
            $this->priced,
            $this->categories || $other->categories,
            $this->freeAxes || $other->freeAxes,
            [...$this->excluded, ...$other->excluded],
            [...$this->selected, ...$other->selected],
            $this->count || $other->count,
            $this->price || $other->price,
            $this->availability || $other->availability,
            $this->total || $other->total,
            $this->withoutBrand,
            $this->withoutParameter,
            $this->brands || $other->brands,
            $this->parameters || $other->parameters,
        );
    }

    /**
     * Whether the group counts the axes and the values of the products with a buyable variant in a price range, with no
     * option selected: counted from the tokens of the products, and only the products that also have a buyable price
     * outside the range ("partial") by their variants.
     */
    public function countsFreeAxesInPriceRange(): bool
    {
        return self::NESTED === $this->kind && $this->priced && [] === $this->options && [] === $this->selected && $this->freeAxes;
    }

    /**
     * Whether axes or values are counted in the group.
     */
    public function countsValues(): bool
    {
        return $this->freeAxes || [] !== $this->selected;
    }

    /**
     * Whether a group of tokens reads the tokens of the variants: the categories, the axes, the values or the
     * availability. A group that only counts its products, its brands or its parameters does not aggregate them.
     */
    public function countsTokens(): bool
    {
        return $this->categories || $this->availability || $this->countsValues();
    }
}

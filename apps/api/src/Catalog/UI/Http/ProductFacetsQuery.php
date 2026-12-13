<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/product-facets: the filters of {@see ListProductsQuery} without the page and the sort,
 * without the repeated keys (see {@see ListingFilters}). The violation messages never contain the submitted value.
 */
final class ProductFacetsQuery
{
    public function __construct(
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid]
        public readonly ?string $category = null,
        #[Assert\Sequentially([
            new TextCharacters(message: ListProductsQuery::BAD_PHRASE),
            new Assert\Length(min: 2, max: 100, normalizer: [Text::class, 'normalize']),
        ])]
        public readonly ?string $q = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: ListProductsQuery::GROSZE_PATTERN, message: ListProductsQuery::BAD_PRICE)]
        public readonly ?string $priceMin = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: ListProductsQuery::GROSZE_PATTERN, message: ListProductsQuery::BAD_PRICE)]
        public readonly ?string $priceMax = null,
        #[Assert\Choice(choices: [ListProductsQuery::AVAILABLE])]
        public readonly ?string $available = null,
    ) {
    }

    public function phrase(): ?string
    {
        return null === $this->q ? null : Text::normalize($this->q);
    }

    public function priceMin(): ?int
    {
        return null === $this->priceMin ? null : (int) $this->priceMin;
    }

    public function priceMax(): ?int
    {
        return null === $this->priceMax ? null : (int) $this->priceMax;
    }

    #[Assert\Callback]
    public function validateCombinations(ExecutionContextInterface $context): void
    {
        ListProductsQuery::validatePriceRange($context, $this->priceMin, $this->priceMax);
    }
}

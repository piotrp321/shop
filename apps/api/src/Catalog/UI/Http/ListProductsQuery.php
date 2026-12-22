<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\ProductOfferFilterRules;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/products, without the repeated keys (see {@see ListingFilters}). The violation
 * messages never contain the submitted value.
 */
final class ListProductsQuery
{
    public const string SORT_RELEVANCE = 'relevance';
    public const string SORT_NAME = 'name';
    public const string SORT_PRICE_ASC = 'price_asc';
    public const string SORT_PRICE_DESC = 'price_desc';
    public const string SORT_NEWEST = 'newest';
    public const string AVAILABLE = 'true';
    public const string WITHOUT_COUNT = 'false';
    public const string BAD_PHRASE = 'Szukana fraza zawiera niedozwolone znaki.';
    public const string GROSZE_PATTERN = ProductOfferFilterRules::GROSZE_PATTERN;
    public const string BAD_PRICE = ProductOfferFilterRules::BAD_PRICE;

    public function __construct(
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid]
        public readonly ?string $category = null,
        // The rule of texts (Text): the characters in the phrase as it came, then the length of the trimmed phrase.
        #[Assert\Sequentially([
            new TextCharacters(message: self::BAD_PHRASE),
            new Assert\Length(min: 2, max: 100, normalizer: [Text::class, 'normalize']),
        ])]
        public readonly ?string $q = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: self::GROSZE_PATTERN, message: self::BAD_PRICE)]
        public readonly ?string $priceMin = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: self::GROSZE_PATTERN, message: self::BAD_PRICE)]
        public readonly ?string $priceMax = null,
        #[Assert\Choice(choices: [self::AVAILABLE])]
        public readonly ?string $available = null,
        #[Assert\Choice(choices: [self::SORT_RELEVANCE, self::SORT_NAME, self::SORT_PRICE_ASC, self::SORT_PRICE_DESC, self::SORT_NEWEST])]
        public readonly ?string $sort = null,
        // The store counts a listing with its facets (`total`), so its list leaves the count out.
        #[Assert\Choice(choices: [self::WITHOUT_COUNT])]
        public readonly ?string $count = null,
    ) {
    }

    // Set after the constructor, not through it: a value the query-string denormalizer rejects as an int ("1.5") is
    // reported as a type error and leaves the default here, while a constructor parameter would get the raw string,
    // which PHP cuts to 1 (and deprecates doing so). Declared after the constructor to keep the order of the schema.
    #[Assert\Positive]
    public int $page = 1;
    #[Assert\Range(min: 1, max: 48)]
    public int $perPage = 24;

    /**
     * The phrase trimmed by the rule of texts (white space and invisible characters at its ends), null without `q`.
     */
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

    /**
     * The price range of a listing filter, shared with {@see ProductFacetsQuery}.
     */
    public static function validatePriceRange(ExecutionContextInterface $context, ?string $priceMin, ?string $priceMax): void
    {
        ProductOfferFilterRules::validatePriceRange($context, $priceMin, $priceMax);
    }

    #[Assert\Callback]
    public function validateCombinations(ExecutionContextInterface $context): void
    {
        self::validatePriceRange($context, $this->priceMin, $this->priceMax);
        if (self::SORT_RELEVANCE === $this->sort && null === $this->q) {
            $context->buildViolation('To sortowanie wymaga szukanej frazy.')->atPath('sort')->addViolation();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\ListBackofficeProducts;
use App\Catalog\Application\Query\SearchBackofficeProducts;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\ProductOfferFilterRules;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Query string of GET /api/v1/admin/products. The violation messages never contain the submitted value.
 */
final readonly class BackofficeProductsQuery
{
    /** Longer than any cursor the API hands out (a name of 200 characters in JSON and base64url). */
    public const int MAX_CURSOR_LENGTH = 2048;
    /** The values of ProductSort. */
    public const array SORTS = ['name', '-name', '-updatedAt', 'updatedAt', 'price', '-price'];
    public const string BAD_SORT = 'Sortowanie może mieć tylko wartość name, -name, -updatedAt, updatedAt, price albo -price.';
    public const string AVAILABLE = ProductOfferFilterRules::AVAILABLE;
    public const string UNAVAILABLE = ProductOfferFilterRules::UNAVAILABLE;
    public const string BAD_AVAILABILITY = ProductOfferFilterRules::BAD_AVAILABILITY;
    public const string LISTING_IMAGES = 'listing';
    public const string BAD_IMAGE_SIZE = 'Rozmiar zdjęcia może mieć tylko wartość listing.';
    public const string BAD_IMAGES = 'Filtr zdjęć może mieć tylko wartość none.';
    public const string BAD_TERM = 'Szukana fraza zawiera niedozwolone znaki.';
    public const string BAD_STATUS = 'Status produktu musi być jednym z: draft, published.';
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';

    public function __construct(
        // The rule of texts (Text): the characters in the phrase as it came (also NUL, which PostgreSQL cannot take in a
        // parameter), then the length of the trimmed phrase.
        #[Assert\Sequentially([
            new TextCharacters(message: self::BAD_TERM),
            new Assert\Length(min: SearchBackofficeProducts::MIN_TERM_LENGTH, max: SearchBackofficeProducts::MAX_TERM_LENGTH, normalizer: [Text::class, 'normalize']),
        ])]
        public ?string $q = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid]
        public ?string $category = null,
        #[Assert\Choice(choices: ['draft', 'published'], message: self::BAD_STATUS)]
        public ?string $status = null,
        // A string checked by validateSort: a value of another kind (`sort[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', enum: self::SORTS, nullable: true)]
        public mixed $sort = null,
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH)]
        public ?string $after = null,
        #[Assert\Range(min: 1, max: SearchBackofficeProducts::MAX_PER_PAGE)]
        public int $perPage = ListBackofficeProducts::DEFAULT_PER_PAGE,
        // A string checked by validateImages: a value of another kind (`images[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', enum: ['none'], nullable: true)]
        public mixed $images = null,
        #[Assert\Choice(choices: [self::AVAILABLE, self::UNAVAILABLE], message: self::BAD_AVAILABILITY)]
        public ?string $availability = null,
        // Strings, not ints, as in the listing of the store (ListProductsQuery).
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: ListProductsQuery::GROSZE_PATTERN, message: ListProductsQuery::BAD_PRICE)]
        public ?string $priceMin = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: ListProductsQuery::GROSZE_PATTERN, message: ListProductsQuery::BAD_PRICE)]
        public ?string $priceMax = null,
        #[Assert\Choice(choices: [self::LISTING_IMAGES], message: self::BAD_IMAGE_SIZE)]
        public ?string $imageSize = null,
    ) {
    }

    /**
     * The phrase the list searches for: `q` trimmed by the rule of texts, null without `q`.
     */
    public function term(): ?string
    {
        return null === $this->q ? null : Text::normalize($this->q);
    }

    /**
     * The offer filters of the list (the brands come from the repeated `brand` keys, read apart).
     *
     * @param list<string> $brands
     */
    public function offer(array $brands): BackofficeOfferFilter
    {
        return new BackofficeOfferFilter(
            null === $this->availability ? null : self::AVAILABLE === $this->availability,
            null === $this->priceMin ? null : (int) $this->priceMin,
            null === $this->priceMax ? null : (int) $this->priceMax,
            $brands,
        );
    }

    #[Assert\Callback]
    public function validatePriceRange(ExecutionContextInterface $context): void
    {
        ListProductsQuery::validatePriceRange($context, $this->priceMin, $this->priceMax);
    }

    /**
     * The sort is one of SORTS; a value of another kind (`sort[]=…`) is the same violation.
     */
    #[Assert\Callback]
    public function validateSort(ExecutionContextInterface $context): void
    {
        if (null !== $this->sort && !\in_array($this->sort, self::SORTS, true)) {
            $context->buildViolation(self::BAD_SORT)->atPath('sort')->addViolation();
        }
    }

    /**
     * The images filter is `none`.
     */
    #[Assert\Callback]
    public function validateImages(ExecutionContextInterface $context): void
    {
        if (null !== $this->images && 'none' !== $this->images) {
            $context->buildViolation(self::BAD_IMAGES)->atPath('images')->addViolation();
        }
    }
}

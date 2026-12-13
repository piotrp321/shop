<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Export;

use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\SearchBackofficeProducts;
use App\Catalog\UI\Http\BackofficeProductsQuery;
use App\Catalog\UI\Http\BrandFilter;
use App\Catalog\UI\Http\ListProductsQuery;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of products ({@see ProductExportSource}): those of the product list, without its paging, with the
 * list's rules and messages (BackofficeProductsQuery). The sort of the list is accepted and has no effect: the file is in
 * the order of the id (docs/features/csv-transfer/spec.md, E6). The filter values are texts (E1), so the brands of the
 * repeated `brand` key of the list come as one text, a brand per line.
 */
final readonly class ProductExportQuery
{
    public function __construct(
        #[Assert\Sequentially([
            new TextCharacters(message: BackofficeProductsQuery::BAD_TERM),
            new Assert\Length(min: SearchBackofficeProducts::MIN_TERM_LENGTH, max: SearchBackofficeProducts::MAX_TERM_LENGTH, normalizer: [Text::class, 'normalize']),
        ])]
        public ?string $q = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid]
        public ?string $category = null,
        #[Assert\Choice(choices: ['draft', 'published'], message: BackofficeProductsQuery::BAD_STATUS)]
        public ?string $status = null,
        // A string checked by validateSort: a value of another kind (`sort[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', enum: BackofficeProductsQuery::SORTS, nullable: true)]
        public mixed $sort = null,
        // A string checked by validateImages: a value of another kind (`images[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', enum: ['none'], nullable: true)]
        public mixed $images = null,
        #[Assert\Choice(choices: [BackofficeProductsQuery::AVAILABLE, BackofficeProductsQuery::UNAVAILABLE], message: BackofficeProductsQuery::BAD_AVAILABILITY)]
        public ?string $availability = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: ListProductsQuery::GROSZE_PATTERN, message: ListProductsQuery::BAD_PRICE)]
        public ?string $priceMin = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: ListProductsQuery::GROSZE_PATTERN, message: ListProductsQuery::BAD_PRICE)]
        public ?string $priceMax = null,
        // The brands, one per line, checked by validateBrands with the list's rule (BrandFilter).
        public ?string $brand = null,
    ) {
    }

    public function term(): ?string
    {
        return null === $this->q ? null : Text::normalize($this->q);
    }

    /**
     * The brands of the filter in the order sent, without repeats.
     *
     * @return list<string>
     */
    public function brands(): array
    {
        return BrandFilter::fromLines($this->brand)->brands();
    }

    public function offer(): BackofficeOfferFilter
    {
        return new BackofficeOfferFilter(
            null === $this->availability ? null : BackofficeProductsQuery::AVAILABLE === $this->availability,
            null === $this->priceMin ? null : (int) $this->priceMin,
            null === $this->priceMax ? null : (int) $this->priceMax,
            $this->brands(),
        );
    }

    #[Assert\Callback]
    public function validatePriceRange(ExecutionContextInterface $context): void
    {
        ListProductsQuery::validatePriceRange($context, $this->priceMin, $this->priceMax);
    }

    #[Assert\Callback]
    public function validateBrands(ExecutionContextInterface $context): void
    {
        $context->getValidator()->inContext($context)->validate(BrandFilter::fromLines($this->brand));
    }

    public function sort(): ?string
    {
        return \is_string($this->sort) ? $this->sort : null;
    }

    #[Assert\Callback]
    public function validateSort(ExecutionContextInterface $context): void
    {
        if (null !== $this->sort && !\in_array($this->sort, BackofficeProductsQuery::SORTS, true)) {
            $context->buildViolation(BackofficeProductsQuery::BAD_SORT)->atPath('sort')->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateImages(ExecutionContextInterface $context): void
    {
        if (null !== $this->images && 'none' !== $this->images) {
            $context->buildViolation(BackofficeProductsQuery::BAD_IMAGES)->atPath('images')->addViolation();
        }
    }
}

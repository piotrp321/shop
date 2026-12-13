<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Export;

use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\SearchBackofficeProducts;
use App\Catalog\UI\Http\BackofficeProductsQuery;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\ProductOfferExportFilters;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of products ({@see ProductExportSource}): those of the product list, without its paging, with the
 * list's rules and messages (BackofficeProductsQuery). The sort of the list is accepted and has no effect: the file is in
 * the order of the id (docs/features/csv-transfer/spec.md, E6).
 */
final readonly class ProductExportQuery
{
    use ProductOfferExportFilters;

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
        // The offer filters of the list, checked by ProductOfferExportFilters.
        public ?string $availability = null,
        public ?string $priceMin = null,
        public ?string $priceMax = null,
        public ?string $brand = null,
    ) {
    }

    public function term(): ?string
    {
        return null === $this->q ? null : Text::normalize($this->q);
    }

    public function offer(): BackofficeOfferFilter
    {
        return new BackofficeOfferFilter($this->purchasable(), $this->priceMinGrosze(), $this->priceMaxGrosze(), $this->brands());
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

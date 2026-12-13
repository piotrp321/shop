<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Export;

use App\Pricing\UI\Http\BackofficePricesQuery;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\ProductOfferExportFilters;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of prices ({@see PriceExportSource}), started from the product list: all the filters of that list
 * (search, category, status, images, availability, price, brands) with its rules and messages, without its paging. The sort of the list is accepted and
 * has no effect: the file is in the order of the product id (docs/features/csv-transfer/spec.md, E6). Pricing does not see
 * Catalog's UI, so the messages of status and images repeat those of Catalog's product list.
 */
final readonly class PriceExportQuery
{
    use ProductOfferExportFilters;

    public const string BAD_STATUS = 'Status produktu musi być jednym z: draft, published.';
    public const string BAD_IMAGES = 'Filtr zdjęć może mieć tylko wartość none.';

    public function __construct(
        #[Assert\Sequentially([
            new TextCharacters(message: BackofficePricesQuery::BAD_TERM),
            new Assert\Length(min: 2, max: 100, normalizer: [Text::class, 'normalize']),
        ])]
        public ?string $q = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid]
        public ?string $category = null,
        #[Assert\Choice(choices: ['draft', 'published'], message: self::BAD_STATUS)]
        public ?string $status = null,
        // A string checked by validateSort: a value of another kind (`sort[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', enum: BackofficePricesQuery::SORTS, nullable: true)]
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

    public function sort(): ?string
    {
        return \is_string($this->sort) ? $this->sort : null;
    }

    #[Assert\Callback]
    public function validateSort(ExecutionContextInterface $context): void
    {
        if (null !== $this->sort && !\in_array($this->sort, BackofficePricesQuery::SORTS, true)) {
            $context->buildViolation(BackofficePricesQuery::BAD_SORT)->atPath('sort')->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateImages(ExecutionContextInterface $context): void
    {
        if (null !== $this->images && 'none' !== $this->images) {
            $context->buildViolation(self::BAD_IMAGES)->atPath('images')->addViolation();
        }
    }

    public function withoutImages(): bool
    {
        return 'none' === $this->images;
    }
}

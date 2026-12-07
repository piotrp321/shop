<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Export;

use App\Pricing\UI\Http\BackofficePricesQuery;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of prices ({@see PriceExportSource}): those of the price list, without its paging, with the
 * list's rules and messages (BackofficePricesQuery). The sort of the list is accepted and has no effect: the file is in the
 * order of the product id (docs/features/csv-transfer/spec.md, E6).
 */
final readonly class PriceExportQuery
{
    public function __construct(
        #[Assert\Sequentially([
            new TextCharacters(message: BackofficePricesQuery::BAD_TERM),
            new Assert\Length(min: 2, max: 100, normalizer: [Text::class, 'normalize']),
        ])]
        public ?string $q = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid]
        public ?string $category = null,
        // A string checked by validateSort: a value of another kind (`sort[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', enum: BackofficePricesQuery::SORTS, nullable: true)]
        public mixed $sort = null,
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
}

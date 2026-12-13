<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http\Export;

use App\Inventory\UI\Http\BackofficeStockQuery;
use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of stock ({@see StockExportSource}): all those of the stock list, without its paging, with the list's
 * rules and messages (BackofficeStockQuery). The sort of the list is accepted and has no effect: the file is in the order of
 * the product id (docs/features/csv-transfer/spec.md, E6).
 */
final readonly class StockExportQuery
{
    public function __construct(
        #[Assert\Sequentially([
            new TextCharacters(message: BackofficeStockQuery::BAD_TERM),
            new Assert\Length(min: 2, max: 100, normalizer: [Text::class, 'normalize']),
        ])]
        public ?string $q = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid]
        public ?string $category = null,
        // A string checked by validateSort: a value of another kind (`sort[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', enum: BackofficeStockQuery::SORTS, nullable: true)]
        public mixed $sort = null,
        // A string checked by validateLevel: a value of another kind (`level[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', enum: BackofficeStockQuery::LEVELS, nullable: true)]
        public mixed $level = null,
        // A UUID checked by validateWarehouseId: a value of another kind (`warehouseId[]=…`) gets the same Polish message.
        #[OA\Property(type: 'string', format: 'uuid', nullable: true)]
        public mixed $warehouseId = null,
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

    public function warehouseId(): ?string
    {
        return \is_string($this->warehouseId) ? $this->warehouseId : null;
    }

    public function level(): ?string
    {
        return \is_string($this->level) ? $this->level : null;
    }

    #[Assert\Callback]
    public function validateSort(ExecutionContextInterface $context): void
    {
        if (null !== $this->sort && !\in_array($this->sort, BackofficeStockQuery::SORTS, true)) {
            $context->buildViolation(BackofficeStockQuery::BAD_SORT)->atPath('sort')->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateLevel(ExecutionContextInterface $context): void
    {
        if (null === $this->level) {
            return;
        }
        if (!\in_array($this->level, BackofficeStockQuery::LEVELS, true)) {
            $context->buildViolation(BackofficeStockQuery::BAD_LEVEL)->atPath('level')->addViolation();

            return;
        }
        foreach (['q' => $this->q, 'category' => $this->category, 'sort' => $this->sort] as $path => $value) {
            if (null !== $value) {
                $context->buildViolation(BackofficeStockQuery::LEVEL_EXCLUDES)->atPath($path)->addViolation();
            }
        }
    }

    /** The list's rule (BackofficeStockQuery::validateWarehouseId): a UUID, and not with the level. */
    #[Assert\Callback]
    public function validateWarehouseId(ExecutionContextInterface $context): void
    {
        if (null === $this->warehouseId) {
            return;
        }
        if (!\is_string($this->warehouseId) || '' === $this->warehouseId) {
            $context->buildViolation(BackofficeStockQuery::BAD_WAREHOUSE_ID)->atPath('warehouseId')->addViolation();

            return;
        }
        $context->getValidator()->inContext($context)->atPath('warehouseId')->validate($this->warehouseId, new Assert\Uuid(message: BackofficeStockQuery::BAD_WAREHOUSE_ID));
        if (null !== $this->level) {
            $context->buildViolation(BackofficeStockQuery::LEVEL_EXCLUDES_WAREHOUSE)->atPath('level')->addViolation();
        }
    }
}

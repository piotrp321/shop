<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Export;

use App\Pricing\Domain\DiscountCode\DiscountCodeValue;
use App\Pricing\UI\Http\DiscountCode\DiscountCodeListQuery;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the discount code list ({@see DiscountCodeExportSource}): those of the list, without its
 * paging. The rules and messages are the list's: the query is checked as a DiscountCodeListQuery of the same values.
 */
final readonly class DiscountCodeExportQuery
{
    public function __construct(
        #[OA\Property(type: 'string', enum: DiscountCodeListQuery::STATUSES, nullable: true)]
        public mixed $status = null,
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: DiscountCodeValue::MAX_LENGTH)]
        public mixed $q = null,
    ) {
    }

    /**
     * The list query of these filters, its first page.
     */
    public function list(): DiscountCodeListQuery
    {
        return new DiscountCodeListQuery($this->status, $this->q);
    }

    /**
     * Every rule of the list, with its messages at the same fields.
     */
    #[Assert\Callback]
    public function validateAsTheList(ExecutionContextInterface $context): void
    {
        $context->getValidator()->inContext($context)->validate($this->list());
    }
}

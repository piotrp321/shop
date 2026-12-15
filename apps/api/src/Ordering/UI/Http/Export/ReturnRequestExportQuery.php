<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\Application\Query\ReturnRequestSearch;
use App\Ordering\Domain\OrderOwner;
use App\Ordering\UI\Http\BackofficeReturnRequestListQuery;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the list of the return and complaint requests (ReturnRequestExportSource): the status,
 * the kind, the number and the account of the list, without its paging. The rules and messages are the list's: the query is checked as a
 * BackofficeReturnRequestListQuery of the same values.
 */
final readonly class ReturnRequestExportQuery
{
    public function __construct(
        #[OA\Property(type: 'string', enum: BackofficeReturnRequestListQuery::STATUSES, nullable: true)]
        public ?string $status = null,
        #[OA\Property(type: 'string', enum: BackofficeReturnRequestListQuery::KINDS, nullable: true)]
        public ?string $kind = null,
        #[OA\Property(type: 'string', nullable: true, maxLength: ReturnRequestSearch::MAX_LENGTH)]
        public mixed $q = null,
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: OrderOwner::MAX_CUSTOMER_ID_LENGTH)]
        public mixed $customerId = null,
    ) {
    }

    /**
     * The list query of these filters, its first page.
     */
    public function list(): BackofficeReturnRequestListQuery
    {
        return new BackofficeReturnRequestListQuery($this->status, $this->kind, q: $this->q, customerId: $this->customerId);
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

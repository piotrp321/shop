<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\Application\Query\ListBackofficeOrders;
use App\Ordering\Domain\OrderOwner;
use App\Ordering\UI\Http\BackofficeOrderListQuery;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the order list (OrderExportSource): the filters and the sort of the order list, without its paging.
 * The rules and messages are the list's: the query is checked as a BackofficeOrderListQuery of the same values.
 */
final readonly class OrderExportQuery
{
    public function __construct(
        #[OA\Property(type: 'string', enum: BackofficeOrderListQuery::STATUSES, nullable: true)]
        public ?string $status = null,
        #[OA\Property(type: 'string', enum: BackofficeOrderListQuery::REFUNDS, nullable: true)]
        public mixed $refund = null,
        #[OA\Property(type: 'string', nullable: true, minLength: 3, maxLength: ListBackofficeOrders::MAX_QUERY_LENGTH)]
        public mixed $q = null,
        #[OA\Property(type: 'string', enum: BackofficeOrderListQuery::SORTS, nullable: true)]
        public mixed $sort = null,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public mixed $placedFrom = null,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public mixed $placedTo = null,
        #[OA\Property(type: 'string', nullable: true, minLength: 1, maxLength: OrderOwner::MAX_CUSTOMER_ID_LENGTH)]
        public mixed $customerId = null,
        #[OA\Property(type: 'string', enum: BackofficeOrderListQuery::PAYMENTS, nullable: true)]
        public mixed $payment = null,
        #[OA\Property(type: 'string', format: 'uuid', nullable: true)]
        public ?string $deliveryMethodId = null,
    ) {
    }

    /**
     * The list query of these filters, its first page.
     */
    public function list(): BackofficeOrderListQuery
    {
        return new BackofficeOrderListQuery($this->status, $this->refund, $this->q, $this->sort, null, ListBackofficeOrders::DEFAULT_PER_PAGE, $this->placedFrom, $this->placedTo, $this->customerId, $this->payment, $this->deliveryMethodId);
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

<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\UI\Http\BackofficeOrderListQuery;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the order list (OrderExportSource): the filters and the sort of the order list, without its paging.
 * The rules and messages are the list's: the query is checked as a BackofficeOrderListQuery of the same values.
 */
final readonly class OrderExportQuery
{
    public function __construct(
        public ?string $status = null,
        public mixed $refund = null,
        public mixed $q = null,
        public mixed $sort = null,
        public mixed $placedFrom = null,
        public mixed $placedTo = null,
        public mixed $customerId = null,
        public mixed $payment = null,
        public ?string $deliveryMethodId = null,
    ) {
    }

    /**
     * The list query of these filters, its first page.
     */
    public function list(): BackofficeOrderListQuery
    {
        return new BackofficeOrderListQuery($this->status, $this->refund, $this->q, $this->sort, null, $this->placedFrom, $this->placedTo, $this->customerId, $this->payment, $this->deliveryMethodId);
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

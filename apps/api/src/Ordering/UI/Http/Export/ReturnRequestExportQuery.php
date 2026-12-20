<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\UI\Http\BackofficeReturnRequestListQuery;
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
        public ?string $status = null,
        public ?string $kind = null,
        public mixed $q = null,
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

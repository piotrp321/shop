<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\Application\Query\BackofficeCustomerSearchTerm;
use App\Ordering\UI\Http\BackofficeCustomerListQuery;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the customer list (CustomerExportSource): the search of the customer list, without its
 * paging and its sort (the export is read by the customer id). The rule and the message are the list's: the query is
 * checked as a BackofficeCustomerListQuery of the same value.
 */
final readonly class CustomerExportQuery
{
    public function __construct(
        #[OA\Property(type: 'string', nullable: true, minLength: 3, maxLength: BackofficeCustomerSearchTerm::MAX_LENGTH)]
        public mixed $q = null,
    ) {
    }

    /**
     * The list query of these filters, its first page.
     */
    public function list(): BackofficeCustomerListQuery
    {
        return new BackofficeCustomerListQuery($this->q);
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

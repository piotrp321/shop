<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Export;

use App\Payment\UI\Http\Backoffice\PaymentRefundListQuery;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the refunds of payments (PaymentRefundExportSource): the state of the list, without its
 * paging. The rules and messages are the list's: the query is checked as a PaymentRefundListQuery of the same value.
 */
final readonly class PaymentRefundExportQuery
{
    public function __construct(
        #[OA\Property(type: 'string', enum: PaymentRefundListQuery::STATES, default: 'pending')]
        public mixed $state = 'pending',
    ) {
    }

    /**
     * The list query of these filters, its first page.
     */
    public function list(): PaymentRefundListQuery
    {
        return new PaymentRefundListQuery($this->state);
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

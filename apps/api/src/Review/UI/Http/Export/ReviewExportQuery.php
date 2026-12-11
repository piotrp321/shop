<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Export;

use App\Review\UI\Http\BackofficeReviewListQuery;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the list of the reviews (ReviewExportSource): the status of the list, without its
 * paging. The rules and messages are the list's: the query is checked as a BackofficeReviewListQuery of the same value.
 */
final readonly class ReviewExportQuery
{
    public function __construct(
        #[OA\Property(type: 'string', enum: BackofficeReviewListQuery::STATUSES, nullable: true)]
        public ?string $status = null,
    ) {
    }

    /**
     * Every rule of the list, with its messages at the same fields.
     */
    #[Assert\Callback]
    public function validateAsTheList(ExecutionContextInterface $context): void
    {
        $context->getValidator()->inContext($context)->validate(new BackofficeReviewListQuery($this->status));
    }
}

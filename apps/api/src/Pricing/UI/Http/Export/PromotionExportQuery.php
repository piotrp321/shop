<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Export;

use App\Pricing\UI\Http\Promotion\PromotionListQuery;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the promotion list ({@see PromotionExportSource}): those of the list, without its paging. The
 * rules and messages are the list's: the query is checked as a PromotionListQuery of the same values.
 */
final readonly class PromotionExportQuery
{
    public function __construct(
        #[OA\Property(type: 'string', enum: PromotionListQuery::STATUSES, nullable: true)]
        public ?string $status = null,
        #[OA\Property(type: 'string', enum: PromotionListQuery::TYPES, nullable: true)]
        public ?string $type = null,
        #[OA\Property(type: 'string', nullable: true)]
        public ?string $q = null,
    ) {
    }

    /**
     * The list query of these filters, its first page.
     */
    public function list(): PromotionListQuery
    {
        return new PromotionListQuery($this->status, $this->type, $this->q);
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

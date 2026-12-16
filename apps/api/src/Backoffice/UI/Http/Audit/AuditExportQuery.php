<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the audit trail: those of its list, with its rules and messages.
 */
final readonly class AuditExportQuery
{
    public function __construct(
        #[OA\Property(type: 'string', nullable: true)]
        public mixed $actorId = null,
        #[OA\Property(type: 'string', nullable: true)]
        public mixed $resourceType = null,
        #[OA\Property(type: 'string', nullable: true)]
        public mixed $resourceId = null,
        #[OA\Property(type: 'string', nullable: true)]
        public mixed $action = null,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public mixed $from = null,
        #[OA\Property(type: 'string', format: 'date', nullable: true)]
        public mixed $to = null,
    ) {
    }

    /**
     * The list query of these filters, its first page.
     */
    public function list(): AuditEntryListQuery
    {
        return new AuditEntryListQuery($this->actorId, $this->resourceType, $this->resourceId, $this->action, $this->from, $this->to);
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

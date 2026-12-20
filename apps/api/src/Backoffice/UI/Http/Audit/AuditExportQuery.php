<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of the export of the audit trail: those of its list, with its rules and messages.
 */
final readonly class AuditExportQuery
{
    public function __construct(
        public mixed $actorId = null,
        public mixed $resourceType = null,
        public mixed $resourceId = null,
        public mixed $action = null,
        public mixed $from = null,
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

<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

/**
 * The filters of the audit trail, of its list and of its export (docs/features/audit-log/spec.md, "Odczyt"): each one
 * optional, all ANDed. The actor and the resource are the recorded ones, so a deleted account or resource is found too.
 */
final readonly class AuditEntryFilter
{
    /**
     * @param \DateTimeImmutable|null $from  the first moment, included
     * @param \DateTimeImmutable|null $until the end, excluded
     */
    public function __construct(
        public ?string $actorId = null,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public ?string $action = null,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $until = null,
    ) {
    }
}

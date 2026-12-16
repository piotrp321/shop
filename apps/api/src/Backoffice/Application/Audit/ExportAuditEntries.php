<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

/**
 * A page of the export of the audit trail: the entries of the filter recorded up to the start of the job, in the order
 * of the list.
 */
final readonly class ExportAuditEntries
{
    /**
     * @param array<string, mixed>|null $cursor the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public AuditEntryFilter $filter,
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

/**
 * A page of the audit trail, newest first; the bounded count of the entries only on the first page.
 */
final readonly class ListAuditEntries
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;

    public function __construct(
        public AuditEntryFilter $filter,
        public ?string $after,
        public int $perPage = self::DEFAULT_PER_PAGE,
    ) {
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new \InvalidArgumentException('The page size of the audit trail is out of range.');
        }
    }
}

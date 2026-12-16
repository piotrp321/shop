<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

/**
 * One entry of the audit trail.
 *
 * @see AuditEntryNotFound
 */
final readonly class GetAuditEntry
{
    public function __construct(public string $id)
    {
    }
}

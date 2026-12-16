<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

/**
 * The retention of the audit trail (docs/features/audit-log/spec.md, D4): an entry is kept one year.
 */
interface AuditEntryRetention
{
    public const string PERIOD = '-1 year';

    /**
     * Removes the entries older than the period, oldest first, each batch in its own transaction, until none is left.
     * A second run at the same time removes the rest or nothing.
     *
     * @param int $batchSize greater than zero
     *
     * @return int the entries removed
     */
    public function purgeExpired(int $batchSize): int;
}

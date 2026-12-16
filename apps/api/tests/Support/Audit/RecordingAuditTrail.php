<?php

declare(strict_types=1);

namespace App\Tests\Support\Audit;

use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;

/**
 * The audit trail of a unit test of a handler: keeps the changes recorded and the confirmations of no change.
 */
final class RecordingAuditTrail implements AuditTrail
{
    /** @var list<AuditChange> */
    public array $changes = [];

    public int $noChanges = 0;

    public function record(AuditChange $change): void
    {
        $this->changes[] = $change;
    }

    public function noChange(): void
    {
        ++$this->noChanges;
    }
}

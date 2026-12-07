<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * The statuses of an export job (docs/features/csv-transfer/spec.md, E9).
 */
enum ExportStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** A pending or running job: it counts against the limit of active jobs (W2) and can be cancelled. */
    public function isActive(): bool
    {
        return self::Pending === $this || self::Running === $this;
    }
}

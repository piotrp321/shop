<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

/**
 * The statuses of an import job (docs/features/csv-transfer/spec.md, I2).
 */
enum ImportStatus: string
{
    case Pending = 'pending';
    case Validating = 'validating';
    case AwaitingApproval = 'awaiting_approval';
    case Running = 'running';
    case Completed = 'completed';
    case CompletedWithErrors = 'completed_with_errors';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** A job that counts against the limit of active jobs (W2) and cannot be removed before it is cancelled (R3). */
    public function isActive(): bool
    {
        return self::Pending === $this || self::Validating === $this || self::Running === $this;
    }

    /** A job that can still be cancelled (I15). */
    public function isCancellable(): bool
    {
        return $this->isActive() || self::AwaitingApproval === $this;
    }
}

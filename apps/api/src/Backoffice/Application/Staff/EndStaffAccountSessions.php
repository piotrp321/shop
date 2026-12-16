<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;

/**
 * Ends every session of a staff account, the second step of a deactivation (docs/features/staff-admin/spec.md,
 * "Operacje na koncie"): in a transaction of its own after the deactivation and its history are committed, so a failed
 * logout keeps them, and the retry of the deactivation ends the sessions again.
 */
final readonly class EndStaffAccountSessions
{
    public function __construct(
        public AccessActor $actor,
        public string $staffId,
    ) {
    }
}

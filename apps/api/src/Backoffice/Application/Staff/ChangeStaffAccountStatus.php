<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;

/**
 * Activates or deactivates a staff account (docs/features/staff-admin/spec.md, D9): its roles stay; the sessions of a
 * deactivated account end in EndStaffAccountSessions, sent after it.
 */
final readonly class ChangeStaffAccountStatus
{
    public function __construct(
        public AccessActor $actor,
        public string $staffId,
        public bool $active,
    ) {
    }
}

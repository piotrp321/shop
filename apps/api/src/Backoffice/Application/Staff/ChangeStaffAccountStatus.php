<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;

/**
 * Activates or deactivates a staff account (docs/features/staff-admin/spec.md, D9): a deactivation ends its sessions,
 * its roles stay.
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

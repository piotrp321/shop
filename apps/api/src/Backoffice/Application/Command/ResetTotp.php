<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Access\AccessActor;

/**
 * Removes the TOTP of a staff account; the caller then ends its sessions with `EndStaffSessions` (docs/features/admin-totp/spec.md, T6, T7).
 */
final readonly class ResetTotp
{
    public function __construct(
        public AccessActor $actor,
        public string $staffId,
    ) {
    }
}

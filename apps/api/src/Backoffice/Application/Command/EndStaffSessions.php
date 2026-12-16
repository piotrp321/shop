<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

/**
 * Ends the sessions of one staff account, or of every account without `$staffId`, after a committed change of its
 * login (docs/features/admin-totp/spec.md, T6, T7): a failure here leaves the change and its audit entry in place,
 * and a retry of the request ends the sessions (docs/features/audit-log/spec.md, "Zapis (D2)").
 */
final readonly class EndStaffSessions
{
    public function __construct(
        public string $actorId,
        public ?string $staffId,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

/**
 * Takes the stored action CONFIGURE_TOTP off one staff account, or off every account without `$staffId`, after a
 * committed exemption or a committed switch-off of the requirement (docs/features/admin-totp/spec.md): a failure here
 * leaves the change and its audit entry in place, and a retry of the request clears the action
 * (docs/features/audit-log/spec.md, "Zapis (D2)").
 */
final readonly class ClearPendingTotpSetup
{
    public function __construct(
        public string $actorId,
        public ?string $staffId,
    ) {
    }
}

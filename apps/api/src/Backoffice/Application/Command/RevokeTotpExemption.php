<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

/**
 * Ends the exemption of a staff account from TOTP and its sessions (docs/features/admin-totp/spec.md, T6, T7).
 */
final readonly class RevokeTotpExemption
{
    public function __construct(
        public string $actorId,
        public string $staffId,
    ) {
    }
}

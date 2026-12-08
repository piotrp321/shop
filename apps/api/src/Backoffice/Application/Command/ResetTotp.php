<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

/**
 * Removes the TOTP of a staff account and ends its sessions (docs/features/admin-totp/spec.md, T6, T7).
 */
final readonly class ResetTotp
{
    public function __construct(
        public string $actorId,
        public string $staffId,
    ) {
    }
}

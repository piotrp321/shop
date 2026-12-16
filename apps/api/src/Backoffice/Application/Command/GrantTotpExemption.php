<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

use App\Backoffice\Application\Access\AccessActor;

/**
 * Exempts a staff account from TOTP (docs/features/admin-totp/spec.md, T3, T7). The actor is the `sub` of the administrator.
 */
final readonly class GrantTotpExemption
{
    public function __construct(
        public AccessActor $actor,
        public string $staffId,
    ) {
    }
}

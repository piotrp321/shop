<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Command;

/**
 * Turns the global requirement of TOTP on or off (docs/features/admin-totp/spec.md, T1, T4, T6).
 */
final readonly class SetTotpRequired
{
    public function __construct(
        public string $actorId,
        public bool $required,
    ) {
    }
}

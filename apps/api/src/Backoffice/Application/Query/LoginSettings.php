<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

/**
 * The login settings of the staff (docs/features/admin-totp/spec.md, T1).
 */
final readonly class LoginSettings
{
    public function __construct(
        public bool $totpRequired,
    ) {
    }
}

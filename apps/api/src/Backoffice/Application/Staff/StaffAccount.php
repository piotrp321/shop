<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

/**
 * A staff account as the panel shows it (docs/features/admin-totp/spec.md, T8).
 */
final readonly class StaffAccount
{
    /**
     * @param bool $superAdmin the account has the realm role of the superadministrator (docs/features/staff-rbac/spec.md, D4)
     */
    public function __construct(
        public string $id,
        public string $username,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $email,
        public bool $enabled,
        public bool $superAdmin,
        public bool $totpConfigured,
        public bool $totpExempt,
        public bool $testAccount,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

/**
 * A staff account as the panel shows it (docs/features/admin-totp/spec.md, T8).
 */
final readonly class StaffAccount
{
    /**
     * @param list<string> $staffRoles the staff roles of the account (admin, support, warehouse, marketing), effective
     */
    public function __construct(
        public string $id,
        public string $username,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $email,
        public bool $enabled,
        public array $staffRoles,
        public bool $totpConfigured,
        public bool $totpExempt,
        public bool $testAccount,
    ) {
    }
}

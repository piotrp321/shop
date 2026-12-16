<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

/**
 * A staff account to create (docs/features/staff-admin/spec.md, "Zakładanie konta"): its id is computed by the caller,
 * so a retry finds the account it created; the texts are validated and normalized.
 */
final readonly class NewStaffAccount
{
    public function __construct(
        public string $id,
        public string $username,
        public string $firstName,
        public string $lastName,
        public string $email,
    ) {
    }
}

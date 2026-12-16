<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

/**
 * A staff account with its roles and what the actor may do with it.
 */
final readonly class StaffAccountView
{
    /**
     * @param array<string, string> $roles
     */
    public function __construct(
        public StaffAccount $account,
        public array $roles,
        public bool $canManageSecurity,
        public bool $canManageAccess,
    ) {
    }
}

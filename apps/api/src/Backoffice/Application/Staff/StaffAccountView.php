<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Profile\AvatarView;

/**
 * A staff account with its roles, its avatar and what the actor may do with it.
 */
final readonly class StaffAccountView
{
    /**
     * @param array<string, string> $roles
     */
    public function __construct(
        public StaffAccount $account,
        public array $roles,
        public ?AvatarView $avatar,
        public bool $canManageSecurity,
        public bool $canManageAccess,
        public bool $canManageAccount,
    ) {
    }
}

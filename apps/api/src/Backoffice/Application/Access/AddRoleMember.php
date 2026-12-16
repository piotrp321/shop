<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * Gives the role to a staff member (from the details of the role).
 */
final readonly class AddRoleMember
{
    public function __construct(
        public string $roleId,
        public string $staffId,
        public AccessActor $actor,
    ) {
    }
}

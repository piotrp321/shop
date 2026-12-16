<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * Takes the role off a staff member (from the details of the role).
 */
final readonly class RemoveRoleMember
{
    public function __construct(
        public string $roleId,
        public string $staffId,
        public AccessActor $actor,
    ) {
    }
}

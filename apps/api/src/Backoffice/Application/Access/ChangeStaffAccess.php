<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * Sets the roles and the direct permissions of a staff member as the panel saw them at the version given.
 */
final readonly class ChangeStaffAccess
{
    /**
     * @param list<string> $roleIds
     * @param list<string> $permissions
     */
    public function __construct(
        public string $staffId,
        public AccessActor $actor,
        public int $expectedVersion,
        public array $roleIds,
        public array $permissions,
    ) {
    }
}

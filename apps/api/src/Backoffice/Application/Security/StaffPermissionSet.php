<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Security;

/**
 * The roles and the effective permissions of a staff member: the union of the permissions of the roles and the direct
 * ones, only the keys of the current catalog.
 */
final readonly class StaffPermissionSet
{
    /**
     * @param array<string, string> $roles       id => name, by name
     * @param list<string>          $permissions in the order of the catalog
     */
    public function __construct(
        public array $roles,
        public array $permissions,
    ) {
    }

    public static function none(): self
    {
        return new self([], []);
    }
}

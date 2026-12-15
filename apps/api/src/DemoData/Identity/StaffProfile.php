<?php

declare(strict_types=1);

namespace App\DemoData\Identity;

/**
 * What the plan says of one staff number: the department (it only picks the roles, it is not a group), the names of the
 * Shop roles, the direct permissions (a closed set) and whether the account is enabled.
 */
final readonly class StaffProfile
{
    /**
     * @param list<string> $roles  names of the roles of backoffice_role, the first is the main one
     * @param list<string> $direct the direct permissions, closed under `requires`
     */
    public function __construct(
        public string $department,
        public array $roles,
        public array $direct,
        public bool $active,
    ) {
    }
}

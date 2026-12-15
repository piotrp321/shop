<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * The access of a staff member (docs/features/staff-rbac/spec.md, "Kontrakt API").
 */
final readonly class StaffAccessView
{
    /**
     * @param array<string, string>                                                                            $roles       id => name, by name
     * @param list<string>                                                                                     $permissions
     * @param list<array{key: string, sources: list<array{type: string, roleId?: string, roleName?: string}>}> $effective
     */
    public function __construct(
        public bool $superAdmin,
        public array $roles,
        public array $permissions,
        public array $effective,
        public int $version,
        public bool $canManage,
    ) {
    }
}

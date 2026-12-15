<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;

/**
 * Who changes access: their id and name for the history, and the effective permissions of their request, which bound
 * what they may give (docs/features/staff-rbac/spec.md, "Reguła przewagi").
 */
final readonly class AccessActor
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public string $id,
        public string $name,
        public bool $superAdmin,
        public array $permissions,
    ) {
    }

    public function has(string $permission): bool
    {
        return \in_array($permission, $this->permissions, true);
    }

    public static function of(AuthenticatedStaffMember $member): self
    {
        return new self($member->id(), $member->name() ?? $member->username(), $member->isSuperAdmin(), $member->permissions());
    }
}

<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;

/**
 * The rule of dominance (docs/features/staff-rbac/spec.md, "Reguła przewagi"): an actor changes a role or a staff
 * member only when everything involved, before and after the change, is within their own effective permissions. A
 * staff member is never changed by themselves nor when they are a superadministrator; the superadministrator dominates
 * everything else. A change or a deletion of a role changes the access of every member, so it also needs the effective
 * permissions of the members (memberSets) within those of the actor.
 */
final class AccessRules
{
    /**
     * The effective permissions of the members of the role, as sets to pass to canManageRole with the permissions of
     * the role when the role itself changes or goes. Without the actor: what they hold only narrows then, as the role
     * after the change is within their permissions. None for a superadministrator, who dominates every member.
     *
     * @return list<list<string>>
     */
    public static function memberSets(AccessActor $actor, string $roleId, StaffAccessStore $store, StaffPermissionsSource $permissions): array
    {
        if ($actor->superAdmin) {
            return [];
        }
        $members = array_values(array_diff($store->memberIds($roleId), [$actor->id]));

        return array_values(array_map(static fn (StaffPermissionSet $set): array => $set->permissions, $permissions->ofMany($members)));
    }

    /**
     * @param list<string> ...$sets the permissions of the role before and after, and for a change or a deletion of the
     *                              role those of its members (memberSets)
     */
    public static function canManageRole(AccessActor $actor, array ...$sets): bool
    {
        return $actor->superAdmin || self::within($actor, $sets);
    }

    /**
     * @param list<string> ...$sets the effective permissions of the staff member before and after
     */
    public static function canManageStaff(AccessActor $actor, string $staffId, bool $targetSuperAdmin, array ...$sets): bool
    {
        if ($targetSuperAdmin || $staffId === $actor->id) {
            return false;
        }

        return $actor->superAdmin || self::within($actor, $sets);
    }

    /**
     * @param list<string> ...$sets
     *
     * @throws AccessChangeForbidden
     */
    public static function assertCanManageRole(AccessActor $actor, array ...$sets): void
    {
        if (!self::canManageRole($actor, ...$sets)) {
            throw new AccessChangeForbidden();
        }
    }

    /**
     * @param list<string> ...$sets
     *
     * @throws AccessChangeForbidden
     */
    public static function assertCanManageStaff(AccessActor $actor, string $staffId, bool $targetSuperAdmin, array ...$sets): void
    {
        if (!self::canManageStaff($actor, $staffId, $targetSuperAdmin, ...$sets)) {
            throw new AccessChangeForbidden();
        }
    }

    /**
     * @param array<array-key, list<string>> $sets
     */
    private static function within(AccessActor $actor, array $sets): bool
    {
        foreach ($sets as $set) {
            if ([] !== array_diff($set, $actor->permissions)) {
                return false;
            }
        }

        return true;
    }
}

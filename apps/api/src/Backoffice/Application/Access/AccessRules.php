<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * The rule of dominance (docs/features/staff-rbac/spec.md, "Reguła przewagi"): an actor changes a role or a staff
 * member only when everything involved, before and after the change, is within their own effective permissions. A
 * staff member is never changed by themselves nor when they are a superadministrator; the superadministrator dominates
 * everything else.
 */
final class AccessRules
{
    /**
     * @param list<string> ...$sets the permissions of the role before and after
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

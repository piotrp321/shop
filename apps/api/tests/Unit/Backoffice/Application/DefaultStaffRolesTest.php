<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Application;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog;
use PHPUnit\Framework\TestCase;

/**
 * The seed writes the default roles without the rule of the stored sets (AccessCommands): a role that misses what its
 * permissions require would be one the panel cannot save again, and a staff member would lack the reads the operation
 * needs (the picking plan of orders.fulfil, the variants with prices of the promotions).
 */
final class DefaultStaffRolesTest extends TestCase
{
    public function testEveryDefaultRoleIsAClosedSetOfTheCatalog(): void
    {
        foreach (DefaultStaffRoles::all() as $role) {
            self::assertSame([], PermissionCatalog::unknown($role['permissions']), $role['name']);
            self::assertSame([], PermissionCatalog::missing($role['permissions']), $role['name']);
        }
    }

    /**
     * Switching TOTP off for every staff member is the superadministrator's until somebody gives the permission on
     * purpose (docs/features/staff-rbac/spec.md, "Role domyślne").
     */
    public function testNoDefaultRoleChangesTheLoginPolicy(): void
    {
        foreach (DefaultStaffRoles::all() as $role) {
            self::assertNotContains(PermissionCatalog::STAFF_LOGIN_POLICY_MANAGE, $role['permissions'], $role['name']);
        }
        self::assertSame(
            [PermissionCatalog::STAFF_LOGIN_POLICY_MANAGE],
            array_values(array_diff(PermissionCatalog::all(), DefaultStaffRoles::all()[DefaultStaffRoles::ADMINISTRATOR]['permissions'])),
            'Administrator has every other permission.',
        );
    }
}

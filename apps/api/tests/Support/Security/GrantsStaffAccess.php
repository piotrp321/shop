<?php

declare(strict_types=1);

namespace App\Tests\Support\Security;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use Doctrine\DBAL\Connection;

/**
 * The access of the staff member of a test token in shop_test, written in the transaction of the test (rolled back
 * after it): the roles of DefaultStaffRoles, or permissions given directly. Every call replaces the access of that
 * member, so the next request sees exactly what the last call gave (the permissions are read once per request).
 *
 * For a WebTestCase or KernelTestCase whose kernel is booted (after createClient()). A superadministrator needs no
 * row: TestTokenFactory::staff(['admin']).
 */
trait GrantsStaffAccess
{
    /**
     * A token of TestTokenFactory::STAFF_ID (or the `sub` of $claims) holding exactly the given default roles.
     *
     * @param list<string>         $roleIds ids of DefaultStaffRoles
     * @param array<string, mixed> $claims
     */
    protected static function staffWithRoles(array $roleIds, array $claims = []): string
    {
        return self::staffWithAccess($roleIds, [], $claims);
    }

    /**
     * A token of TestTokenFactory::STAFF_ID (or the `sub` of $claims) holding exactly the given permissions, given
     * directly (no role).
     *
     * @param list<string>         $permissions keys of PermissionCatalog
     * @param array<string, mixed> $claims
     */
    protected static function staffWithPermissions(array $permissions, array $claims = []): string
    {
        return self::staffWithAccess([], $permissions, $claims);
    }

    /**
     * A token of TestTokenFactory::STAFF_ID (or the `sub` of $claims) holding exactly the given default roles and
     * direct permissions.
     *
     * @param list<string>         $roleIds     ids of DefaultStaffRoles
     * @param list<string>         $permissions keys of PermissionCatalog
     * @param array<string, mixed> $claims
     */
    protected static function staffWithAccess(array $roleIds, array $permissions, array $claims = []): string
    {
        $connection = self::staffAccessConnection();
        $staffId = self::replaceStaffAccess($connection, $claims);
        if ([] !== $roleIds) {
            foreach (DefaultStaffRoles::all() as $id => $role) {
                $connection->executeStatement(
                    'INSERT INTO backoffice_role (id, name, description, permissions, version, created_at, updated_at)
                     VALUES (:id, :name, :description, :permissions, 1, now(), now()) ON CONFLICT (id) DO NOTHING',
                    ['id' => $id, 'name' => $role['name'], 'description' => $role['description'], 'permissions' => json_encode($role['permissions'], \JSON_THROW_ON_ERROR)],
                );
            }
        }
        foreach ($roleIds as $roleId) {
            $connection->insert('backoffice_staff_role', ['staff_id' => $staffId, 'role_id' => $roleId]);
        }
        if ([] !== $permissions) {
            $connection->executeStatement(
                'INSERT INTO backoffice_staff_access (staff_id, permissions, version, updated_at) VALUES (:staff, :permissions, 1, now())',
                ['staff' => $staffId, 'permissions' => json_encode($permissions, \JSON_THROW_ON_ERROR)],
            );
        }

        return TestTokenFactory::staff([], $claims);
    }

    /**
     * Removes the roles and the direct permissions of the member of the claims; returns its id.
     *
     * @param array<string, mixed> $claims
     */
    private static function replaceStaffAccess(Connection $connection, array $claims): string
    {
        $staffId = $claims['sub'] ?? TestTokenFactory::STAFF_ID;
        self::assertIsString($staffId);
        $connection->delete('backoffice_staff_role', ['staff_id' => $staffId]);
        $connection->delete('backoffice_staff_access', ['staff_id' => $staffId]);

        return $staffId;
    }

    private static function staffAccessConnection(): Connection
    {
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}

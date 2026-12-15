<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Security;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Infrastructure\Security\StaffUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StaffUserTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, list<string>, list<string>}> superadministrator, permissions, security roles
     */
    public static function access(): iterable
    {
        yield 'one permission' => [false, [PermissionCatalog::CATALOG_PRODUCTS_VIEW], ['ROLE_STAFF']];
        yield 'the superadministrator without a row' => [true, [], ['ROLE_STAFF']];
        yield 'no permission' => [false, [], []];
        yield 'only keys outside the catalog' => [false, ['orders.delete', 'ROLE_STAFF', ''], []];
    }

    /**
     * @param list<string> $permissions
     * @param list<string> $expected
     */
    #[DataProvider('access')]
    public function testRoleStaffNeedsAPermissionOrTheSuperadministrator(bool $superAdmin, array $permissions, array $expected): void
    {
        self::assertSame($expected, (new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'staff', $superAdmin, $permissions))->getRoles());
    }

    public function testTheSuperadministratorHasEveryPermissionOfTheCatalog(): void
    {
        $user = new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'staff', true, []);

        self::assertSame(PermissionCatalog::all(), $user->permissions());
        self::assertTrue($user->hasPermission(PermissionCatalog::STAFF_SECURITY_MANAGE));
    }
}

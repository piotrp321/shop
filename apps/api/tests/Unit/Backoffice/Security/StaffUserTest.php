<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Security;

use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Backoffice\Infrastructure\Security\StaffUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StaffUserTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, list<string>, list<string>, list<string>}> superadministrator, permissions given, permissions kept, security roles
     */
    public static function permissions(): iterable
    {
        yield 'superadministrator' => [true, [], P::all(), ['ROLE_STAFF']];
        yield 'one permission' => [false, [P::ORDERS_VIEW], [P::ORDERS_VIEW], ['ROLE_STAFF']];
        yield 'unknown keys and duplicates dropped' => [false, [P::ORDERS_VIEW, 'orders.delete', P::ORDERS_VIEW], [P::ORDERS_VIEW], ['ROLE_STAFF']];
        yield 'only unknown keys' => [false, ['ROLE_STAFF', 'admin'], [], []];
        yield 'no permission' => [false, [], [], []];
    }

    /**
     * @param list<string> $given
     * @param list<string> $kept
     * @param list<string> $expected
     */
    #[DataProvider('permissions')]
    public function testRoleStaffNeedsAtLeastOnePermission(bool $superAdmin, array $given, array $kept, array $expected): void
    {
        $user = new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'staff', $superAdmin, $given);

        self::assertSame($kept, $user->permissions());
        self::assertSame($expected, $user->getRoles());
    }
}

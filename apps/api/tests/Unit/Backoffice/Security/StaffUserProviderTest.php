<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Backoffice\Infrastructure\Security\StaffUser;
use App\Backoffice\Infrastructure\Security\StaffUserProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The staff member of a verified token (docs/features/staff-rbac/spec.md, "Wymuszanie w API"): the superadministrator
 * from the realm role `admin` without a query, everybody else with the permissions of one query; ROLE_STAFF only with a
 * permission.
 */
final class StaffUserProviderTest extends TestCase
{
    private const string SUB = 'f05dcc92-3f9f-41ba-a905-5325ece4a239';
    private const string ROLE = '0193b5a0-0000-7000-8000-000000000002';

    /** @var \ArrayObject<int, string> the staff ids asked for */
    private \ArrayObject $queries;

    protected function setUp(): void
    {
        $this->queries = new \ArrayObject();
    }

    public function testTheSuperadministratorHasTheWholeCatalogWithoutAQuery(): void
    {
        $user = $this->load(['preferred_username' => 'admin', 'name' => 'Ada Admin', 'realm_access' => ['roles' => ['offline_access', 'admin']]]);

        self::assertTrue((new \ReflectionClass($user))->implementsInterface(AuthenticatedStaffMember::class));
        self::assertSame(self::SUB, $user->id());
        self::assertSame(self::SUB, $user->getUserIdentifier());
        self::assertSame('admin', $user->username());
        self::assertSame('Ada Admin', $user->name());
        self::assertTrue($user->isSuperAdmin());
        self::assertSame(P::all(), $user->permissions());
        self::assertSame(['ROLE_STAFF'], $user->getRoles());
        self::assertSame([], $this->queries->getArrayCopy());
    }

    public function testAnotherStaffMemberHasThePermissionsAndRolesOfOneQuery(): void
    {
        $user = $this->load(['preferred_username' => 'anna', 'realm_access' => ['roles' => ['support', 'totp-exempt']]], new StaffPermissionSet([self::ROLE => 'Obsługa klienta'], [P::ORDERS_CANCEL, P::ORDERS_VIEW]));

        self::assertFalse($user->isSuperAdmin());
        self::assertSame([P::ORDERS_VIEW, P::ORDERS_CANCEL], $user->permissions(), 'In the order of the catalog.');
        self::assertTrue($user->hasPermission(P::ORDERS_VIEW));
        self::assertFalse($user->hasPermission(P::STAFF_VIEW));
        self::assertSame([self::ROLE => 'Obsługa klienta'], $user->roles());
        self::assertSame(['ROLE_STAFF'], $user->getRoles());
        self::assertSame([self::SUB], $this->queries->getArrayCopy());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function realmRolesWithoutTheSuperadministrator(): iterable
    {
        yield 'none' => [[]];
        yield 'case matters' => [['Admin', 'ROLE_ADMIN']];
        yield 'roles not a list' => ['admin'];
        yield 'a nested admin' => [[['admin']]];
    }

    /**
     * No superadministrator without the exact realm role; with no permission in the database there is no ROLE_STAFF, so
     * access_control lets the member reach only /me.
     */
    #[DataProvider('realmRolesWithoutTheSuperadministrator')]
    public function testNoPermissionGivesNoRoleStaff(mixed $roles): void
    {
        $user = $this->load(['preferred_username' => 'anna', 'realm_access' => ['roles' => $roles]]);

        self::assertFalse($user->isSuperAdmin());
        self::assertSame([], $user->permissions());
        self::assertSame([], $user->getRoles());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unusableClaims(): iterable
    {
        yield 'no username' => [['realm_access' => ['roles' => ['admin']]]];
        yield 'empty username' => [['preferred_username' => '', 'realm_access' => ['roles' => ['admin']]]];
        yield 'username not a string' => [['preferred_username' => ['admin']]];
        yield 'no claims at all' => [[]];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('unusableClaims')]
    public function testUnusableClaimsAreRejectedWithoutAQuery(array $claims): void
    {
        try {
            $this->load($claims);
            self::fail('The claims were accepted.');
        } catch (UserNotFoundException) {
        }
        self::assertSame([], $this->queries->getArrayCopy());
    }

    public function testEmptyIdentifierIsRejected(): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->provider(StaffPermissionSet::none())->loadUserByIdentifier('', ['preferred_username' => 'admin']);
    }

    public function testSupportsOnlyStaffUsers(): void
    {
        $provider = $this->provider(StaffPermissionSet::none());

        self::assertTrue($provider->supportsClass(StaffUser::class));
        self::assertFalse($provider->supportsClass(InMemoryUser::class));
        $this->expectException(UnsupportedUserException::class);
        $provider->refreshUser(new InMemoryUser('x', null));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function load(array $claims, ?StaffPermissionSet $set = null): StaffUser
    {
        return $this->provider($set ?? StaffPermissionSet::none())->loadUserByIdentifier(self::SUB, ['sub' => self::SUB, ...$claims]);
    }

    private function provider(StaffPermissionSet $set): StaffUserProvider
    {
        return new StaffUserProvider(new class($set, $this->queries) implements StaffPermissionsSource {
            /**
             * @param \ArrayObject<int, string> $queries
             */
            public function __construct(private readonly StaffPermissionSet $set, private readonly \ArrayObject $queries)
            {
            }

            public function of(string $staffId): StaffPermissionSet
            {
                $this->queries[] = $staffId;

                return $this->set;
            }

            public function ofMany(array $staffIds): array
            {
                throw new \LogicException('Not used by the provider.');
            }
        });
    }
}

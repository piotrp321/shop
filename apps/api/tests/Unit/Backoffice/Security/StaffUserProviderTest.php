<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Security;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Backoffice\Infrastructure\Security\StaffUser;
use App\Backoffice\Infrastructure\Security\StaffUserProvider;
use App\Tests\Support\Security\RecordingStaffPermissionsSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class StaffUserProviderTest extends TestCase
{
    private const string SUB = 'f05dcc92-3f9f-41ba-a905-5325ece4a239';

    public function testTheSuperadministratorHasEveryPermissionWithoutAQuery(): void
    {
        $source = $this->source(new StaffPermissionSet([], [PermissionCatalog::ORDERS_VIEW]));
        $user = $this->load(['preferred_username' => 'admin', 'realm_access' => ['roles' => ['admin', 'offline_access']]], $source);

        self::assertTrue((new \ReflectionClass($user))->implementsInterface(AuthenticatedStaffMember::class));
        self::assertSame(self::SUB, $user->id());
        self::assertSame(self::SUB, $user->getUserIdentifier());
        self::assertSame('admin', $user->username());
        self::assertTrue($user->isSuperAdmin());
        self::assertSame(PermissionCatalog::all(), $user->permissions());
        self::assertSame(['ROLE_STAFF'], $user->getRoles());
        self::assertSame([], $source->asked);
    }

    public function testAnotherMemberHasThePermissionsAndRolesOfTheSource(): void
    {
        $source = $this->source(new StaffPermissionSet([DefaultStaffRoles::WAREHOUSE => 'Magazyn'], [PermissionCatalog::ORDERS_VIEW, PermissionCatalog::ORDERS_FULFIL]));
        $user = $this->load(['preferred_username' => 'marek', 'realm_access' => ['roles' => ['Admin', 'support', 'offline_access']]], $source);

        self::assertFalse($user->isSuperAdmin());
        self::assertSame([PermissionCatalog::ORDERS_VIEW, PermissionCatalog::ORDERS_FULFIL], $user->permissions());
        self::assertSame([DefaultStaffRoles::WAREHOUSE => 'Magazyn'], $user->roles());
        self::assertSame(['ROLE_STAFF'], $user->getRoles());
        self::assertSame([self::SUB], $source->asked);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function noSuperadministrator(): iterable
    {
        yield 'no realm access' => [null];
        yield 'roles not a list' => [['roles' => 'admin']];
        yield 'admin nested' => [['roles' => [['admin']]]];
    }

    #[DataProvider('noSuperadministrator')]
    public function testWithoutPermissionsAndTheRealmRoleThereIsNoRoleStaff(mixed $realmAccess): void
    {
        $claims = ['preferred_username' => 'nowy', ...(null === $realmAccess ? [] : ['realm_access' => $realmAccess])];
        $user = $this->load($claims, $this->source(StaffPermissionSet::none()));

        self::assertFalse($user->isSuperAdmin());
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
    public function testUnusableClaimsAreRejected(array $claims): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->load($claims);
    }

    public function testEmptyIdentifierIsRejected(): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->provider()->loadUserByIdentifier('', ['preferred_username' => 'admin']);
    }

    public function testSupportsOnlyStaffUsers(): void
    {
        $provider = $this->provider();

        self::assertTrue($provider->supportsClass(StaffUser::class));
        self::assertFalse($provider->supportsClass(InMemoryUser::class));
        $this->expectException(UnsupportedUserException::class);
        $provider->refreshUser(new InMemoryUser('x', null));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function load(array $claims, ?StaffPermissionsSource $source = null): StaffUser
    {
        return $this->provider($source)->loadUserByIdentifier(self::SUB, ['sub' => self::SUB, ...$claims]);
    }

    private function provider(?StaffPermissionsSource $source = null): StaffUserProvider
    {
        return new StaffUserProvider($source ?? $this->source(StaffPermissionSet::none()));
    }

    private function source(StaffPermissionSet $set): RecordingStaffPermissionsSource
    {
        return new RecordingStaffPermissionsSource($set);
    }
}

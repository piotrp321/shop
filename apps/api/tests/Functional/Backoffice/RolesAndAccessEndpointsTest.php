<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessChangeForbidden;
use App\Backoffice\Application\Access\ChangeStaffAccess;
use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The roles and the access of the staff (docs/features/staff-rbac/spec.md): the sum of roles and direct permissions,
 * the closed sets, the rule of dominance against escalation, the protected superadministrator, the versions and the
 * history. The accounts live in the in-memory Keycloak; the access in shop_test.
 */
final class RolesAndAccessEndpointsTest extends WebTestCase
{
    use GrantsStaffAccess;

    private const string MANAGER = '3c1e5a7b-9d2f-4b80-a6c4-1e3f5a7b9d20';
    private const string ANNA = '6f1d0b8e-2c4a-4e57-9a43-0d6f5e1c2b3a';
    private const string OLGA = '0a7c4e21-9b3d-4f86-8e5a-71c2d9f04b6e';
    private const string SECOND_ADMIN = '5d2e8f13-7a6b-4c90-b1d4-3e8f2a6c9b05';

    /** What the manager of the dominance cases holds: the staff and the orders of a shift leader. */
    private const array MANAGER_PERMISSIONS = [P::STAFF_VIEW, P::STAFF_ROLES_MANAGE, P::ORDERS_VIEW, P::ORDERS_CANCEL];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $directory = self::getContainer()->get(InMemoryStaffDirectory::class);
        self::assertInstanceOf(InMemoryStaffDirectory::class, $directory);
        $directory->reset();
        $directory->add(self::account(TestTokenFactory::STAFF_ID, 'admin', true));
        $directory->add(self::account(self::SECOND_ADMIN, 'drugi.admin', true));
        $directory->add(self::account(self::MANAGER, 'kierownik'));
        $directory->add(self::account(self::ANNA, 'anna'));
        $directory->add(self::account(self::OLGA, 'olga'));
    }

    public function testARoleIsCreatedChangedAndDeletedAndEachStepIsInItsHistory(): void
    {
        $id = $this->createRole('Zmiana nocna', [P::ORDERS_VIEW]);
        $this->send('GET', '/api/v1/admin/roles/'.$id);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['name' => 'Zmiana nocna', 'description' => 'Opis', 'permissions' => [P::ORDERS_VIEW], 'memberCount' => 0, 'version' => 1, 'canManage' => true],
            array_intersect_key($this->json(), array_flip(['name', 'description', 'permissions', 'memberCount', 'version', 'canManage'])));

        $this->send('PUT', '/api/v1/admin/roles/'.$id, ['name' => 'Zmiana dzienna', 'description' => '', 'permissions' => [P::ORDERS_CANCEL, P::ORDERS_VIEW], 'expectedVersion' => 1]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([P::ORDERS_VIEW, P::ORDERS_CANCEL], $this->json()['permissions'], 'In the order of the catalog.');
        self::assertSame(2, $this->json()['version']);

        $this->send('DELETE', '/api/v1/admin/roles/'.$id.'?expectedVersion=2');
        self::assertResponseStatusCodeSame(204);
        $this->send('GET', '/api/v1/admin/roles/'.$id);
        self::assertResponseStatusCodeSame(404);

        $this->send('GET', '/api/v1/admin/roles/'.$id.'/history');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['role_deleted', 'role_changed', 'role_created'], array_column($this->rows('items'), 'action'));
        self::assertSame(TestTokenFactory::STAFF_ID, $this->rows('items')[0]['actorId']);
        self::assertSame(['name' => 'Zmiana nocna', 'description' => 'Opis', 'permissions' => [P::ORDERS_VIEW]], $this->rows('items')[1]['before']);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function invalidSets(): iterable
    {
        yield 'a permission without the one it needs' => [[P::ORDERS_CANCEL], 'Podgląd zamówień'];
        yield 'an unknown key' => [[P::ORDERS_VIEW, 'orders.delete'], 'nieznane uprawnienie'];
    }

    /**
     * @param list<string> $permissions
     */
    #[DataProvider('invalidSets')]
    public function testARoleAndDirectPermissionsMustBeAClosedSetOfTheCatalog(array $permissions, string $named): void
    {
        $this->send('POST', '/api/v1/admin/roles', ['name' => 'Rola', 'description' => '', 'permissions' => $permissions]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('permissions', $this->rows('violations')[0]['propertyPath']);
        self::assertStringContainsString($named, self::text($this->rows('violations')[0]['title']));

        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA.'/access', ['roleIds' => [], 'permissions' => $permissions, 'expectedVersion' => 0]);
        self::assertResponseStatusCodeSame(422);
        $this->send('GET', '/api/v1/admin/roles');
        self::assertSame([], $this->json()['items'], 'Nothing was created.');
    }

    public function testARoleThatDoesNotExistIsAViolationOfTheRolesField(): void
    {
        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA.'/access', ['roleIds' => ['0193b5a0-0000-7000-8000-0000000000ff'], 'permissions' => [], 'expectedVersion' => 0]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('roleIds', $this->rows('violations')[0]['propertyPath']);
    }

    public function testTheNameIsUniqueWithoutRegardToCaseAndAStaleVersionIsAConflict(): void
    {
        $id = $this->createRole('Zmiana nocna', [P::ORDERS_VIEW]);

        $this->send('POST', '/api/v1/admin/roles', ['name' => 'ZMIANA NOCNA', 'description' => '', 'permissions' => []]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('tag:piotrp321.github.io,2026:shop/problems/role-name-taken', $this->json()['type']);

        $this->send('PUT', '/api/v1/admin/roles/'.$id, ['name' => 'Inna', 'description' => '', 'permissions' => [], 'expectedVersion' => 0]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('about:blank', $this->json()['type']);
        $this->send('DELETE', '/api/v1/admin/roles/'.$id.'?expectedVersion=0');
        self::assertResponseStatusCodeSame(409);

        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA.'/access', ['roleIds' => [$id], 'permissions' => [], 'expectedVersion' => 0]);
        self::assertResponseStatusCodeSame(200);
        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA.'/access', ['roleIds' => [], 'permissions' => [], 'expectedVersion' => 0]);
        self::assertResponseStatusCodeSame(409, 'The access moved to version 1.');
    }

    /**
     * The effective permissions are the sum of the roles and the direct permissions, each with its sources; a change
     * applies from the next request of the member (the permissions are read on every request).
     */
    public function testTheEffectivePermissionsAreTheSumAndARemovalAppliesFromTheNextRequest(): void
    {
        $night = $this->createRole('Zmiana nocna', [P::ORDERS_VIEW, P::ORDERS_CANCEL]);
        $reports = $this->createRole('Raporty', [P::REPORTS_SALES_VIEW, P::ORDERS_VIEW]);
        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA.'/access', ['roleIds' => [$night, $reports], 'permissions' => [P::CUSTOMERS_VIEW], 'expectedVersion' => 0]);
        self::assertResponseStatusCodeSame(200);

        $sources = array_map(self::list(...), array_column($this->rows('effective'), 'sources', 'key'));
        self::assertSame([P::ORDERS_VIEW, P::ORDERS_CANCEL, P::CUSTOMERS_VIEW, P::REPORTS_SALES_VIEW], array_keys($sources));
        self::assertEqualsCanonicalizing(['Zmiana nocna', 'Raporty'], array_column($sources[P::ORDERS_VIEW], 'roleName'));
        self::assertSame([['type' => 'direct', 'roleId' => null, 'roleName' => null]], $sources[P::CUSTOMERS_VIEW]);
        $anna = TestTokenFactory::staff([], ['sub' => self::ANNA, 'preferred_username' => 'anna']);
        self::assertSame([P::ORDERS_VIEW, P::ORDERS_CANCEL, P::CUSTOMERS_VIEW, P::REPORTS_SALES_VIEW], $this->me($anna)['permissions']);

        $this->send('DELETE', '/api/v1/admin/roles/'.$night.'/members/'.self::ANNA);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->json()['memberCount']);
        self::assertSame([P::ORDERS_VIEW, P::CUSTOMERS_VIEW, P::REPORTS_SALES_VIEW], $this->me($anna)['permissions']);

        // The deletion of a role takes its permissions from every member at once.
        $this->send('GET', '/api/v1/admin/roles/'.$reports);
        $this->send('DELETE', '/api/v1/admin/roles/'.$reports.'?expectedVersion='.self::text($this->json()['version']));
        self::assertResponseStatusCodeSame(204);
        self::assertSame([P::CUSTOMERS_VIEW], $this->me($anna)['permissions']);
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/history');
        self::assertSame(['member_removed', 'member_removed', 'access_changed'], array_column($this->rows('items'), 'action'));
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(\Doctrine\DBAL\Connection::class, $connection);
        self::assertSame(
            ['anna', 'anna'],
            $connection->fetchFirstColumn("SELECT resource_label FROM backoffice_audit_entry WHERE action = 'member_removed' AND resource_id = ?", [self::ANNA]),
            'the deletion of the role names its members as the removal of one does',
        );
    }

    public function testWithoutPermissionsAMemberReachesNothingButMe(): void
    {
        $nobody = self::staffWithPermissions([]);

        foreach (['/api/v1/admin/roles', '/api/v1/admin/permissions', '/api/v1/admin/staff/'.self::ANNA.'/access'] as $path) {
            $this->send('GET', $path, token: $nobody);
            self::assertResponseStatusCodeSame(403, $path);
        }
        self::assertSame([], $this->me($nobody)['permissions']);
    }

    public function testStaffViewReadsButOnlyStaffRolesManageChanges(): void
    {
        $id = $this->createRole('Zmiana nocna', [P::ORDERS_VIEW]);
        $viewer = self::staffWithPermissions([P::STAFF_VIEW, P::ORDERS_VIEW]);

        foreach (['/api/v1/admin/permissions', '/api/v1/admin/roles', '/api/v1/admin/roles/'.$id, '/api/v1/admin/roles/'.$id.'/members', '/api/v1/admin/roles/'.$id.'/history', '/api/v1/admin/staff/'.self::ANNA.'/access', '/api/v1/admin/staff/'.self::ANNA.'/history'] as $path) {
            $this->send('GET', $path, token: $viewer);
            self::assertResponseStatusCodeSame(200, $path);
        }
        $this->send('GET', '/api/v1/admin/roles', token: $viewer);
        self::assertFalse($this->rows('items')[0]['canManage']);

        foreach ([
            ['POST', '/api/v1/admin/roles', ['name' => 'X', 'description' => '', 'permissions' => []]],
            ['PUT', '/api/v1/admin/roles/'.$id, ['name' => 'X', 'description' => '', 'permissions' => [], 'expectedVersion' => 1]],
            ['DELETE', '/api/v1/admin/roles/'.$id.'?expectedVersion=1', null],
            ['POST', '/api/v1/admin/roles/'.$id.'/members', ['staffId' => self::ANNA]],
            ['DELETE', '/api/v1/admin/roles/'.$id.'/members/'.self::ANNA, null],
            ['PUT', '/api/v1/admin/staff/'.self::ANNA.'/access', ['roleIds' => [], 'permissions' => [], 'expectedVersion' => 0]],
        ] as [$method, $path, $body]) {
            $this->send($method, $path, $body, $viewer);
            self::assertResponseStatusCodeSame(403, $method.' '.$path);
        }
    }

    /**
     * A manager never gives a permission they lack, directly or through a role, and never changes an account or a role
     * wider than themselves (docs/features/staff-rbac/spec.md, "Reguła przewagi").
     */
    public function testAManagerCannotGiveOrReachBeyondTheirOwnPermissions(): void
    {
        $manager = self::staffWithPermissions(self::MANAGER_PERMISSIONS, ['sub' => self::MANAGER, 'preferred_username' => 'kierownik']);
        $wide = $this->createRole('Szeroka', [P::ORDERS_VIEW, P::ORDERS_CANCEL, P::CUSTOMERS_VIEW]);
        $narrow = $this->createRole('Wąska', [P::ORDERS_VIEW]);

        // A role with a permission the manager lacks: neither created, nor widened, nor given, nor taken away.
        $this->send('POST', '/api/v1/admin/roles', ['name' => 'Eskalacja', 'description' => '', 'permissions' => [P::CUSTOMERS_VIEW]], $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('PUT', '/api/v1/admin/roles/'.$narrow, ['name' => 'Wąska', 'description' => '', 'permissions' => [P::ORDERS_VIEW, P::CUSTOMERS_VIEW], 'expectedVersion' => 1], $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', '/api/v1/admin/roles/'.$wide.'/members', ['staffId' => self::ANNA], $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('PUT', '/api/v1/admin/roles/'.$wide, ['name' => 'Szeroka', 'description' => '', 'permissions' => [P::ORDERS_VIEW], 'expectedVersion' => 1], $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA.'/access', ['roleIds' => [], 'permissions' => [P::CUSTOMERS_VIEW], 'expectedVersion' => 0], $manager);
        self::assertResponseStatusCodeSame(403);

        // An account wider than the manager is out of reach, even for what the manager holds.
        $this->send('PUT', '/api/v1/admin/staff/'.self::OLGA.'/access', ['roleIds' => [$wide], 'permissions' => [], 'expectedVersion' => 0]);
        self::assertResponseStatusCodeSame(200);
        $this->send('POST', '/api/v1/admin/roles/'.$narrow.'/members', ['staffId' => self::OLGA], $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/v1/admin/staff/'.self::OLGA.'/access', token: $manager);
        self::assertFalse($this->json()['canManage']);

        // Within their own permissions the manager may.
        $this->send('POST', '/api/v1/admin/roles/'.$narrow.'/members', ['staffId' => self::ANNA], $manager);
        self::assertResponseStatusCodeSame(200);
        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA.'/access', ['roleIds' => [$narrow], 'permissions' => [P::ORDERS_VIEW, P::ORDERS_CANCEL], 'expectedVersion' => 1], $manager);
        self::assertResponseStatusCodeSame(200);
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/history');
        self::assertSame(self::MANAGER, $this->rows('items')[0]['actorId']);
        self::assertSame(['roles' => [['id' => $narrow, 'name' => 'Wąska']], 'permissions' => [P::ORDERS_VIEW, P::ORDERS_CANCEL]], $this->rows('items')[0]['after']);
    }

    /**
     * A change or a deletion of a role changes the access of its members, so a manager reaches a role only when every
     * member is within the manager's permissions: what they may not do to the account (take the role away) they may
     * not do through the role either (docs/features/staff-rbac/spec.md, "Reguła przewagi").
     */
    public function testAManagerCannotChangeOrDeleteARoleOfAMemberWiderThanThemselves(): void
    {
        $manager = self::staffWithPermissions(self::MANAGER_PERMISSIONS, ['sub' => self::MANAGER, 'preferred_username' => 'kierownik']);
        $wide = $this->createRole('Szeroka', [P::ORDERS_VIEW, P::ORDERS_CANCEL, P::CUSTOMERS_VIEW]);
        $narrow = $this->createRole('Wąska', [P::ORDERS_VIEW, P::ORDERS_CANCEL]);
        $this->send('PUT', '/api/v1/admin/staff/'.self::OLGA.'/access', ['roleIds' => [$wide, $narrow], 'permissions' => [], 'expectedVersion' => 0]);
        self::assertResponseStatusCodeSame(200);
        $this->send('POST', '/api/v1/admin/roles/'.$narrow.'/members', ['staffId' => self::ANNA]);
        self::assertResponseStatusCodeSame(200);

        // The role is within the manager, its member Olga is not: narrowed, renamed or deleted, it stays.
        $this->send('DELETE', '/api/v1/admin/roles/'.$narrow.'/members/'.self::OLGA, token: $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('PUT', '/api/v1/admin/roles/'.$narrow, ['name' => 'Wąska', 'description' => '', 'permissions' => [P::ORDERS_VIEW], 'expectedVersion' => 1], $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('PUT', '/api/v1/admin/roles/'.$narrow, ['name' => 'Inna', 'description' => '', 'permissions' => [P::ORDERS_VIEW, P::ORDERS_CANCEL], 'expectedVersion' => 1], $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('DELETE', '/api/v1/admin/roles/'.$narrow.'?expectedVersion=1', token: $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/v1/admin/roles/'.$narrow, token: $manager);
        self::assertFalse($this->json()['canManage']);
        self::assertSame(['name' => 'Wąska', 'permissions' => [P::ORDERS_VIEW, P::ORDERS_CANCEL], 'memberCount' => 2, 'version' => 1], array_intersect_key($this->json(), array_flip(['name', 'permissions', 'memberCount', 'version'])));
        $this->send('GET', '/api/v1/admin/roles', token: $manager);
        self::assertSame(['Szeroka' => false, 'Wąska' => false], array_column($this->rows('items'), 'canManage', 'name'));
        $this->send('GET', '/api/v1/admin/staff/'.self::OLGA.'/access');
        self::assertSame([P::ORDERS_VIEW, P::ORDERS_CANCEL, P::CUSTOMERS_VIEW], array_column($this->rows('effective'), 'key'), 'the access of the wider member did not change');

        // Without the wider member the manager may, also as a member of the role: their own access only narrows then.
        $this->send('DELETE', '/api/v1/admin/roles/'.$wide.'/members/'.self::OLGA);
        self::assertResponseStatusCodeSame(200);
        $this->send('POST', '/api/v1/admin/roles/'.$narrow.'/members', ['staffId' => self::MANAGER]);
        self::assertResponseStatusCodeSame(200);
        $this->send('GET', '/api/v1/admin/roles/'.$narrow, token: $manager);
        self::assertTrue($this->json()['canManage']);
        $this->send('PUT', '/api/v1/admin/roles/'.$narrow, ['name' => 'Wąska', 'description' => '', 'permissions' => [P::ORDERS_VIEW], 'expectedVersion' => 1], $manager);
        self::assertResponseStatusCodeSame(200);
        $this->send('DELETE', '/api/v1/admin/roles/'.$narrow.'?expectedVersion=2', token: $manager);
        self::assertResponseStatusCodeSame(204);
    }

    /**
     * The rule counts what the actor holds under the lock, not what their request read before it: a manager whose
     * permissions were narrowed meanwhile cannot give what they no longer hold (docs/features/staff-rbac/spec.md,
     * "Współbieżność").
     */
    public function testTheDominanceCountsThePermissionsOfTheActorUnderTheLock(): void
    {
        self::staffWithPermissions(self::MANAGER_PERMISSIONS, ['sub' => self::MANAGER, 'preferred_username' => 'kierownik']);
        $readBeforeTheNarrowing = new AccessActor(self::MANAGER, 'kierownik', false, [...self::MANAGER_PERMISSIONS, P::CUSTOMERS_VIEW]);
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        try {
            $bus->dispatch(new ChangeStaffAccess(self::ANNA, $readBeforeTheNarrowing, 0, [], [P::CUSTOMERS_VIEW]));
            self::fail('The stale permissions of the request must not count.');
        } catch (AccessChangeForbidden) {
        }
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/access');
        self::assertSame([], $this->json()['permissions']);
    }

    /**
     * Nobody changes their own access (no self-escalation, no lock-out by mistake), and nobody, a superadministrator
     * included, gives a superadministrator roles or permissions: that account is managed outside the panel (D4).
     */
    public function testNobodyChangesTheirOwnAccessOrASuperadministrator(): void
    {
        $manager = self::staffWithPermissions(self::MANAGER_PERMISSIONS, ['sub' => self::MANAGER, 'preferred_username' => 'kierownik']);
        $narrow = $this->createRole('Wąska', [P::ORDERS_VIEW]);

        $this->send('PUT', '/api/v1/admin/staff/'.self::MANAGER.'/access', ['roleIds' => [], 'permissions' => [P::STAFF_VIEW], 'expectedVersion' => 1], $manager);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', '/api/v1/admin/roles/'.$narrow.'/members', ['staffId' => self::MANAGER], $manager);
        self::assertResponseStatusCodeSame(403);

        foreach ([TestTokenFactory::STAFF_ID, self::SECOND_ADMIN] as $superAdmin) {
            $this->send('PUT', '/api/v1/admin/staff/'.$superAdmin.'/access', ['roleIds' => [$narrow], 'permissions' => [], 'expectedVersion' => 0]);
            self::assertResponseStatusCodeSame(403, $superAdmin);
            $this->send('POST', '/api/v1/admin/roles/'.$narrow.'/members', ['staffId' => $superAdmin]);
            self::assertResponseStatusCodeSame(403, $superAdmin);
        }
        $this->send('GET', '/api/v1/admin/staff/'.self::SECOND_ADMIN.'/access');
        self::assertTrue($this->json()['superAdmin']);
        self::assertFalse($this->json()['canManage']);
        self::assertSame(P::all(), array_column($this->rows('effective'), 'key'));
    }

    public function testTheMembersOfARoleArePagedAndSearchedAndAnUnknownAccountIsNotFound(): void
    {
        $id = $this->createRole('Zmiana nocna', [P::ORDERS_VIEW]);
        foreach ([self::ANNA, self::OLGA] as $staffId) {
            $this->send('POST', '/api/v1/admin/roles/'.$id.'/members', ['staffId' => $staffId]);
            self::assertResponseStatusCodeSame(200);
        }
        $this->send('POST', '/api/v1/admin/roles/'.$id.'/members', ['staffId' => self::ANNA]);
        self::assertResponseStatusCodeSame(200, 'A repeated addition changes nothing.');
        $this->send('POST', '/api/v1/admin/roles/'.$id.'/members', ['staffId' => 'b3a51c6e-0000-4000-8000-000000000000']);
        self::assertResponseStatusCodeSame(404);

        $this->send('GET', '/api/v1/admin/roles/'.$id.'/members?perPage=1&page=2');
        self::assertSame(['total' => 2, 'page' => 2, 'perPage' => 1], array_diff_key($this->json(), ['items' => true]));
        self::assertSame(['olga'], array_column($this->rows('items'), 'username'));
        $this->send('GET', '/api/v1/admin/roles/'.$id.'/members?q=ANN');
        self::assertSame(['anna'], array_column($this->rows('items'), 'username'));
        $this->send('GET', '/api/v1/admin/roles/'.$id);
        self::assertSame(2, $this->json()['memberCount']);
        // A membership is a change of the access of the staff member, in their history.
        $this->send('GET', '/api/v1/admin/staff/'.self::OLGA.'/history');
        self::assertSame(['member_added'], array_column($this->rows('items'), 'action'));
        self::assertNull($this->rows('items')[0]['before']);
        self::assertSame(['role' => ['id' => $id, 'name' => 'Zmiana nocna']], $this->rows('items')[0]['after']);
    }

    public function testAMemberWhoseAccountIsGoneFromKeycloakIsNeitherCountedNorListed(): void
    {
        $id = $this->createRole('Zmiana nocna', [P::ORDERS_VIEW]);
        foreach ([self::ANNA, self::OLGA] as $staffId) {
            $this->send('POST', '/api/v1/admin/roles/'.$id.'/members', ['staffId' => $staffId]);
            self::assertResponseStatusCodeSame(200);
        }
        $directory = self::getContainer()->get(InMemoryStaffDirectory::class);
        self::assertInstanceOf(InMemoryStaffDirectory::class, $directory);
        $directory->remove(self::OLGA);

        $this->send('GET', '/api/v1/admin/roles/'.$id.'/members');
        self::assertSame(['anna'], array_column($this->rows('items'), 'username'));
        self::assertSame(1, $this->json()['total']);
        $this->send('GET', '/api/v1/admin/roles/'.$id);
        self::assertSame(1, $this->json()['memberCount'], 'the role counts the people its list shows');
        $this->send('GET', '/api/v1/admin/roles');
        self::assertSame([1], array_column(array_filter($this->rows('items'), static fn (array $role): bool => $role['id'] === $id), 'memberCount'));
    }

    public function testTheHistoryIsPagedWithACursor(): void
    {
        $id = $this->createRole('Zmiana', [P::ORDERS_VIEW]);
        for ($version = 1; $version <= 21; ++$version) {
            $this->send('PUT', '/api/v1/admin/roles/'.$id, ['name' => 'Zmiana '.$version, 'description' => '', 'permissions' => [P::ORDERS_VIEW], 'expectedVersion' => $version]);
            self::assertResponseStatusCodeSame(200);
        }

        $this->send('GET', '/api/v1/admin/roles/'.$id.'/history');
        self::assertCount(20, $this->rows('items'));
        $cursor = self::text($this->json()['nextCursor']);
        self::assertSame($this->rows('items')[19]['id'], $cursor);
        $this->send('GET', '/api/v1/admin/roles/'.$id.'/history?before='.$cursor);
        self::assertSame(['role_changed', 'role_created'], array_column($this->rows('items'), 'action'));
        self::assertNull($this->json()['nextCursor']);
    }

    /**
     * @param list<string> $permissions
     */
    private function createRole(string $name, array $permissions): string
    {
        $this->send('POST', '/api/v1/admin/roles', ['name' => $name, 'description' => 'Opis', 'permissions' => $permissions]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->json()['id'];
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function me(string $token): array
    {
        $this->send('GET', '/api/v1/admin/me', token: $token);
        self::assertResponseStatusCodeSame(200);

        return $this->json();
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null): void
    {
        $this->client->request(
            $method,
            $path,
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.($token ?? TestTokenFactory::staff(['admin'])), 'CONTENT_TYPE' => 'application/json'],
            content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $key): array
    {
        return self::list($this->json()[$key] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        self::assertIsList($value);
        foreach ($value as $row) {
            self::assertIsArray($row);
        }

        /** @var list<array<string, mixed>> $value */
        return $value;
    }

    private static function text(mixed $value): string
    {
        self::assertTrue(\is_string($value) || \is_int($value));

        return (string) $value;
    }

    private static function account(string $id, string $username, bool $superAdmin = false): StaffAccount
    {
        return new StaffAccount($id, $username, null, null, null, true, $superAdmin, false, false, false);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Backoffice\Application\Staff\CreateStaffAccount;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffEmailTaken;
use App\Backoffice\Application\Staff\StaffInvitationImpossible;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use App\Backoffice\Application\Staff\StaffUsernameTaken;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use App\Tests\Support\RecordingLogProcessor;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The life cycle of the staff accounts (docs/features/staff-admin/spec.md) on the in-memory Keycloak: the creation with
 * its invitation and its idempotency, the change, the (de)activation and the invitation sent again; who may do each
 * (staff.accounts.manage and the dominance), what each asks of Keycloak and in which order, the history and the log.
 */
final class StaffAccountEndpointsTest extends WebTestCase
{
    use GrantsStaffAccess;

    private const string ANNA = '6f1d0b8e-2c4a-4e57-9a43-0d6f5e1c2b3a';
    private const string MANAGER = '3c1e5a7b-9d2f-4b80-a6c4-1e3f5a7b9d20';
    private const string SECOND_ADMIN = '5d2e8f13-7a6b-4c90-b1d4-3e8f2a6c9b05';
    private const string KEY = '8d0c6f1e-2b7a-4c95-9e34-a1f0b5d7c2e8';

    private KernelBrowser $client;
    private InMemoryStaffDirectory $directory;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // One kernel for the whole test, so the log records of every request stay.
        $this->client->disableReboot();
        $directory = self::getContainer()->get(InMemoryStaffDirectory::class);
        self::assertInstanceOf(InMemoryStaffDirectory::class, $directory);
        $directory->reset();
        $this->directory = $directory;
        $this->logs()->clear();

        $directory->add(self::account(TestTokenFactory::STAFF_ID, 'admin', superAdmin: true));
        $directory->add(self::account(self::SECOND_ADMIN, 'drugi.admin', superAdmin: true));
        $directory->add(self::account(self::ANNA, 'anna.nowak', 'Anna', 'Nowak', 'anna@example.com'));
        $directory->add(self::account(self::MANAGER, 'kierownik', 'Kamil', 'Kierownik', 'kierownik@example.com'));
        self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE], ['sub' => self::ANNA]);
    }

    public function testTheAdministratorCreatesAnAccountWithItsAccessAndItGetsAnInvitationLast(): void
    {
        $this->create(self::body(roleIds: [DefaultStaffRoles::CUSTOMER_SERVICE], permissions: [P::REPORTS_SALES_VIEW]));

        self::assertResponseStatusCodeSame(201);
        $account = $this->json();
        $id = self::text($account['id']);
        self::assertSame('/api/v1/admin/staff/'.$id, $this->client->getResponse()->headers->get('Location'));
        self::assertSame(
            ['username' => 'jan.nowak', 'firstName' => 'Jan', 'lastName' => 'Żółkiewski', 'email' => 'jan.nowak@example.com', 'enabled' => true, 'superAdmin' => false, 'avatar' => null, 'roles' => [['id' => DefaultStaffRoles::CUSTOMER_SERVICE, 'name' => 'Obsługa klienta']], 'canManageAccount' => true],
            array_intersect_key($account, array_flip(['username', 'firstName', 'lastName', 'email', 'enabled', 'superAdmin', 'avatar', 'roles', 'canManageAccount'])),
        );
        self::assertSame(['idByUsername', 'idByEmail', 'find', 'create '.$id, 'sendInvitation '.$id, 'find'], $this->directory->calls);

        $this->send('GET', '/api/v1/admin/staff/'.$id.'/access');
        self::assertSame([[DefaultStaffRoles::CUSTOMER_SERVICE], [P::REPORTS_SALES_VIEW]], [array_column($this->rows('roles'), 'id'), $this->json()['permissions']]);
        $this->send('GET', '/api/v1/admin/staff/'.$id.'/history');
        $history = $this->rows('items');
        self::assertSame(['account_created'], array_column($history, 'action'));
        self::assertSame(['roles' => [['id' => DefaultStaffRoles::CUSTOMER_SERVICE, 'name' => 'Obsługa klienta']], 'permissions' => [P::REPORTS_SALES_VIEW]], $history[0]['after'] ?? null);
        self::assertStringNotContainsString('jan', (string) json_encode($history), 'The history keeps no name, username nor address (D1).');
        self::assertSame([['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'create_account', 'target' => $id, 'result' => 'done']], $this->operations());
    }

    /**
     * A retry with the same key and body of a completed creation answers 200 and repeats no step; the key with another
     * body is a 409 that shows nothing of the account.
     */
    public function testARetryWithTheSameKeyGivesTheSameAccountAndTheKeyWithAnotherBodyIsAConflict(): void
    {
        $this->create(self::body());
        self::assertResponseStatusCodeSame(201);
        $id = $this->json()['id'];
        $this->directory->calls = [];

        $this->create(self::body(username: 'JAN.NOWAK', email: 'Jan.Nowak@Example.com'));
        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, $this->json()['id']);
        self::assertSame(['find'], $this->directory->calls, 'No step again: only the answer reads the account.');

        $this->create(self::body(firstName: 'Janusz'));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('about:blank', $this->json()['type']);
        self::assertStringNotContainsString('jan', (string) $this->client->getResponse()->getContent());

        $this->create(self::body(roleIds: [DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(409, 'The same account with other access is another body.');

        // Another staff member with the same key makes another account: the key is the actor's.
        $this->create(self::body(), self::staffWithPermissions([P::STAFF_VIEW, P::STAFF_ACCOUNTS_MANAGE], ['sub' => self::MANAGER]));
        self::assertResponseStatusCodeSame(409);
        self::assertSame(StaffUsernameTaken::TYPE, $this->json()['type']);
    }

    /**
     * The creation never takes an existing account over (A4): its username or e-mail address in any case is a 409 that
     * changes nothing.
     */
    public function testAnExistingUsernameOrEmailIsAConflictAndTheAccountStaysAsItWas(): void
    {
        foreach ([[self::body(username: 'Anna.Nowak'), StaffUsernameTaken::TYPE], [self::body(email: 'ANNA@example.com'), StaffEmailTaken::TYPE]] as $i => [$body, $type]) {
            $this->create($body, key: 'klucz-'.$i);
            self::assertResponseStatusCodeSame(409);
            self::assertSame($type, $this->json()['type']);
        }

        self::assertNotContains('create', array_map(static fn (string $call): string => explode(' ', $call)[0], $this->directory->calls));
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA);
        self::assertSame(['anna.nowak', 'Anna', 'Nowak', 'anna@example.com'], [$this->json()['username'], $this->json()['firstName'], $this->json()['lastName'], $this->json()['email']]);
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/access');
        self::assertSame([DefaultStaffRoles::CUSTOMER_SERVICE], array_column($this->rows('roles'), 'id'));
    }

    /**
     * Fail closed (A5): when the transaction after the account of Keycloak fails, the account has no access and no
     * invitation went out; a retry with the same key finishes it, and the key keeps its request.
     */
    public function testAFailureAfterTheAccountLeavesItWithoutAccessAndTheRetryFinishesIt(): void
    {
        $this->directory->failOn('sendInvitation');

        $this->create(self::body(roleIds: [DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(503);
        $id = $this->idByUsername('jan.nowak');
        $this->send('GET', '/api/v1/admin/staff/'.$id.'/access');
        self::assertSame([[], []], [$this->rows('roles'), $this->json()['permissions']]);
        $this->send('GET', '/api/v1/admin/staff/'.$id.'/history');
        self::assertSame([], $this->rows('items'));

        $this->directory->failOn(null);
        $this->create(self::body(roleIds: [DefaultStaffRoles::CUSTOMER_SERVICE, DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(409, 'The key with other access after a partial failure.');
        self::assertSame('about:blank', $this->json()['type']);

        $this->create(self::body(roleIds: [DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200, 'The retry completes the creation of the account the first request created.');
        self::assertSame($id, $this->json()['id']);
        $this->send('GET', '/api/v1/admin/staff/'.$id.'/access');
        self::assertSame([DefaultStaffRoles::CUSTOMER_SERVICE], array_column($this->rows('roles'), 'id'));
        self::assertSame(1, \count(array_filter($this->directory->calls, static fn (string $call): bool => str_starts_with($call, 'create '))));
    }

    /**
     * Until its creation is completed, the account is changed only by it: it has no access yet, so anyone with the
     * permission would dominate it, change its address, invite it or give it roles.
     */
    public function testAnUnfinishedAccountIsOutOfReachOfOtherStaffUntilItsCreationCompletes(): void
    {
        $this->directory->failOn('sendInvitation');
        $this->create(self::body());
        self::assertResponseStatusCodeSame(503);
        $id = $this->idByUsername('jan.nowak');
        $this->directory->failOn(null);
        $this->directory->calls = [];

        $other = self::staffWithPermissions(P::all(), ['sub' => self::MANAGER]);
        foreach ([
            ['PUT', '/api/v1/admin/staff/'.$id, ['firstName' => 'Jan', 'lastName' => 'Nowak', 'email' => 'inny@example.com']],
            ['POST', '/api/v1/admin/staff/'.$id.'/deactivate', null],
            ['POST', '/api/v1/admin/staff/'.$id.'/activate', null],
            ['POST', '/api/v1/admin/staff/'.$id.'/invitation', null],
            ['POST', '/api/v1/admin/staff/'.$id.'/totp-reset', null],
            ['PUT', '/api/v1/admin/staff/'.$id.'/totp-exemption', null],
            ['DELETE', '/api/v1/admin/staff/'.$id.'/totp-exemption', null],
            ['PUT', '/api/v1/admin/staff/'.$id.'/access', ['roleIds' => [DefaultStaffRoles::CUSTOMER_SERVICE], 'permissions' => [], 'expectedVersion' => 0]],
            ['POST', '/api/v1/admin/roles/'.DefaultStaffRoles::CUSTOMER_SERVICE.'/members', ['staffId' => $id]],
        ] as [$method, $path, $body]) {
            $this->send($method, $path, $body, $other);
            self::assertResponseStatusCodeSame(404, $method.' '.$path);
        }
        self::assertSame([], array_values(array_filter($this->directory->calls, static fn (string $call): bool => !str_starts_with($call, 'find'))), 'Nothing changed in Keycloak.');
        $this->send('GET', '/api/v1/admin/staff/'.$id.'/access');
        self::assertSame([[], [], 0], [$this->rows('roles'), $this->json()['permissions'], $this->json()['version']]);

        $this->create(self::body());
        self::assertResponseStatusCodeSame(200);
        $this->send('PUT', '/api/v1/admin/staff/'.$id.'/access', ['roleIds' => [DefaultStaffRoles::CUSTOMER_SERVICE], 'permissions' => [], 'expectedVersion' => 1], $other);
        self::assertResponseStatusCodeSame(200, 'A completed account is like any other.');
    }

    /**
     * The same request sent twice at once: the other one started the key and created the account between this one's
     * reading of the marker and its look-up of the username. The username held by the account of this key is no
     * conflict.
     */
    public function testTheUsernameHeldByTheAccountOfTheKeyIsNoConflict(): void
    {
        $id = new CreateStaffAccount(new AccessActor(TestTokenFactory::STAFF_ID, 'admin', true, []), self::KEY, 'jan.nowak', 'Jan', 'Żółkiewski', 'jan.nowak@example.com', [], [])->id;
        $this->directory->add(self::account($id, 'jan.nowak', 'Jan', 'Żółkiewski', 'jan.nowak@example.com'));

        $this->create(self::body());

        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, $this->json()['id']);
        self::assertSame(['idByUsername', 'idByEmail', 'find', 'sendInvitation '.$id, 'find'], $this->directory->calls);
    }

    /**
     * The panel offers no operation on an account whose creation is not completed: the flags of the list, the card and
     * the access are false, as the operations answer 404.
     */
    public function testTheFlagsOfAnUnfinishedAccountOfferNoOperation(): void
    {
        $this->directory->failOn('sendInvitation');
        $this->create(self::body());
        self::assertResponseStatusCodeSame(503);
        $id = $this->idByUsername('jan.nowak');
        $this->directory->failOn(null);
        $flags = ['canManageSecurity' => false, 'canManageAccess' => false, 'canManageAccount' => false];

        $this->send('GET', '/api/v1/admin/staff/'.$id);
        self::assertSame($flags, array_intersect_key($this->json(), $flags));
        $this->send('GET', '/api/v1/admin/staff?q=jan.nowak');
        self::assertSame([$flags], array_map(static fn (array $row): array => array_intersect_key($row, $flags), $this->rows('items')));
        $this->send('GET', '/api/v1/admin/staff/'.$id.'/access');
        self::assertFalse($this->json()['canManage']);

        $this->create(self::body());
        $this->send('GET', '/api/v1/admin/staff/'.$id);
        self::assertSame(['canManageSecurity' => true, 'canManageAccess' => true, 'canManageAccount' => true], array_intersect_key($this->json(), $flags), 'Completed.');
        $this->send('GET', '/api/v1/admin/staff/'.$id.'/access');
        self::assertTrue($this->json()['canManage']);
    }

    /**
     * The retry of an unfinished creation checks the rules of giving access again, under the lock: a creator who lost
     * staff.roles.manage meanwhile gives nothing.
     */
    public function testTheRetryOfAnUnfinishedCreationChecksTheCreatorAgain(): void
    {
        $manager = self::staffWithPermissions([P::STAFF_VIEW, P::STAFF_ACCOUNTS_MANAGE, P::STAFF_ROLES_MANAGE, P::ORDERS_VIEW], ['sub' => self::MANAGER]);
        $this->directory->failOn('sendInvitation');
        $this->create(self::body(permissions: [P::ORDERS_VIEW]), $manager);
        self::assertResponseStatusCodeSame(503);
        $id = $this->idByUsername('jan.nowak');
        $this->directory->failOn(null);
        $this->directory->calls = [];

        $manager = self::staffWithPermissions([P::STAFF_VIEW, P::STAFF_ACCOUNTS_MANAGE, P::ORDERS_VIEW], ['sub' => self::MANAGER]);
        $this->create(self::body(permissions: [P::ORDERS_VIEW]), $manager);

        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/v1/admin/staff/'.$id.'/access');
        self::assertSame([[], []], [$this->rows('roles'), $this->json()['permissions']]);
        self::assertSame([], array_values(array_filter($this->directory->calls, static fn (string $call): bool => str_starts_with($call, 'sendInvitation '))));
    }

    /**
     * Keycloak disabled the account and the logout failed: the deactivation is in the history without a retry, and a
     * retry ends the sessions without a second entry.
     */
    public function testAFailedLogoutKeepsTheDeactivationInTheHistoryAndTheRetryEndsTheSessions(): void
    {
        $this->directory->failOn('endSessionsOf');
        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/deactivate');
        self::assertResponseStatusCodeSame(503);
        $this->directory->failOn(null);
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/history');
        self::assertSame(['account_deactivated'], array_column($this->rows('items'), 'action'), 'Kept without a retry.');

        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/deactivate');
        self::assertResponseStatusCodeSame(200);
        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/deactivate');
        self::assertResponseStatusCodeSame(200);

        self::assertSame(3, \count(array_filter($this->directory->calls, static fn (string $call): bool => 'endSessionsOf '.self::ANNA === $call)), 'The failed one and each retry.');
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/history');
        self::assertSame(['account_deactivated'], array_column($this->rows('items'), 'action'));
    }

    /**
     * Roles and direct permissions need staff.roles.manage too, and only the actor's own permissions are given.
     */
    public function testAManagerGivesAccessOnlyWithRolesManageAndWithinTheirOwnPermissions(): void
    {
        $accounts = self::staffWithPermissions([P::STAFF_VIEW, P::STAFF_ACCOUNTS_MANAGE, P::ORDERS_VIEW], ['sub' => self::MANAGER]);

        $this->create(self::body(permissions: [P::ORDERS_VIEW]), $accounts);
        self::assertResponseStatusCodeSame(403, 'Access given without staff.roles.manage.');
        $this->create(self::body(), $accounts);
        self::assertResponseStatusCodeSame(201, 'An account without access.');

        $roles = self::staffWithPermissions([P::STAFF_VIEW, P::STAFF_ACCOUNTS_MANAGE, P::STAFF_ROLES_MANAGE, P::ORDERS_VIEW], ['sub' => self::MANAGER]);
        $this->create(self::body(username: 'ola', email: 'ola@example.com', permissions: [P::CUSTOMERS_VIEW]), $roles, 'klucz-2');
        self::assertResponseStatusCodeSame(403, 'A permission the manager lacks.');
        $this->create(self::body(username: 'ola', email: 'ola@example.com', roleIds: [DefaultStaffRoles::CUSTOMER_SERVICE]), $roles, 'klucz-3');
        self::assertResponseStatusCodeSame(403, 'A role wider than the manager.');
        $this->create(self::body(username: 'ola', email: 'ola@example.com', permissions: [P::ORDERS_VIEW]), $roles, 'klucz-4');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['idByUsername', 'idByEmail', 'find', 'create', 'sendInvitation', 'find'], array_map(
            static fn (string $call): string => explode(' ', $call)[0],
            \array_slice($this->directory->calls, -6),
        ));
    }

    public function testTheNamesAndTheEmailChangeAndTheHistoryNamesOnlyTheFields(): void
    {
        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA, ['firstName' => ' Anna Maria ', 'lastName' => 'Nowak', 'email' => 'Anna.Maria@Example.com']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['anna.nowak', 'Anna Maria', 'Nowak', 'anna.maria@example.com'], [$this->json()['username'], $this->json()['firstName'], $this->json()['lastName'], $this->json()['email']]);

        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA, ['firstName' => 'Anna Maria', 'lastName' => 'Nowak', 'email' => null]);
        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->json()['email']);

        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA, ['firstName' => 'Anna Maria', 'lastName' => 'Nowak', 'email' => null]);
        self::assertResponseStatusCodeSame(200);

        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/history');
        $history = $this->rows('items');
        self::assertSame([['action' => 'account_updated', 'after' => ['fields' => ['email']]], ['action' => 'account_updated', 'after' => ['fields' => ['firstName', 'email']]]], array_map(
            static fn (array $row): array => ['action' => $row['action'] ?? null, 'after' => $row['after'] ?? null],
            $history,
        ), 'Newest first; a change of nothing is no entry.');
        self::assertSame(2, \count(array_filter($this->directory->calls, static fn (string $call): bool => str_starts_with($call, 'update '))));
    }

    public function testTheEmailOfAnotherAccountIsAConflict(): void
    {
        $this->send('PUT', '/api/v1/admin/staff/'.self::ANNA, ['firstName' => 'Anna', 'lastName' => 'Nowak', 'email' => 'KIEROWNIK@example.com']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(StaffEmailTaken::TYPE, $this->json()['type']);
        self::assertSame([], array_filter($this->directory->calls, static fn (string $call): bool => str_starts_with($call, 'update ')));
    }

    /**
     * The deactivation ends the sessions also when it is sent again (a retry after a failure of the logout), the
     * activation keeps the access; each change is one entry of the history.
     */
    public function testADeactivationEndsTheSessionsAndAnActivationKeepsTheAccess(): void
    {
        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/deactivate');
        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->json()['enabled']);
        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/deactivate');
        self::assertResponseStatusCodeSame(200);
        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/activate');
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->json()['enabled']);

        self::assertSame([
            'find', 'setEnabled '.self::ANNA.' false', 'find', 'endSessionsOf '.self::ANNA, 'find',
            'find', 'setEnabled '.self::ANNA.' false', 'find', 'endSessionsOf '.self::ANNA, 'find',
            'find', 'setEnabled '.self::ANNA.' true', 'find',
        ], $this->directory->calls);
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/history');
        self::assertSame(['account_activated', 'account_deactivated'], array_column($this->rows('items'), 'action'));
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/access');
        self::assertSame([DefaultStaffRoles::CUSTOMER_SERVICE], array_column($this->rows('roles'), 'id'));
        self::assertSame(['deactivate_account', 'end_sessions', 'deactivate_account', 'end_sessions', 'activate_account'], array_column($this->operations(), 'operation'));
    }

    public function testTheInvitationGoesToAnActiveAccountWithAnAddressOnly(): void
    {
        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/invitation');
        self::assertResponseStatusCodeSame(200);

        $this->directory->add(self::account(self::ANNA, 'anna.nowak', 'Anna', 'Nowak', null));
        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/invitation');
        self::assertResponseStatusCodeSame(409);
        self::assertSame([StaffInvitationImpossible::TYPE, 'Konto nie ma adresu e-mail. Najpierw go dodaj.'], [$this->json()['type'], $this->json()['detail']]);

        $this->directory->add(self::account(self::ANNA, 'anna.nowak', 'Anna', 'Nowak', 'anna@example.com', enabled: false));
        $this->send('POST', '/api/v1/admin/staff/'.self::ANNA.'/invitation');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('Zaproszenia nie można wysłać na nieaktywne konto. Najpierw je aktywuj.', $this->json()['detail']);

        self::assertSame(['sendInvitation '.self::ANNA], array_values(array_filter($this->directory->calls, static fn (string $call): bool => str_starts_with($call, 'sendInvitation'))));
        $this->send('GET', '/api/v1/admin/staff/'.self::ANNA.'/history');
        self::assertSame(['invitation_sent'], array_column($this->rows('items'), 'action'));
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>|null}>
     */
    public static function operationsOnAnAccount(): iterable
    {
        // Anna's address: taken for every account refused here, so the dominance has to come before the address check.
        yield 'update' => ['PUT', '', ['firstName' => 'Ktoś', 'lastName' => 'Inny', 'email' => 'anna@example.com']];
        yield 'deactivate' => ['POST', '/deactivate', null];
        yield 'activate' => ['POST', '/activate', null];
        yield 'invitation' => ['POST', '/invitation', null];
    }

    /**
     * Nobody changes their own account or a superadministrator's, also not a superadministrator, nor an account wider
     * than themselves (A2).
     *
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('operationsOnAnAccount')]
    public function testNoOperationOnTheOwnAWiderOrASuperadministratorsAccount(string $method, string $suffix, ?array $body): void
    {
        foreach ([TestTokenFactory::STAFF_ID, self::SECOND_ADMIN] as $target) {
            $this->send($method, '/api/v1/admin/staff/'.$target.$suffix, $body);
            self::assertResponseStatusCodeSame(403, $target);
        }
        $manager = self::staffWithPermissions([P::STAFF_VIEW, P::STAFF_ACCOUNTS_MANAGE, P::ORDERS_VIEW], ['sub' => self::MANAGER]);
        $this->send($method, '/api/v1/admin/staff/'.self::ANNA.$suffix, $body, $manager);
        self::assertResponseStatusCodeSame(403, 'Obsługa klienta has permissions the manager lacks.');
        $this->send($method, '/api/v1/admin/staff/'.self::MANAGER.$suffix, $body, $manager);
        self::assertResponseStatusCodeSame(403, 'The own account.');

        self::assertSame([], array_filter($this->directory->calls, static fn (string $call): bool => !str_starts_with($call, 'find')), 'A refused operation asks Keycloak nothing but the account.');
        self::assertSame(['failed', 'failed', 'failed', 'failed'], array_column($this->operations(), 'result'));

        self::staffWithPermissions([P::ORDERS_VIEW], ['sub' => self::ANNA]);
        $this->send($method, '/api/v1/admin/staff/'.self::ANNA.$suffix, $body, $manager);
        self::assertResponseStatusCodeSame(200, 'A narrower account.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routes(): iterable
    {
        yield 'create' => ['POST', '/api/v1/admin/staff'];
        yield 'update' => ['PUT', '/api/v1/admin/staff/'.self::ANNA];
        yield 'deactivate' => ['POST', '/api/v1/admin/staff/'.self::ANNA.'/deactivate'];
        yield 'activate' => ['POST', '/api/v1/admin/staff/'.self::ANNA.'/activate'];
        yield 'invitation' => ['POST', '/api/v1/admin/staff/'.self::ANNA.'/invitation'];
    }

    /**
     * Every other permission of the catalog does not open them; a token without any is AdminRouteAccessTest's.
     */
    #[DataProvider('routes')]
    public function testWithoutStaffAccountsManageACallIsForbiddenAndReachesNoKeycloak(string $method, string $path): void
    {
        $token = self::staffWithPermissions(self::everyPermissionBut(P::STAFF_ACCOUNTS_MANAGE), ['sub' => self::MANAGER]);

        $this->send($method, $path, 'PUT' === $method ? ['firstName' => 'A', 'lastName' => 'B', 'email' => null] : self::body(), $token, ['HTTP_IDEMPOTENCY_KEY' => self::KEY]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->directory->calls);
        self::assertSame([], $this->operations());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidBodies(): iterable
    {
        $bad = 'Login ma od 3 do 50 znaków: litery bez polskich znaków, cyfry, kropka, podkreślnik i myślnik, i zaczyna się literą albo cyfrą.';
        yield 'username too short' => [self::body(username: 'jn'), 'username', $bad];
        yield 'username with a Polish letter' => [self::body(username: 'żaneta'), 'username', $bad];
        yield 'username beginning with a dot' => [self::body(username: '.jan'), 'username', $bad];
        yield 'username not a string' => [self::body(username: 12345), 'username', $bad];
        yield 'username of a service account' => [self::body(username: 'Service-Account-x'), 'username', 'Login nie może zaczynać się od „service-account-”.'];
        yield 'first name of a non-breaking space' => [self::body(firstName: "\u{00A0}"), 'firstName', 'Imię jest wymagane.'];
        yield 'first name with a control character' => [self::body(firstName: "Ja\u{0000}n"), 'firstName', 'Imię zawiera niedozwolone znaki.'];
        yield 'first name with a forbidden character' => [self::body(firstName: 'Jan<b>'), 'firstName', 'Imię zawiera niedozwolone znaki.'];
        yield 'last name with a forbidden character' => [self::body(lastName: 'Nowak<b>'), 'lastName', 'Nazwisko zawiera niedozwolone znaki.'];
        yield 'last name too long' => [self::body(lastName: str_repeat('ł', 101)), 'lastName', 'Nazwisko może mieć najwyżej 100 znaków.'];
        yield 'email without a domain' => [self::body(email: 'jan@'), 'email', 'Podaj poprawny adres e-mail.'];
        yield 'email the mailer refuses' => [self::body(email: 'jan..nowak@example.com'), 'email', 'Podaj poprawny adres e-mail.'];
        yield 'email null' => [self::body(email: null), 'email', 'Adres e-mail jest wymagany.'];
        yield 'unknown permission' => [self::body(permissions: ['nie.ma']), 'permissions', 'Lista zawiera nieznane uprawnienie. Odśwież widok i spróbuj ponownie.'];
        yield 'role ids not a list' => [self::body(roleIds: 'abc'), 'roleIds', 'Role muszą być listą identyfikatorów.'];
        $missing = self::body();
        unset($missing['permissions']);
        yield 'permissions missing' => [$missing, 'permissions', 'To pole jest wymagane.'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsRefusedWithItsPolishViolationAndReachesNoKeycloak(array $body, string $field, string $message): void
    {
        $this->create($body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([['propertyPath' => $field, 'title' => $message]], $this->violations());
        self::assertSame([], $this->directory->calls);
    }

    public function testAnUnknownRoleIsRefusedBeforeKeycloak(): void
    {
        $this->create(self::body(roleIds: ['b3a51c6e-0000-4000-8000-000000000000']));

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->directory->calls);
    }

    public function testAMissingOrMalformedIdempotencyKeyIsABadRequest(): void
    {
        foreach ([[null, 'Nagłówek Idempotency-Key jest wymagany.'], ['klucz z spacją', 'Nieprawidłowy klucz żądania.'], [str_repeat('a', 101), 'Nieprawidłowy klucz żądania.']] as [$key, $message]) {
            $this->send('POST', '/api/v1/admin/staff', self::body(), headers: null === $key ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key]);
            self::assertResponseStatusCodeSame(400);
            self::assertSame([['propertyPath' => 'Idempotency-Key', 'title' => $message]], $this->violations());
        }
        self::assertSame([], $this->directory->calls);
    }

    /**
     * @param list<string>|string $roleIds
     * @param list<string>        $permissions
     *
     * @return array<string, mixed>
     */
    private static function body(
        mixed $username = 'jan.nowak',
        mixed $firstName = 'Jan',
        mixed $lastName = 'Żółkiewski',
        mixed $email = 'jan.nowak@example.com',
        array|string $roleIds = [],
        array $permissions = [],
    ): array {
        return ['username' => $username, 'firstName' => $firstName, 'lastName' => $lastName, 'email' => $email, 'roleIds' => $roleIds, 'permissions' => $permissions];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function create(array $body, ?string $token = null, string $key = self::KEY): void
    {
        $this->send('POST', '/api/v1/admin/staff', $body, $token, ['HTTP_IDEMPOTENCY_KEY' => $key]);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null, array $headers = []): void
    {
        $this->client->request(
            $method,
            $path,
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.($token ?? TestTokenFactory::staff(['admin'])), 'CONTENT_TYPE' => 'application/json', ...$headers],
            content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    private function idByUsername(string $username): string
    {
        return self::text($this->directory->idByUsername($username));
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
        $rows = $this->json()[$key] ?? null;
        self::assertIsArray($rows);

        /** @var list<array<string, mixed>> */
        return array_values($rows);
    }

    /**
     * @return list<array{propertyPath: mixed, title: mixed}>
     */
    private function violations(): array
    {
        return array_map(
            static fn (array $v): array => ['propertyPath' => $v['propertyPath'] ?? null, 'title' => $v['title'] ?? null],
            $this->rows('violations'),
        );
    }

    /**
     * The records of the operations, their context only.
     *
     * @return list<array<mixed>>
     */
    private function operations(): array
    {
        $operations = [];
        foreach ($this->logs()->records() as $record) {
            $at = strpos($record, StaffSecurityLog::MESSAGE.' {');
            if (false !== $at) {
                $context = json_decode(substr($record, $at + \strlen(StaffSecurityLog::MESSAGE) + 1), true, flags: \JSON_THROW_ON_ERROR);
                self::assertIsArray($context);
                $operations[] = $context;
            }
        }

        return $operations;
    }

    private function logs(): RecordingLogProcessor
    {
        $logs = self::getContainer()->get(RecordingLogProcessor::class);
        self::assertInstanceOf(RecordingLogProcessor::class, $logs);

        return $logs;
    }

    /**
     * The largest closed set without the permission: the catalog less it and less every permission that needs it.
     *
     * @return list<string>
     */
    private static function everyPermissionBut(string $permission): array
    {
        $set = array_values(array_diff(P::all(), [$permission]));
        while ([] !== P::missing($set)) {
            $set = array_values(array_filter($set, static fn (string $key): bool => [] === array_diff(P::requires($key), $set)));
        }

        return $set;
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private static function account(
        string $id,
        string $username,
        ?string $firstName = null,
        ?string $lastName = null,
        ?string $email = null,
        bool $superAdmin = false,
        bool $enabled = true,
    ): StaffAccount {
        return new StaffAccount($id, $username, $firstName, $lastName, $email, $enabled, $superAdmin, false, false, false);
    }
}

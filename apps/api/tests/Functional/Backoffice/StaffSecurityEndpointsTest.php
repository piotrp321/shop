<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Backoffice\Application\Staff\LoginPolicyUnknown;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use App\Tests\Support\RecordingLogProcessor;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The staff accounts and the login settings of the panel (docs/features/admin-totp/spec.md, "API", T8–T10) on the
 * in-memory Keycloak: who may call them (docs/features/staff-rbac/spec.md, "Reguła przewagi"), what each operation asks
 * of Keycloak and in which order, and what is logged.
 */
final class StaffSecurityEndpointsTest extends WebTestCase
{
    use GrantsStaffAccess;

    private const string OTHER = '6f1d0b8e-2c4a-4e57-9a43-0d6f5e1c2b3a';
    private const string THIRD = '0a7c4e21-9b3d-4f86-8e5a-71c2d9f04b6e';
    private const string FOURTH = '5d2e8f13-7a6b-4c90-b1d4-3e8f2a6c9b05';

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

        $directory->add(self::account(TestTokenFactory::STAFF_ID, 'admin', superAdmin: true, totpConfigured: true));
        $directory->add(self::account(self::OTHER, 'anna.nowak', 'Anna', 'Nowak', 'anna@example.com', totpConfigured: true));
        $directory->add(self::account(self::THIRD, 'panel-test-support', totpExempt: true, testAccount: true));
        self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE], ['sub' => self::OTHER]);
    }

    public function testTheAdministratorListsTheAccountsByUsernameWithTheStateOfTheirTotp(): void
    {
        $this->send('GET', '/api/v1/admin/staff');

        self::assertResponseStatusCodeSame(200);
        $body = $this->json();
        self::assertSame(['total' => 3, 'page' => 1, 'perPage' => 25], array_diff_key($body, ['items' => true]));
        self::assertSame([
            // The superadministrator of the request: no roles of the shop, nothing the caller may manage (also its own).
            ['id' => TestTokenFactory::STAFF_ID, 'username' => 'admin', 'firstName' => null, 'lastName' => null, 'email' => null, 'enabled' => true, 'superAdmin' => true, 'roles' => [], 'totpConfigured' => true, 'totpExempt' => false, 'testAccount' => false, 'canManageSecurity' => false, 'canManageAccess' => false],
            ['id' => self::OTHER, 'username' => 'anna.nowak', 'firstName' => 'Anna', 'lastName' => 'Nowak', 'email' => 'anna@example.com', 'enabled' => true, 'superAdmin' => false, 'roles' => [['id' => DefaultStaffRoles::CUSTOMER_SERVICE, 'name' => 'Obsługa klienta']], 'totpConfigured' => true, 'totpExempt' => false, 'testAccount' => false, 'canManageSecurity' => true, 'canManageAccess' => true],
            ['id' => self::THIRD, 'username' => 'panel-test-support', 'firstName' => null, 'lastName' => null, 'email' => null, 'enabled' => true, 'superAdmin' => false, 'roles' => [], 'totpConfigured' => false, 'totpExempt' => true, 'testAccount' => true, 'canManageSecurity' => true, 'canManageAccess' => true],
        ], $body['items']);
        self::assertSame('no-store, private', $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheSearchAndThePageNarrowTheList(): void
    {
        $this->send('GET', '/api/v1/admin/staff?q=%20NOWAK%20');
        self::assertResponseStatusCodeSame(200);
        $body = $this->json();
        self::assertSame(1, $body['total']);
        self::assertSame([self::OTHER], $this->ids($body));

        $this->send('GET', '/api/v1/admin/staff?page=2&perPage=2');
        self::assertResponseStatusCodeSame(200);
        $body = $this->json();
        self::assertSame(['total' => 3, 'page' => 2, 'perPage' => 2], array_diff_key($body, ['items' => true]));
        self::assertSame([self::THIRD], $this->ids($body));
    }

    public function testTheAdministratorReadsAnAccountAndAnUnknownOneIsNotFound(): void
    {
        $this->send('GET', '/api/v1/admin/staff/'.self::OTHER);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('anna.nowak', $this->json()['username']);

        $this->send('GET', '/api/v1/admin/staff/b3a51c6e-0000-4000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testAnExemptionIsGrantedAndRevokedAndEachIsLoggedWithTheActorAndTheAccount(): void
    {
        $this->send('PUT', '/api/v1/admin/staff/'.self::OTHER.'/totp-exemption');
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->json()['totpExempt']);
        self::assertTrue($this->json()['totpConfigured'], 'An exemption keeps the TOTP credential.');

        $this->send('DELETE', '/api/v1/admin/staff/'.self::OTHER.'/totp-exemption');
        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->json()['totpExempt']);

        // find before each operation: the rule of dominance needs to know whether the target is a superadministrator.
        self::assertSame(['find', 'grantTotpExemption '.self::OTHER, 'clearPendingTotpSetup '.self::OTHER, 'find', 'find', 'revokeTotpExemption '.self::OTHER, 'endSessionsOf '.self::OTHER, 'find'], $this->directory->calls);
        self::assertSame([
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'grant_totp_exemption', 'target' => self::OTHER, 'result' => 'done'],
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'clear_pending_totp_setup', 'target' => self::OTHER, 'result' => 'done'],
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'revoke_totp_exemption', 'target' => self::OTHER, 'result' => 'done'],
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'end_sessions', 'target' => self::OTHER, 'result' => 'done'],
        ], $this->operations());
    }

    public function testTheTotpOfAnAccountIsResetAndItsSessionsEnd(): void
    {
        $this->send('POST', '/api/v1/admin/staff/'.self::OTHER.'/totp-reset');

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->json()['totpConfigured']);
        self::assertSame(['find', 'removeTotp '.self::OTHER, 'endSessionsOf '.self::OTHER, 'find'], $this->directory->calls);
        self::assertSame([
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'reset_totp', 'target' => self::OTHER, 'result' => 'done'],
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'end_sessions', 'target' => self::OTHER, 'result' => 'done'],
        ], $this->operations());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function operationsOnAnAccount(): iterable
    {
        yield 'grant' => ['PUT', '/totp-exemption'];
        yield 'revoke' => ['DELETE', '/totp-exemption'];
        yield 'reset' => ['POST', '/totp-reset'];
    }

    /**
     * Nobody changes the TOTP of their own account or of a superadministrator (the protected account), also not a
     * superadministrator: an account taken over must not lift its own second factor.
     */
    #[DataProvider('operationsOnAnAccount')]
    public function testNoOperationOnTheOwnAccountOrOnASuperadministrator(string $method, string $suffix): void
    {
        $this->directory->add(self::account(self::FOURTH, 'second.admin', superAdmin: true, totpConfigured: true));

        foreach ([TestTokenFactory::STAFF_ID, self::FOURTH] as $target) {
            $this->send($method, '/api/v1/admin/staff/'.$target.$suffix);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(['find', 'find'], $this->directory->calls, 'A refused operation changes nothing in Keycloak.');
        self::assertSame(['failed', 'failed'], array_column($this->operations(), 'result'), 'A refused operation is logged.');
    }

    /**
     * A staff member with staff.security.manage changes the TOTP of an account whose permissions are all theirs, and not
     * of one that has a permission they lack: lifting the second factor of a wider account would let its takeover.
     */
    #[DataProvider('operationsOnAnAccount')]
    public function testAManagerChangesTheTotpOfANarrowerAccountOnly(string $method, string $suffix): void
    {
        self::staffWithPermissions([P::ORDERS_VIEW], ['sub' => self::THIRD]);
        $manager = self::staffWithPermissions([P::STAFF_VIEW, P::STAFF_SECURITY_MANAGE, P::ORDERS_VIEW], ['sub' => self::FOURTH]);
        $this->directory->add(self::account(self::FOURTH, 'kierownik'));

        $this->send($method, '/api/v1/admin/staff/'.self::OTHER.$suffix, token: $manager);
        self::assertResponseStatusCodeSame(403, 'Obsługa klienta has permissions the manager lacks.');

        $this->send($method, '/api/v1/admin/staff/'.self::THIRD.$suffix, token: $manager);
        self::assertResponseStatusCodeSame(200);
        // The step after the commit (the end of the sessions, the clearing of the pending setup) is an operation of its own.
        $expected = [['actor' => self::FOURTH, 'target' => self::OTHER, 'result' => 'failed'], ['actor' => self::FOURTH, 'target' => self::THIRD, 'result' => 'done'], ['actor' => self::FOURTH, 'target' => self::THIRD, 'result' => 'done']];
        self::assertSame($expected, array_map(
            static fn (array $operation): array => array_diff_key($operation, ['operation' => true]),
            $this->operations(),
        ));
    }

    public function testAnOperationOnAnUnknownAccountIsNotFoundAndLoggedAsFailed(): void
    {
        $this->send('POST', '/api/v1/admin/staff/b3a51c6e-0000-4000-8000-000000000000/totp-reset');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('failed', $this->operations()[0]['result'] ?? null);
    }

    public function testTheGlobalRequirementIsReadAndTurnedOffWithoutEndingSessionsAndOnEndingThem(): void
    {
        $this->send('GET', '/api/v1/admin/settings/login');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['totpRequired' => true], $this->json());

        $this->send('PUT', '/api/v1/admin/settings/login', ['totpRequired' => false]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['totpRequired' => false], $this->json());

        $this->send('PUT', '/api/v1/admin/settings/login', ['totpRequired' => true]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['totpRequired' => true], $this->json());

        self::assertSame([
            'totpRequired',
            'totpRequired', 'requireTotp false', 'clearPendingTotpSetup', 'totpRequired',
            'totpRequired', 'endAllSessions', 'requireTotp true', 'endAllSessions', 'totpRequired',
        ], $this->directory->calls);
        self::assertSame([
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'stop_requiring_totp', 'target' => null, 'result' => 'done'],
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'clear_pending_totp_setup', 'target' => null, 'result' => 'done'],
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'require_totp', 'target' => null, 'result' => 'done'],
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'end_sessions', 'target' => null, 'result' => 'done'],
        ], $this->operations());
    }

    /**
     * A security change done in Keycloak keeps its audit entry when the step after its commit fails, and a retry of the
     * request does that step without a second entry (docs/features/audit-log/spec.md, "Zapis (D2)").
     */
    public function testAFailedClearingOfThePendingSetupKeepsTheGrantAndTheSwitchOffWithTheirEntries(): void
    {
        $this->directory->failOn('clearPendingTotpSetup', from: 1);
        $this->send('PUT', '/api/v1/admin/staff/'.self::OTHER.'/totp-exemption');
        self::assertResponseStatusCodeSame(503);
        $this->send('PUT', '/api/v1/admin/settings/login', ['totpRequired' => false]);
        self::assertResponseStatusCodeSame(503);

        self::assertTrue($this->directory->find(self::OTHER)->totpExempt);
        self::assertFalse($this->directory->totpRequired());
        self::assertSame([['staff', 'totp_exemption_granted'], ['login_settings', 'updated']], $this->auditEntries());

        $this->directory->failOn(null);
        $this->send('PUT', '/api/v1/admin/staff/'.self::OTHER.'/totp-exemption');
        self::assertResponseStatusCodeSame(200);
        $this->send('PUT', '/api/v1/admin/settings/login', ['totpRequired' => false]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([['staff', 'totp_exemption_granted'], ['login_settings', 'updated']], $this->auditEntries(), 'A retry adds no entry.');
        self::assertSame(['failed', 'failed', 'done', 'done'], array_column(array_values(array_filter($this->operations(), static fn (array $operation): bool => 'clear_pending_totp_setup' === $operation['operation'])), 'result'));
    }

    public function testAnUnreachableKeycloakIsUnavailableWithoutDetailAndTheOperationIsLoggedAsFailed(): void
    {
        $this->directory->failOn('grantTotpExemption');

        $this->send('PUT', '/api/v1/admin/staff/'.self::OTHER.'/totp-exemption');

        self::assertResponseStatusCodeSame(503);
        self::assertArrayNotHasKey('detail', $this->json());
        self::assertSame([
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'grant_totp_exemption', 'target' => self::OTHER, 'result' => 'failed'],
        ], $this->operations());
    }

    public function testALoginFlowOfAnotherShapeIsUnavailableWithItsOwnType(): void
    {
        $this->directory->failOn('totpRequired', failure: new LoginPolicyUnknown('The realm pins the login flow browser, not browser-totp.'));

        $this->send('GET', '/api/v1/admin/settings/login');

        self::assertResponseStatusCodeSame(503);
        self::assertSame(LoginPolicyUnknown::TYPE, $this->json()['type']);
        self::assertArrayNotHasKey('detail', $this->json());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, int, string}>
     */
    public static function invalidInputs(): iterable
    {
        yield 'requirement not a boolean' => ['PUT', ['totpRequired' => 'false'], 422, 'Podaj, czy TOTP jest wymagane: true albo false.'];
        yield 'requirement null' => ['PUT', ['totpRequired' => null], 422, 'Podaj, czy TOTP jest wymagane: true albo false.'];
        yield 'requirement missing' => ['PUT', [], 422, 'To pole jest wymagane.'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidInputs')]
    public function testAnInvalidRequirementIsRejectedWithItsViolationAndChangesNothing(string $method, array $body, int $status, string $message): void
    {
        $this->send($method, '/api/v1/admin/settings/login', $body);

        self::assertResponseStatusCodeSame($status);
        $violations = $this->json()['violations'] ?? null;
        self::assertIsArray($violations);
        self::assertSame([['propertyPath' => 'totpRequired', 'title' => $message]], array_map(
            static fn (mixed $v): array => \is_array($v) ? ['propertyPath' => $v['propertyPath'] ?? null, 'title' => $v['title'] ?? null] : [],
            $violations,
        ));
        self::assertSame([], $this->directory->calls);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routes(): iterable
    {
        yield 'list' => ['GET', '/api/v1/admin/staff'];
        yield 'show' => ['GET', '/api/v1/admin/staff/'.self::OTHER];
        yield 'grant' => ['PUT', '/api/v1/admin/staff/'.self::OTHER.'/totp-exemption'];
        yield 'revoke' => ['DELETE', '/api/v1/admin/staff/'.self::OTHER.'/totp-exemption'];
        yield 'reset' => ['POST', '/api/v1/admin/staff/'.self::OTHER.'/totp-reset'];
        yield 'settings' => ['GET', '/api/v1/admin/settings/login'];
        yield 'change settings' => ['PUT', '/api/v1/admin/settings/login'];
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function routesWithoutTheirPermission(): iterable
    {
        // The reads need staff.view, the rest staff.security.manage; every other permission of the catalog does not
        // open them. A token without any permission is AdminRouteAccessTest's.
        foreach (self::routes() as $name => [$method, $path]) {
            yield $name => [$method, $path, self::everyPermissionBut(\in_array($name, ['list', 'show'], true) ? P::STAFF_VIEW : P::STAFF_SECURITY_MANAGE)];
        }
    }

    /**
     * @param list<string> $permissions
     */
    #[DataProvider('routesWithoutTheirPermission')]
    public function testWithoutItsPermissionACallIsForbiddenAndReachesNoKeycloak(string $method, string $path, array $permissions): void
    {
        $this->send($method, $path, 'PUT' === $method && str_ends_with($path, 'login') ? ['totpRequired' => false] : null, self::staffWithPermissions($permissions));

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->directory->calls);
        self::assertSame([], $this->operations());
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
     * @param array<string, mixed> $body
     *
     * @return list<mixed>
     */
    private function ids(array $body): array
    {
        self::assertIsArray($body['items']);

        return array_map(static fn (mixed $item): mixed => \is_array($item) ? $item['id'] ?? null : null, array_values($body['items']));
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

    /**
     * @return list<array{string, string}> the resource type and the action of each audit entry, oldest first
     */
    private function auditEntries(): array
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        /** @var list<array{string, string}> */
        return $connection->fetchAllNumeric('SELECT resource_type, action FROM backoffice_audit_entry ORDER BY occurred_at, id');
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

    private static function account(
        string $id,
        string $username,
        ?string $firstName = null,
        ?string $lastName = null,
        ?string $email = null,
        bool $superAdmin = false,
        bool $totpConfigured = false,
        bool $totpExempt = false,
        bool $testAccount = false,
    ): StaffAccount {
        return new StaffAccount($id, $username, $firstName, $lastName, $email, true, $superAdmin, $totpConfigured, $totpExempt, $testAccount);
    }
}

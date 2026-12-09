<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Staff\LoginPolicyUnknown;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffSecurityLog;
use App\Tests\Support\InMemory\InMemoryStaffDirectory;
use App\Tests\Support\RecordingLogProcessor;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The staff accounts and the login settings of the panel (docs/features/admin-totp/spec.md, "API", T8–T10) on the
 * in-memory Keycloak: who may call them, what each operation asks of Keycloak and in which order, and what is logged.
 */
final class StaffSecurityEndpointsTest extends WebTestCase
{
    private const string OTHER = '6f1d0b8e-2c4a-4e57-9a43-0d6f5e1c2b3a';
    private const string THIRD = '0a7c4e21-9b3d-4f86-8e5a-71c2d9f04b6e';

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

        $directory->add(self::account(TestTokenFactory::STAFF_ID, 'admin', roles: ['admin'], totpConfigured: true));
        $directory->add(self::account(self::OTHER, 'anna.nowak', 'Anna', 'Nowak', 'anna@example.com', ['support'], totpConfigured: true));
        $directory->add(self::account(self::THIRD, 'panel-test-support', roles: ['support'], totpExempt: true, testAccount: true));
    }

    public function testTheAdministratorListsTheAccountsByUsernameWithTheStateOfTheirTotp(): void
    {
        $this->send('GET', '/api/v1/admin/staff');

        self::assertResponseStatusCodeSame(200);
        $body = $this->json();
        self::assertSame(['total' => 3, 'page' => 1, 'perPage' => 25], array_diff_key($body, ['items' => true]));
        self::assertSame([
            ['id' => TestTokenFactory::STAFF_ID, 'username' => 'admin', 'firstName' => null, 'lastName' => null, 'email' => null, 'enabled' => true, 'roles' => ['admin'], 'totpConfigured' => true, 'totpExempt' => false, 'testAccount' => false],
            ['id' => self::OTHER, 'username' => 'anna.nowak', 'firstName' => 'Anna', 'lastName' => 'Nowak', 'email' => 'anna@example.com', 'enabled' => true, 'roles' => ['support'], 'totpConfigured' => true, 'totpExempt' => false, 'testAccount' => false],
            ['id' => self::THIRD, 'username' => 'panel-test-support', 'firstName' => null, 'lastName' => null, 'email' => null, 'enabled' => true, 'roles' => ['support'], 'totpConfigured' => false, 'totpExempt' => true, 'testAccount' => true],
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

        self::assertSame(['grantTotpExemption '.self::OTHER, 'find', 'revokeTotpExemption '.self::OTHER, 'endSessionsOf '.self::OTHER, 'find'], $this->directory->calls);
        self::assertSame([
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'grant_totp_exemption', 'target' => self::OTHER, 'result' => 'done'],
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'revoke_totp_exemption', 'target' => self::OTHER, 'result' => 'done'],
        ], $this->operations());
    }

    public function testTheAdministratorResetsTheTotpOfTheirOwnAccountAndItsSessionsEnd(): void
    {
        $this->send('POST', '/api/v1/admin/staff/'.TestTokenFactory::STAFF_ID.'/totp-reset');

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->json()['totpConfigured']);
        self::assertSame(['removeTotp '.TestTokenFactory::STAFF_ID, 'endSessionsOf '.TestTokenFactory::STAFF_ID, 'find'], $this->directory->calls);
        self::assertSame([
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'reset_totp', 'target' => TestTokenFactory::STAFF_ID, 'result' => 'done'],
        ], $this->operations());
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
            ['actor' => TestTokenFactory::STAFF_ID, 'operation' => 'require_totp', 'target' => null, 'result' => 'done'],
        ], $this->operations());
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
    public static function routesForEveryOtherRole(): iterable
    {
        foreach (self::routes() as $name => [$method, $path]) {
            foreach ([['support'], ['warehouse'], ['marketing'], ['support', 'warehouse', 'marketing'], []] as $roles) {
                yield $name.' as '.([] === $roles ? 'no staff role' : implode('+', $roles)) => [$method, $path, $roles];
            }
        }
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('routesForEveryOtherRole')]
    public function testOnlyAnAdministratorMayAndAForbiddenCallReachesNoKeycloak(string $method, string $path, array $roles): void
    {
        $this->send($method, $path, 'PUT' === $method && str_ends_with($path, 'login') ? ['totpRequired' => false] : null, TestTokenFactory::staff($roles));

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->directory->calls);
        self::assertSame([], $this->operations());
    }

    #[DataProvider('routes')]
    public function testAMissingTokenIsUnauthorized(string $method, string $path): void
    {
        $this->client->request($method, $path);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->directory->calls);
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

    private function logs(): RecordingLogProcessor
    {
        $logs = self::getContainer()->get(RecordingLogProcessor::class);
        self::assertInstanceOf(RecordingLogProcessor::class, $logs);

        return $logs;
    }

    /**
     * @param list<string> $roles
     */
    private static function account(
        string $id,
        string $username,
        ?string $firstName = null,
        ?string $lastName = null,
        ?string $email = null,
        array $roles = [],
        bool $totpConfigured = false,
        bool $totpExempt = false,
        bool $testAccount = false,
    ): StaffAccount {
        return new StaffAccount($id, $username, $firstName, $lastName, $email, true, $roles, $totpConfigured, $totpExempt, $testAccount);
    }
}

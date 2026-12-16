<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice;

use App\Backoffice\Application\Staff\LoginPolicyUnknown;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Backoffice\Application\Staff\StaffPerson;
use App\Backoffice\Infrastructure\Staff\KeycloakLoginPolicy;
use App\Backoffice\Infrastructure\Staff\KeycloakRealmApi;
use App\Backoffice\Infrastructure\Staff\KeycloakStaffAccounts;
use App\Shared\Infrastructure\Keycloak\KeycloakAdminSession;
use App\Tests\Integration\DemoData\KeycloakTestRealms;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The Keycloak adapters of the staff module on the Keycloak of the stack, in a temporary realm built like the realm
 * backoffice (the login flow browser-totp, the role totp-exempt, the group panel-test-accounts, the client
 * backoffice-api whose service account has view-users, query-users, manage-users and manage-realm only), never the
 * realm backoffice itself (docs/features/admin-totp/spec.md, T1, T6, T7, T8). Every test makes its realm and deletes it.
 */
final class KeycloakStaffDirectoryTest extends TestCase
{
    private const string SECRET = 'staff-directory-test-secret';
    private const string PASSWORD = 'Haslo-Testowe-1';
    private const string LOGIN_CLIENT = 'login';

    private HttpClientInterface $http;
    private KeycloakAdminSession $master;
    private string $realm;
    private KeycloakStaffAccounts $accounts;
    private KeycloakLoginPolicy $policy;
    private string $anna;
    private string $piotr;

    protected function setUp(): void
    {
        $this->http = HttpClient::create();
        $this->master = KeycloakTestRealms::admin($this->http);
        $this->realm = 'backoffice-test-'.bin2hex(random_bytes(5));
        $response = $this->master->request('POST', '', ['json' => $this->representation()]);
        self::assertSame(201, $response->getStatusCode(), 'POST realm');
        $api = new KeycloakRealmApi(KeycloakAdminSession::serviceAccount($this->http, KeycloakTestRealms::url(), $this->realm, 'backoffice-api', self::SECRET), $this->realm);
        $this->accounts = new KeycloakStaffAccounts($api);
        $this->policy = new KeycloakLoginPolicy($api);
        $this->anna = $this->idOf('anna');
        $this->piotr = $this->idOf('piotr');
    }

    protected function tearDown(): void
    {
        $this->master->request('DELETE', '/'.$this->realm)->getStatusCode();
    }

    public function testThePageHasTheStaffAndNoServiceAccount(): void
    {
        $page = $this->accounts->page(null, 0, 10);

        self::assertSame(2, $page->total);
        self::assertEquals([
            new StaffAccount($this->anna, 'anna', 'Anna', 'Kowalska', 'anna@example.com', true, false, true, false, false),
            new StaffAccount($this->piotr, 'piotr', null, null, null, true, true, false, true, true),
        ], $page->items);
    }

    /**
     * The members of a role are found among every account (docs/features/staff-rbac/spec.md, "Członkowie roli"); the
     * superadministrators are the holders of the realm role admin.
     */
    public function testTheDirectoryHasEveryStaffMemberAndTheSuperadministratorsAreTheHoldersOfAdmin(): void
    {
        self::assertEquals([
            new StaffPerson($this->anna, 'anna', 'Anna', 'Kowalska', 'anna@example.com', true),
            new StaffPerson($this->piotr, 'piotr', null, null, null, true),
        ], $this->accounts->directory());
        self::assertSame([$this->piotr], $this->accounts->superAdminIds());
    }

    public function testThePageSearchesAndPages(): void
    {
        self::assertSame(['piotr'], array_map(static fn (StaffAccount $a): string => $a->username, $this->accounts->page(null, 1, 1)->items));
        // A part of the username, of a name or of the e-mail address, anywhere in it; * and " are no operators of Keycloak.
        foreach (['kowal', 'owalsk', 'nna@exam', 'ANNA', '*owalsk*', '"owalsk"'] as $search) {
            $found = $this->accounts->page($search, 0, 10);
            self::assertSame(1, $found->total, $search);
            self::assertSame('anna', $found->items[0]->username, $search);
        }
        self::assertSame(['piotr'], array_map(static fn (StaffAccount $a): string => $a->username, $this->accounts->page('iotr', 0, 10)->items));
        self::assertSame(0, $this->accounts->page('nikt', 0, 10)->total);
        self::assertSame(2, $this->accounts->page('*', 0, 10)->total);
    }

    public function testTheServiceAccountIsNoStaffAccount(): void
    {
        $service = $this->idOf('service-account-backoffice-api');
        foreach ([
            fn () => $this->accounts->find($service),
            fn () => $this->accounts->grantTotpExemption($service),
            fn () => $this->accounts->revokeTotpExemption($service),
            fn () => $this->accounts->removeTotp($service),
        ] as $i => $operation) {
            try {
                $operation();
                self::fail((string) $i);
            } catch (StaffAccountNotFound) {
            }
        }
        self::assertSame([], array_values(array_filter($this->rows('/users/'.$service.'/role-mappings/realm'), static fn (array $r): bool => 'totp-exempt' === ($r['name'] ?? null))));
    }

    public function testAGrantThatLosesTheRaceToAnotherGrantSucceeds(): void
    {
        // Two grants at once: Keycloak refuses the second mapping of the role (400, a duplicate key). Here the other grant
        // maps the role just before the POST of this one, which gets the answer Keycloak gave in that race.
        $http = new class(HttpClient::create()) implements HttpClientInterface {
            use DecoratorTrait;

            /**
             * @param array<mixed> $options
             */
            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                if ('POST' !== $method || !str_ends_with($url, '/role-mappings/realm')) {
                    return $this->client->request($method, $url, $options);
                }
                $this->client->request($method, $url, $options)->getStatusCode();

                return (new MockHttpClient(new MockResponse('{"errorMessage":"unknown_error"}', ['http_code' => 400])))->request($method, $url);
            }
        };
        $accounts = new KeycloakStaffAccounts(new KeycloakRealmApi(KeycloakAdminSession::serviceAccount($http, KeycloakTestRealms::url(), $this->realm, 'backoffice-api', self::SECRET), $this->realm));

        $accounts->grantTotpExemption($this->anna);

        self::assertTrue($this->accounts->find($this->anna)->totpExempt);
    }

    public function testAFailedGrantIsAnOutage(): void
    {
        $http = new MockHttpClient(function (string $method, string $url): MockResponse {
            return match (true) {
                str_ends_with($url, '/token') => new MockResponse('{"access_token":"t","expires_in":300}'),
                str_ends_with($url, '/roles/totp-exempt') => new MockResponse('{"id":"r","name":"totp-exempt"}'),
                'GET' === $method && str_contains($url, '/role-mappings/realm') => new MockResponse('[]'),
                'GET' === $method => new MockResponse('{"id":"'.$this->anna.'","username":"anna"}'),
                default => new MockResponse('', ['http_code' => 400]),
            };
        });
        $accounts = new KeycloakStaffAccounts(new KeycloakRealmApi(KeycloakAdminSession::serviceAccount($http, 'http://keycloak.test', $this->realm, 'backoffice-api', self::SECRET), $this->realm));

        $this->expectException(StaffDirectoryUnavailable::class);
        $accounts->grantTotpExemption($this->anna);
    }

    public function testAnUnknownAccountIsNotFound(): void
    {
        foreach (['00000000-0000-4000-8000-000000000000', '../users', 'x'] as $id) {
            try {
                $this->accounts->find($id);
                self::fail($id);
            } catch (StaffAccountNotFound) {
            }
        }
        $this->expectException(StaffAccountNotFound::class);
        $this->accounts->grantTotpExemption('00000000-0000-4000-8000-000000000000');
    }

    public function testTheGrantAddsTheRoleAndTheClearingTakesTheStoredActionOffAndKeepsTheRest(): void
    {
        $before = $this->user($this->anna);

        $this->accounts->grantTotpExemption($this->anna);
        $this->accounts->grantTotpExemption($this->anna);
        $granted = $this->user($this->anna);
        self::assertSame(['CONFIGURE_TOTP', 'VERIFY_EMAIL'], $granted['requiredActions'], 'The grant maps the role only.');
        $this->accounts->clearPendingTotpSetup($this->anna);
        $this->accounts->clearPendingTotpSetup($this->anna);

        $after = $this->user($this->anna);
        self::assertSame(['VERIFY_EMAIL'], $after['requiredActions']);
        unset($before['requiredActions'], $after['requiredActions']);
        self::assertSame($before, $after);
        $anna = $this->accounts->find($this->anna);
        self::assertTrue($anna->totpExempt);
        self::assertTrue($anna->totpConfigured);
    }

    public function testTheRevocationTakesTheRoleOffAndKeepsTheCredentials(): void
    {
        $this->accounts->revokeTotpExemption($this->piotr);
        $this->accounts->revokeTotpExemption($this->piotr);

        $piotr = $this->accounts->find($this->piotr);
        self::assertFalse($piotr->totpExempt);
        self::assertTrue($piotr->superAdmin);
        self::assertSame(['password'], $this->credentialTypes($this->piotr));
    }

    public function testTurningTheRequirementOffTakesThePendingTotpSetupOffAndKeepsTheCredentials(): void
    {
        self::assertSame(['CONFIGURE_TOTP', 'VERIFY_EMAIL'], $this->user($this->anna)['requiredActions']);

        $this->accounts->clearPendingTotpSetup(null);

        self::assertSame(['VERIFY_EMAIL'], $this->user($this->anna)['requiredActions']);
        $anna = $this->accounts->find($this->anna);
        self::assertTrue($anna->totpConfigured);
        self::assertContains('otp', $this->credentialTypes($this->anna));
    }

    public function testTheResetRemovesTheOtpOnlyAndKeepsTheExemption(): void
    {
        $this->accounts->grantTotpExemption($this->anna);

        $this->accounts->removeTotp($this->anna);
        $this->accounts->removeTotp($this->anna);

        $anna = $this->accounts->find($this->anna);
        self::assertFalse($anna->totpConfigured);
        self::assertTrue($anna->totpExempt);
        self::assertSame(['password'], $this->credentialTypes($this->anna));
    }

    public function testTheEndOfTheSessionsOfAnAccountStopsItsRefresh(): void
    {
        $piotr = $this->login('piotr');
        $other = $this->login('anna');

        $this->accounts->endSessionsOf($this->piotr);

        self::assertSame(400, $this->refresh($piotr));
        self::assertSame(200, $this->refresh($other));
    }

    public function testTheRequirementIsTheRequirementOfTheTotpForm(): void
    {
        self::assertTrue($this->policy->totpRequired());

        $this->policy->requireTotp(false);
        self::assertFalse($this->policy->totpRequired());
        $this->policy->requireTotp(false);
        self::assertFalse($this->policy->totpRequired());
        $this->policy->requireTotp(true);
        self::assertTrue($this->policy->totpRequired());
    }

    public function testTheEndOfAllSessionsStopsEveryRefresh(): void
    {
        $sessions = [$this->login('piotr'), $this->login('anna')];

        $this->policy->endAllSessions();

        self::assertSame([400, 400], array_map($this->refresh(...), $sessions));
    }

    public function testTheApiOutlivesTheEndOfAllSessions(): void
    {
        // logout-all moves the notBefore of the realm, which Keycloak keeps in seconds: it refuses every token issued
        // before, also the token of the service account this process and another pod of the API hold.
        $otherPod = new KeycloakLoginPolicy(new KeycloakRealmApi(KeycloakAdminSession::serviceAccount($this->http, KeycloakTestRealms::url(), $this->realm, 'backoffice-api', self::SECRET), $this->realm));
        self::assertTrue($this->policy->totpRequired());
        self::assertTrue($otherPod->totpRequired());
        sleep(1);

        $this->policy->endAllSessions();

        self::assertTrue($this->policy->totpRequired());
        self::assertTrue($otherPod->totpRequired());
        self::assertSame(2, $this->accounts->page(null, 0, 10)->total);
    }

    public function testAnotherPinnedFlowIsAnUnknownState(): void
    {
        $this->master->request('PUT', '/'.$this->realm, ['json' => ['browserFlow' => 'browser']])->getStatusCode();

        $this->expectException(LoginPolicyUnknown::class);
        $this->policy->totpRequired();
    }

    public function testAnotherConfigOfTheTotpFormIsAnUnknownState(): void
    {
        $configPath = '/authentication/config/'.self::text($this->execution('auth-conditional-otp-form')['authenticationConfig'] ?? null);
        $config = $this->one($configPath);
        $config['config'] = ['skipOtpRole' => 'admin', 'defaultOtpOutcome' => 'force'];
        self::assertSame(204, $this->master->request('PUT', '/'.$this->realm.$configPath, ['json' => $config])->getStatusCode());

        $this->expectException(LoginPolicyUnknown::class);
        $this->policy->requireTotp(false);
    }

    public function testAnotherShapeOfTheFlowIsAnUnknownState(): void
    {
        $password = $this->execution('auth-username-password-form');
        $password['requirement'] = 'ALTERNATIVE';
        $this->master->request('PUT', '/'.$this->realm.'/authentication/flows/browser-totp/executions', ['json' => $password])->getStatusCode();

        $this->expectException(LoginPolicyUnknown::class);
        $this->policy->totpRequired();
    }

    public function testARefusedTokenIsAnOutage(): void
    {
        $api = new KeycloakRealmApi(KeycloakAdminSession::serviceAccount($this->http, KeycloakTestRealms::url(), $this->realm, 'backoffice-api', 'wrong'), $this->realm);

        $this->expectException(StaffDirectoryUnavailable::class);
        new KeycloakStaffAccounts($api)->page(null, 0, 10);
    }

    /**
     * @return array<string, mixed>
     */
    private function representation(): array
    {
        $roles = ['admin', 'totp-exempt'];

        return [
            'realm' => $this->realm,
            'enabled' => true,
            'roles' => ['realm' => array_map(static fn (string $role): array => ['name' => $role], $roles)],
            'groups' => [['name' => 'panel-test-accounts', 'path' => '/panel-test-accounts']],
            'browserFlow' => 'browser-totp',
            'authenticationFlows' => [
                ['alias' => 'browser-totp', 'providerId' => 'basic-flow', 'topLevel' => true, 'builtIn' => false, 'authenticationExecutions' => [
                    ['authenticator' => 'auth-cookie', 'authenticatorFlow' => false, 'requirement' => 'ALTERNATIVE', 'priority' => 10],
                    ['authenticatorFlow' => true, 'flowAlias' => 'browser-totp forms', 'requirement' => 'ALTERNATIVE', 'priority' => 20],
                ]],
                ['alias' => 'browser-totp forms', 'providerId' => 'basic-flow', 'topLevel' => false, 'builtIn' => false, 'authenticationExecutions' => [
                    ['authenticator' => 'auth-username-password-form', 'authenticatorFlow' => false, 'requirement' => 'REQUIRED', 'priority' => 10],
                    ['authenticator' => 'auth-conditional-otp-form', 'authenticatorConfig' => 'totp-unless-exempt', 'authenticatorFlow' => false, 'requirement' => 'REQUIRED', 'priority' => 20],
                ]],
            ],
            'authenticatorConfig' => [['alias' => 'totp-unless-exempt', 'config' => ['skipOtpRole' => 'totp-exempt', 'defaultOtpOutcome' => 'force']]],
            'clients' => [
                [
                    'clientId' => 'backoffice-api', 'publicClient' => false, 'secret' => self::SECRET, 'serviceAccountsEnabled' => true,
                    'standardFlowEnabled' => false, 'directAccessGrantsEnabled' => false,
                    // As in the realm file: without the audience of the admin API, Keycloak refuses the token (401).
                    'defaultClientScopes' => ['kc-admin-api'],
                ],
                ['clientId' => self::LOGIN_CLIENT, 'publicClient' => true, 'directAccessGrantsEnabled' => true, 'standardFlowEnabled' => false],
            ],
            'users' => [
                [
                    'username' => 'anna', 'enabled' => true, 'firstName' => 'Anna', 'lastName' => 'Kowalska', 'email' => 'anna@example.com',
                    'requiredActions' => ['CONFIGURE_TOTP', 'VERIFY_EMAIL'],
                    'credentials' => [
                        ['type' => 'password', 'value' => self::PASSWORD, 'temporary' => false],
                        ['type' => 'otp', 'userLabel' => 'Test', 'secretData' => '{"value":"staff-directory-test-otp"}', 'credentialData' => '{"subType":"totp","digits":6,"counter":0,"period":30,"algorithm":"HmacSHA1"}'],
                    ],
                ],
                [
                    'username' => 'piotr', 'enabled' => true, 'realmRoles' => ['admin', 'totp-exempt'], 'groups' => ['/panel-test-accounts'],
                    'credentials' => [['type' => 'password', 'value' => self::PASSWORD, 'temporary' => false]],
                ],
                [
                    'username' => 'service-account-backoffice-api', 'enabled' => true, 'serviceAccountClientId' => 'backoffice-api',
                    'clientRoles' => ['realm-management' => ['view-users', 'query-users', 'manage-users', 'manage-realm']],
                ],
            ],
        ];
    }

    private function idOf(string $username): string
    {
        return self::text($this->rows('/users?exact=true&username='.rawurlencode($username))[0]['id'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function user(string $id): array
    {
        return $this->one('/users/'.$id);
    }

    /**
     * @return list<string>
     */
    private function credentialTypes(string $id): array
    {
        return array_map(static fn (array $credential): string => self::text($credential['type'] ?? null), $this->rows('/users/'.$id.'/credentials'));
    }

    /**
     * @return array<string, mixed>
     */
    private function execution(string $provider): array
    {
        $found = array_values(array_filter($this->rows('/authentication/flows/browser-totp/executions'), static fn (array $e): bool => $provider === ($e['providerId'] ?? null)));
        self::assertCount(1, $found);

        return $found[0];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $path): array
    {
        $rows = $this->master->request('GET', '/'.$this->realm.$path)->toArray();
        self::assertTrue(array_is_list($rows));
        /** @var list<array<string, mixed>> $rows */

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function one(string $path): array
    {
        /** @var array<string, mixed> */
        return $this->master->request('GET', '/'.$this->realm.$path)->toArray();
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * Logs in by password over the direct grant flow, which has no TOTP step: the refresh token of the new session.
     */
    private function login(string $username): string
    {
        // A required action or a TOTP (anna's) or an incomplete profile (piotr's) refuses the direct grant: the session is
        // what the test is about, not the account.
        $id = $this->idOf($username);
        foreach ($this->rows('/users/'.$id.'/credentials') as $credential) {
            if ('otp' === ($credential['type'] ?? null)) {
                $this->master->request('DELETE', '/'.$this->realm.'/users/'.$id.'/credentials/'.self::text($credential['id'] ?? null))->getStatusCode();
            }
        }
        $this->master->request('PUT', '/'.$this->realm.'/users/'.$id, ['json' => [
            'firstName' => 'Test', 'lastName' => 'Test', 'email' => $username.'@example.com',
            ...$this->user($id),
            'requiredActions' => [],
        ]])->getStatusCode();
        $response = $this->http->request('POST', KeycloakTestRealms::url().'/realms/'.$this->realm.'/protocol/openid-connect/token', ['body' => [
            'grant_type' => 'password', 'client_id' => self::LOGIN_CLIENT, 'username' => $username, 'password' => self::PASSWORD,
        ]]);
        self::assertSame(200, $response->getStatusCode(), $username.': '.$response->getContent(false));
        $token = $response->toArray()['refresh_token'] ?? null;
        self::assertIsString($token);

        return $token;
    }

    private function refresh(string $refreshToken): int
    {
        return $this->http->request('POST', KeycloakTestRealms::url().'/realms/'.$this->realm.'/protocol/openid-connect/token', ['body' => [
            'grant_type' => 'refresh_token', 'client_id' => self::LOGIN_CLIENT, 'refresh_token' => $refreshToken,
        ]])->getStatusCode();
    }
}

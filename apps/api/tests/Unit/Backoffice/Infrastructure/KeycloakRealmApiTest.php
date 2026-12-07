<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Infrastructure;

use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Backoffice\Infrastructure\Staff\KeycloakRealmApi;
use App\Shared\Infrastructure\Keycloak\KeycloakAdminSession;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A token Keycloak refuses (the end of all sessions of the realm moves its notBefore) is renewed once: the request goes
 * again with a new token, responses read together take one new token, and a second refusal is an outage.
 */
final class KeycloakRealmApiTest extends TestCase
{
    /** @var list<string> */
    private array $log = [];

    public function testARefusedTokenIsRenewedOnceForTheResponsesReadTogether(): void
    {
        $api = $this->api(['token-1' => 401, 'token-2' => 200]);

        $bodies = $api->readAll([$api->send('GET', '/users'), $api->send('GET', '/roles')]);

        self::assertSame([['token' => 'token-2'], ['token' => 'token-2']], $bodies);
        self::assertSame(['token', 'GET token-1', 'GET token-1', 'token', 'GET token-2', 'GET token-2'], $this->log);
    }

    public function testASecondRefusalIsAnOutage(): void
    {
        $api = $this->api(['token-1' => 401, 'token-2' => 401]);

        try {
            $api->call('GET', '/users');
            self::fail('No outage.');
        } catch (StaffDirectoryUnavailable $e) {
            self::assertStringContainsString('401', $e->getMessage());
        }
        self::assertSame(['token', 'GET token-1', 'token', 'GET token-2'], $this->log);
    }

    /**
     * @param array<string, int> $statusOfToken
     */
    private function api(array $statusOfToken): KeycloakRealmApi
    {
        $tokens = 0;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$tokens, $statusOfToken): MockResponse {
            if (str_ends_with($url, '/protocol/openid-connect/token')) {
                $this->log[] = 'token';

                return new MockResponse(json_encode(['access_token' => 'token-'.++$tokens, 'expires_in' => 300], \JSON_THROW_ON_ERROR));
            }
            $headers = \is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];
            $authorization = \is_array($headers['authorization'] ?? null) ? $headers['authorization'] : [];
            $token = substr(\is_string($authorization[0] ?? null) ? $authorization[0] : '', \strlen('Authorization: Bearer '));
            $this->log[] = $method.' '.$token;

            return new MockResponse(json_encode(['token' => $token], \JSON_THROW_ON_ERROR), ['http_code' => $statusOfToken[$token] ?? 500]);
        });

        return new KeycloakRealmApi(KeycloakAdminSession::serviceAccount($http, 'http://keycloak:8080', 'backoffice', 'backoffice-api', 'secret'), 'backoffice');
    }
}

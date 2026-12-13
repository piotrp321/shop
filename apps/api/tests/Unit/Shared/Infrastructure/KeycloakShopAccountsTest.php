<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Keycloak\KeycloakShopAccounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Only 200 and 404 of Keycloak are an answer; anything else, a refused connection and a missing secret mean the
 * account is not known, so its details are kept.
 */
final class KeycloakShopAccountsTest extends TestCase
{
    private const string ID = '0b1c2d3e-0000-4000-8000-000000000001';

    public function testAnExistingAccountIsFoundAndADeletedOneIsNot(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requested): MockResponse {
            $requested[] = $method.' '.$url;
            if (str_contains($url, '/token')) {
                $requested[] = 'token '.(\is_string($options['body'] ?? null) ? $options['body'] : '');
            }

            return match (true) {
                str_contains($url, '/token') => new MockResponse('{"access_token":"t","expires_in":300}', ['response_headers' => ['content-type: application/json']]),
                str_ends_with($url, '/'.self::ID) => new MockResponse('{"id":"'.self::ID.'"}', ['response_headers' => ['content-type: application/json']]),
                default => new MockResponse('{"error":"User not found"}', ['http_code' => 404, 'response_headers' => ['content-type: application/json']]),
            };
        });
        $accounts = new KeycloakShopAccounts($client, 'http://keycloak.test', 'secret');

        self::assertTrue($accounts->exists(self::ID));
        self::assertFalse($accounts->exists('0b1c2d3e-0000-4000-8000-000000000002'));
        self::assertContains('GET http://keycloak.test/admin/realms/shop/users/'.self::ID, $requested);
        self::assertContains('POST http://keycloak.test/realms/shop/protocol/openid-connect/token', $requested);
        self::assertContains('token grant_type=client_credentials&client_id=shop-accounts&client_secret=secret', $requested);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function errorStatuses(): iterable
    {
        yield 'server error' => [500];
    }

    #[DataProvider('errorStatuses')]
    public function testAnyOtherStatusIsNoAnswer(int $status): void
    {
        $accounts = new KeycloakShopAccounts($this->client(new MockResponse('{}', ['http_code' => $status])), 'http://keycloak.test', 'secret');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP '.$status);

        $accounts->exists(self::ID);
    }

    public function testAKeycloakThatIsNotReachableIsNoAnswer(): void
    {
        $accounts = new KeycloakShopAccounts($this->client(new MockResponse('', ['error' => 'connection refused'])), 'http://keycloak.test', 'secret');

        $this->expectException(\RuntimeException::class);

        $accounts->exists(self::ID);
    }

    public function testWithoutTheSecretNothingIsAsked(): void
    {
        $accounts = new KeycloakShopAccounts(new MockHttpClient([]), 'http://keycloak.test', null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('KEYCLOAK_ACCOUNTS_CLIENT_SECRET');

        $accounts->exists(self::ID);
    }

    private function client(MockResponse $answer): MockHttpClient
    {
        return new MockHttpClient([new MockResponse('{"access_token":"t","expires_in":300}', ['response_headers' => ['content-type: application/json']]), $answer]);
    }
}
